<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\RepertoireQuerySource;
use App\Models\RepertoireQuery;
use App\Models\SongTitle;
use App\Models\SongTitleAssessment;
use App\Models\User;
use App\Services\Concerns\CallsAnthropicApi;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class RepertoireSearchService
{
    use CallsAnthropicApi;

    private const CANDIDATE_POOL_LIMIT = 100;

    private const MAX_RESULTS = 8;

    private const MAX_INTERPRETATION_NOTES_LENGTH = 200;

    private const MAX_FIT_RATIONALE_LENGTH = 240;

    private const MAX_CITATION_URLS = 3;

    private const MAX_TAGS = 6;

    private const ASSESSMENT_CONTEXT = 'general';

    /**
     * A normal search takes 60-90s (web searches + structured output), so the shared
     * 90s default left no headroom and occasionally cut a search off mid-response.
     */
    private const REQUEST_TIMEOUT_SECONDS = 180;

    /**
     * How many times to resume when the API pauses a long server-tool turn (stop_reason
     * "pause_turn") before giving up.
     */
    private const MAX_PAUSE_CONTINUATIONS = 3;

    /**
     * Models that accept Anthropic's server-side refusal fallback: a declined search is re-run
     * on another model inside the same call instead of failing. Other models reject the
     * parameter, so it is only sent for these.
     */
    private const MODELS_WITH_REFUSAL_FALLBACK = ['claude-sonnet-5-5'];

    private const REFUSAL_FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    private string $apiKey;

    private string $apiVersion;

    private string $model;

    private int $maxWebSearches;

    private ?string $effort;

    public function __construct(private AiArtistNameCleaner $artistNameCleaner = new AiArtistNameCleaner)
    {
        $this->apiKey = (string) config('services.anthropic.api_key');
        $this->apiVersion = config('services.anthropic.api_version');
        $this->model = config('services.anthropic.repertoire_search_model');
        $this->maxWebSearches = (int) config('services.anthropic.repertoire_search_max_web_searches');
        $effort = config('services.anthropic.repertoire_search_effort');
        $this->effort = is_string($effort) && $effort !== '' ? $effort : null;

        if (empty($this->apiKey)) {
            throw new \Exception('Anthropic API key is not configured. Please set ANTHROPIC_API_KEY in your .env file.');
        }
    }

    /**
     * Create the query record immediately (before the job runs) so it counts toward
     * a guest's throttle right away — the AI call can take 10-30s, and without an
     * eagerly-created row a guest could fire far more than their allotted queries
     * before the first one finishes and gets persisted.
     */
    /**
     * Counts one AI search for a signed-in user, or returns false when they have reached the hourly or daily limit.
     * Every search runs the AI with web searches, so this keeps one account from running up the bill.
     */
    public function attemptUserSearch(User $user): bool
    {
        if ($user->isFounder()) {
            return true;
        }

        $limits = [
            "repertoire-search-hour|{$user->id}" => [(int) config('services.repertoire_search.user_hourly_limit'), 3600],
            "repertoire-search-day|{$user->id}" => [(int) config('services.repertoire_search.user_daily_limit'), 86400],
        ];

        foreach ($limits as $key => [$maxAttempts]) {
            if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
                return false;
            }
        }

        foreach ($limits as $key => [, $decaySeconds]) {
            RateLimiter::hit($key, $decaySeconds);
        }

        return true;
    }

    public function createPendingQuery(
        string $queryText,
        RepertoireQuerySource $source,
        ?User $user = null,
        ?string $ipAddress = null
    ): RepertoireQuery {
        return RepertoireQuery::create([
            'user_id' => $user?->id,
            'ip_address' => $ipAddress,
            'source' => $source,
            'query_text' => $queryText,
        ]);
    }

    public function process(RepertoireQuery $repertoireQuery, bool $restrictToOwnCatalog = false): RepertoireQuery
    {
        try {
            $candidates = $this->buildCandidatePool($restrictToOwnCatalog ? $repertoireQuery->user_id : null);

            $response = $this->requestResults([
                'model' => $this->model,
                'max_tokens' => 16000,
                'output_config' => $this->effort !== null ? ['effort' => $this->effort] : null,
                'tools' => $this->buildTools(),
                'tool_choice' => ['type' => 'auto'],
                'system' => $this->buildSystemPrompt(),
                'messages' => [
                    [
                        'role' => 'user',
                        'content' => $this->buildUserMessage($repertoireQuery->query_text, $candidates, $repertoireQuery->user_id === null),
                    ],
                ],
            ]);

            $payload = $this->extractResultPayload($response);
            $payload = $this->validateAndNormalize($payload, $candidates->pluck('id'));

            $this->cacheAssessments($payload['results']);

            $repertoireQuery->update(['response' => $payload]);

            return $repertoireQuery;
        } catch (\Throwable $e) {
            Log::error('Repertoire search failed', [
                'query' => $repertoireQuery->query_text,
                'error' => $e->getMessage(),
            ]);

            $repertoireQuery->update(['error' => $e->getMessage()]);

            return $repertoireQuery;
        }
    }

    /**
     * Sends the request, resuming when the API pauses a long web-search turn: the paused
     * assistant content is sent back as-is so Claude continues where it stopped.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function requestResults(array $payload): array
    {
        $headers = [];

        if (in_array($this->model, self::MODELS_WITH_REFUSAL_FALLBACK, true)) {
            $payload['fallbacks'] = 'default';
            $headers['anthropic-beta'] = self::REFUSAL_FALLBACK_BETA;
        }

        $response = $this->postToAnthropic($payload, 'Repertoire search failed', self::REQUEST_TIMEOUT_SECONDS, $headers);
        $continuations = 0;

        while (($response['stop_reason'] ?? null) === 'pause_turn' && $continuations < self::MAX_PAUSE_CONTINUATIONS) {
            $payload['messages'][] = ['role' => 'assistant', 'content' => $response['content'] ?? []];
            $response = $this->postToAnthropic($payload, 'Repertoire search failed', self::REQUEST_TIMEOUT_SECONDS, $headers);
            $continuations++;
        }

        return $response;
    }

    private function buildCandidatePool(?int $restrictToUserId = null): Collection
    {
        $songs = SongTitle::query()
            ->withCount('programs as performed_count')
            ->with(['composer', 'arranger'])
            ->whereHas('programs', function ($q) use ($restrictToUserId) {
                if ($restrictToUserId !== null) {
                    $q->where('user_id', $restrictToUserId);
                }
            })
            ->orderByDesc('performed_count')
            ->limit(self::CANDIDATE_POOL_LIMIT)
            ->get();

        $assessments = SongTitleAssessment::query()
            ->whereIn('song_title_id', $songs->pluck('id'))
            ->where('grade_level_context', self::ASSESSMENT_CONTEXT)
            ->get()
            ->keyBy('song_title_id');

        return $songs->map(function (SongTitle $song) use ($assessments) {
            /** @var SongTitleAssessment|null $assessment */
            $assessment = $assessments->get($song->id);

            return [
                'id' => $song->id,
                'song_title' => $song->song_title,
                'composer' => $song->composer?->artist_name,
                'arranger' => $song->arranger?->artist_name,
                'performed_count' => (int) $song->performed_count,
                'known_assessment' => $assessment ? [
                    'voicing' => $assessment->voicing,
                    'difficulty_by_part' => $assessment->difficulty_by_part,
                    'youtube_url' => $assessment->youtube_url,
                ] : null,
            ];
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildTools(): array
    {
        return [
            [
                'type' => 'web_search_20250305',
                'name' => 'web_search',
                'max_uses' => $this->maxWebSearches,
            ],
            [
                'name' => 'submit_repertoire_results',
                'description' => 'Submit the final ranked repertoire recommendations (at most '.self::MAX_RESULTS.') for the director\'s query. Call this exactly once, after any web searches, as your last action.',
                'strict' => true,
                'input_schema' => $this->toStrictSchema([
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['query_interpretation', 'results'],
                    'properties' => [
                        'query_interpretation' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => ['voicing', 'school_level', 'primary_ask', 'interpretation_notes'],
                            'properties' => [
                                'voicing' => [
                                    'type' => ['string', 'null'],
                                    'enum' => ['SATB', 'SSA', 'SSAA', 'TTBB', 'TB', 'unison', 'treble', 'mixed', null],
                                ],
                                'school_level' => [
                                    'type' => ['string', 'null'],
                                    'enum' => ['elementary', 'middle_school', 'high_school', 'college', 'community', null],
                                ],
                                'primary_ask' => [
                                    'type' => 'string',
                                    'enum' => ['difficulty_balance', 'theme_or_occasion', 'mood_or_style', 'programming_general', 'other'],
                                ],
                                'interpretation_notes' => [
                                    'type' => 'string',
                                    'description' => 'Plain-language paraphrase of the whole ask — theme, mood, occasion, difficulty, or a mix. Not difficulty-specific. At most '.self::MAX_INTERPRETATION_NOTES_LENGTH.' characters.',
                                ],
                            ],
                        ],
                        'results' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'required' => [
                                    'song_title', 'composer', 'voicing', 'source', 'matched_song_title_id',
                                    'difficulty_by_part', 'difficulty_source',
                                    'fit_rationale', 'youtube_url', 'youtube_confidence',
                                ],
                                'properties' => [
                                    'song_title' => [
                                        'type' => 'string',
                                        'description' => "The published title of one piece (e.g. 'Sure on This Shining Night'), with a translation in parentheses only if the publisher prints one. Not a collection, suite or set — recommend a specific piece from it — and never alternatives, notes, voicing, or 'for choir'.",
                                    ],
                                    'composer' => [
                                        'type' => ['string', 'null'],
                                        'description' => "The composer's name only, as printed on the score (e.g. 'Moses Hogan'). For a folk or traditional melody use 'Traditional', optionally with its origin (e.g. 'Traditional Appalachian'). Never a description, a list of options, 'various', notes in parentheses, or the arranger. Null if unknown.",
                                    ],
                                    'arranger' => [
                                        'type' => ['string', 'null'],
                                        'description' => "The one arranger of the specific edition you are recommending (e.g. 'Alice Parker'), name only. Null for an original work or if unknown. Never 'various', a list of alternative arrangements, publisher details, or notes in parentheses.",
                                    ],
                                    'voicing' => [
                                        'type' => ['string', 'null'],
                                        'description' => 'This specific piece\'s actual voicing, e.g. SATB, SSA, TTBB — not the director\'s query voicing.',
                                    ],
                                    'source' => [
                                        'type' => 'string',
                                        'enum' => ['internal_catalog', 'web_knowledge'],
                                    ],
                                    'matched_song_title_id' => ['type' => ['integer', 'null']],
                                    'difficulty_by_part' => [
                                        'type' => 'object',
                                        'additionalProperties' => false,
                                        'required' => ['soprano', 'alto', 'tenor', 'bass'],
                                        'properties' => [
                                            'soprano' => ['type' => 'string', 'enum' => ['easy', 'moderate', 'challenging', 'n/a', 'unknown']],
                                            'alto' => ['type' => 'string', 'enum' => ['easy', 'moderate', 'challenging', 'n/a', 'unknown']],
                                            'tenor' => ['type' => 'string', 'enum' => ['easy', 'moderate', 'challenging', 'n/a', 'unknown']],
                                            'bass' => ['type' => 'string', 'enum' => ['easy', 'moderate', 'challenging', 'n/a', 'unknown']],
                                        ],
                                    ],
                                    'difficulty_source' => [
                                        'type' => ['string', 'null'],
                                        'enum' => ['ai', 'publisher', null],
                                        'description' => "publisher if difficulty_by_part relies on a specific grade/level found published by the piece's publisher or seller (cite it in citation_urls); ai for your own assessment; null only if all four parts are unknown/n-a.",
                                    ],
                                    'fit_rationale' => [
                                        'type' => 'string',
                                        'description' => 'At most '.self::MAX_FIT_RATIONALE_LENGTH.' characters.',
                                    ],
                                    'youtube_url' => ['type' => ['string', 'null']],
                                    'youtube_confidence' => [
                                        'type' => ['string', 'null'],
                                        'enum' => ['found_via_search', 'unverified', null],
                                    ],
                                    'citation_urls' => [
                                        'type' => 'array',
                                        'items' => ['type' => 'string'],
                                        'description' => 'At most '.self::MAX_CITATION_URLS.' URLs.',
                                    ],
                                    'tags' => [
                                        'type' => 'array',
                                        'items' => ['type' => 'string'],
                                        'description' => 'At most '.self::MAX_TAGS.' tags.',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ]),
            ],
        ];
    }

    /**
     * Strict tool mode rejects a nullable type list combined with an enum
     * (e.g. type: ['string', 'null'] + enum), so rewrite every nullable field as
     * anyOf [the non-null schema, {type: null}]. Descriptions stay on the outer node.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function toStrictSchema(array $schema): array
    {
        foreach (['properties'] as $key) {
            if (isset($schema[$key]) && is_array($schema[$key])) {
                $schema[$key] = array_map(fn (array $child): array => $this->toStrictSchema($child), $schema[$key]);
            }
        }

        if (isset($schema['items']) && is_array($schema['items'])) {
            $schema['items'] = $this->toStrictSchema($schema['items']);
        }

        if (! isset($schema['type']) || ! is_array($schema['type']) || ! in_array('null', $schema['type'], true)) {
            return $schema;
        }

        $nonNullTypes = array_values(array_diff($schema['type'], ['null']));
        $valueSchema = ['type' => count($nonNullTypes) === 1 ? $nonNullTypes[0] : $nonNullTypes];

        if (isset($schema['enum'])) {
            $valueSchema['enum'] = array_values(array_filter($schema['enum'], fn (mixed $value): bool => $value !== null));
        }

        $strict = ['anyOf' => [$valueSchema, ['type' => 'null']]];

        if (isset($schema['description'])) {
            $strict['description'] = $schema['description'];
        }

        return $strict;
    }

    private function buildSystemPrompt(): string
    {
        return <<<'PROMPT'
You are the repertoire-matching assistant for ChoirTrends, a platform where choral directors
share and browse real concert programs. A director has asked a natural-language question about
repertoire — often about difficulty balance between voice parts, mood, occasion, or theme.

You have two tools:
- web_search: use it to verify how difficult a piece is for specific voice parts, confirm
  voicing (SATB/SSA/TTBB/etc.), and find an official or high-quality YouTube performance/demo
  recording. Search publisher pages (e.g. jwpepper.com, halleonard.com), reviews, and forums —
  not just the song title alone.
- submit_repertoire_results: call this exactly once, as your last action, with your final answer.

You will also be given a list of candidate songs already in the ChoirTrends catalog (titles real
directors have performed), each with how many programs it appears in. Prefer these when they
genuinely fit the query — they're relevant because peers are actually singing them — but do not
force a bad fit just to use the internal list. You may also recommend well-known repertoire from
your own knowledge or web search that isn't in the catalog yet; mark those "web_knowledge".

Guidelines:
- Return at most 8 results, ranked best-fit first.
- Every difficulty judgment must be something you can defend from either the piece's known
  vocal ranges/tessitura or a source you found — don't guess if you have no basis.
- Use "unknown" rather than fabricating a difficulty rating.
- Always make at least one web_search before submitting. Spend your searches confirming the
  voicing and per-part difficulty of your top picks, starting with pieces that have no
  known_assessment. A publisher's or seller's grade (e.g. jwpepper.com, halleonard.com) is the
  best source; cite it in citation_urls.
- Only include a youtube_url if you found one via web_search that plausibly matches this
  specific piece and (where relevant) arrangement.
- fit_rationale should speak directly to what the director asked for, not a generic description
  of the piece.
- Populate tags with whatever short descriptors are actually relevant to this query (mood,
  occasion/season, sacred/secular, language, accompaniment). Leave it empty if nothing
  meaningful applies — don't force generic tags.
- Set difficulty_source to "publisher" only when you found and cited (in citation_urls) a
  specific grade/level from the piece's actual publisher or seller. Otherwise use "ai". Leave it
  null only if all four parts are unknown/n-a.
PROMPT;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $candidates
     */
    private function buildUserMessage(string $query, Collection $candidates, bool $isGuest): string
    {
        $context = $isGuest ? 'This visitor is not logged in.' : 'This is a registered ChoirTrends director.';
        $candidatesJson = json_encode($candidates->values()->all());

        return <<<MESSAGE
Director's query: "{$query}"

Context: {$context}

Candidate songs already in the ChoirTrends catalog (JSON — id/song_title/composer/arranger/performed_count/known_assessment):
{$candidatesJson}

Search the web (at least once), then call submit_repertoire_results with your final answer.
MESSAGE;
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function extractResultPayload(array $response): array
    {
        if (($response['stop_reason'] ?? null) === 'refusal') {
            throw new \Exception('The AI could not answer this search. Please try rephrasing it.');
        }

        foreach ($response['content'] ?? [] as $block) {
            if (($block['type'] ?? '') === 'tool_use' && ($block['name'] ?? '') === 'submit_repertoire_results') {
                return $block['input'];
            }
        }

        throw new \Exception('The AI did not return structured repertoire results. Please try rephrasing your search.');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  Collection<int, int>  $candidateIds
     * @return array<string, mixed>
     */
    private function validateAndNormalize(array $payload, Collection $candidateIds): array
    {
        $payload['query_interpretation'] = $this->validateInterpretation($payload['query_interpretation'] ?? null);

        $payload['results'] = collect($this->decodeResults($payload['results'] ?? []))
            ->take(self::MAX_RESULTS)
            ->map(function (array $result) use ($candidateIds) {
                if ($result['matched_song_title_id'] !== null && ! $candidateIds->contains($result['matched_song_title_id'])) {
                    $result['matched_song_title_id'] = null;
                    $result['source'] = 'web_knowledge';
                }

                if ($result['youtube_url'] && ! preg_match('#^https://(www\.)?(youtube\.com|youtu\.be)/#', $result['youtube_url'])) {
                    $result['youtube_url'] = null;
                    $result['youtube_confidence'] = null;
                }

                ['composer' => $result['composer'], 'arranger' => $result['arranger']] = $this->artistNameCleaner->clean(
                    is_string($result['composer'] ?? null) ? $result['composer'] : null,
                    is_string($result['arranger'] ?? null) ? $result['arranger'] : null,
                );

                $result['fit_rationale'] = mb_substr((string) $result['fit_rationale'], 0, self::MAX_FIT_RATIONALE_LENGTH);
                $result['citation_urls'] = array_slice($result['citation_urls'] ?? [], 0, self::MAX_CITATION_URLS);
                $result['tags'] = array_slice($result['tags'] ?? [], 0, self::MAX_TAGS);

                unset($result['song_description'], $result['description_source']);
                $result['difficulty_source'] = $this->hasRatedPart($result['difficulty_by_part'])
                    ? ($result['difficulty_source'] ?? 'ai')
                    : null;

                return $result;
            })
            ->values()
            ->all();

        return $payload;
    }

    /**
     * Rejects a malformed interpretation (a model once leaked its own tool-call markup into this
     * field and sent an empty results list), so the director sees "try again" rather than a
     * silent "no results".
     *
     * @return array<string, mixed>
     */
    private function validateInterpretation(mixed $interpretation): array
    {
        $isValid = is_array($interpretation)
            && is_string($interpretation['primary_ask'] ?? null)
            && is_string($interpretation['interpretation_notes'] ?? null)
            && (($interpretation['voicing'] ?? null) === null || is_string($interpretation['voicing']))
            && (($interpretation['school_level'] ?? null) === null || is_string($interpretation['school_level']));

        if (! $isValid) {
            throw new \Exception('The AI returned repertoire results in an unexpected format. Please try your search again.');
        }

        $interpretation['interpretation_notes'] = mb_substr($interpretation['interpretation_notes'], 0, self::MAX_INTERPRETATION_NOTES_LENGTH);

        return $interpretation;
    }

    /**
     * Some models occasionally send the results list as a JSON-encoded string instead of
     * an array; decode that, and reject anything that still isn't a list of result objects.
     *
     * @return list<array<string, mixed>>
     */
    private function decodeResults(mixed $results): array
    {
        if (is_string($results)) {
            $results = json_decode($results, true);
        }

        if (! is_array($results) || ! array_is_list($results)) {
            throw new \Exception('The AI returned repertoire results in an unexpected format. Please try your search again.');
        }

        foreach ($results as $result) {
            if (! is_array($result)) {
                throw new \Exception('The AI returned repertoire results in an unexpected format. Please try your search again.');
            }
        }

        return $results;
    }

    /**
     * @param  array{soprano: string, alto: string, tenor: string, bass: string}  $difficultyByPart
     */
    private function hasRatedPart(array $difficultyByPart): bool
    {
        foreach ($difficultyByPart as $rating) {
            if (! in_array($rating, ['n/a', 'unknown'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $results
     */
    private function cacheAssessments(array $results): void
    {
        foreach ($results as $result) {
            if ($result['matched_song_title_id'] === null) {
                continue;
            }

            SongTitleAssessment::updateOrCreate(
                [
                    'song_title_id' => $result['matched_song_title_id'],
                    'grade_level_context' => self::ASSESSMENT_CONTEXT,
                ],
                [
                    'voicing' => $result['voicing'] ?? null,
                    'difficulty_by_part' => $result['difficulty_by_part'],
                    'youtube_url' => $result['youtube_url'],
                    'youtube_confidence' => $result['youtube_confidence'],
                    'citation_urls' => $result['citation_urls'],
                    'model_version' => $this->model,
                    'assessed_at' => now(),
                ]
            );
        }
    }
}
