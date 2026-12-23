<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Program;
use App\Models\School;
use App\Models\User;
use App\Services\Concerns\CallsAnthropicApi;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Writes a director's biography from their ChoirTrends record, checked against public web sources.
 * It only returns the text: saving is up to the caller, since a Founder preview must never be saved.
 */
class UserBiographyService
{
    use CallsAnthropicApi;

    private const MAX_PARAGRAPHS = 4;

    private const MAX_PARAGRAPH_LENGTH = 1200;

    private const SIGNATURE_PIECE_LIMIT = 5;

    private const MAX_PAUSE_CONTINUATIONS = 3;

    private const REQUEST_TIMEOUT_SECONDS = 180;

    private string $apiKey;

    private string $apiVersion;

    private string $model;

    private int $maxWebSearches;

    public function __construct(private RepertoireInsightsService $insights)
    {
        $this->apiKey = (string) config('services.anthropic.api_key');
        $this->apiVersion = (string) config('services.anthropic.api_version');
        $this->model = (string) config('services.anthropic.biography_model');
        $this->maxWebSearches = (int) config('services.anthropic.biography_max_web_searches');
    }

    public function model(): string
    {
        return $this->model;
    }

    /**
     * @return string the biography as HTML paragraphs
     */
    public function generate(User $user): string
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('Anthropic API key is not configured (ANTHROPIC_API_KEY).');
        }

        $payload = [
            'model' => $this->model,
            'max_tokens' => 8000,
            'tools' => [
                ['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => $this->maxWebSearches],
                $this->submitTool(),
            ],
            'tool_choice' => ['type' => 'auto'],
            'system' => $this->systemPrompt(),
            'messages' => [['role' => 'user', 'content' => $this->userMessage($user)]],
        ];

        $response = $this->postToAnthropic($payload, 'Biography generation failed', self::REQUEST_TIMEOUT_SECONDS);
        $continuations = 0;

        while (($response['stop_reason'] ?? null) === 'pause_turn' && $continuations < self::MAX_PAUSE_CONTINUATIONS) {
            $payload['messages'][] = ['role' => 'assistant', 'content' => $response['content'] ?? []];
            $response = $this->postToAnthropic($payload, 'Biography generation failed', self::REQUEST_TIMEOUT_SECONDS);
            $continuations++;
        }

        return $this->toHtml($this->extractParagraphs($response));
    }

    /**
     * @param  list<string>  $paragraphs
     */
    public function toHtml(array $paragraphs): string
    {
        return collect($paragraphs)
            ->map(fn (string $paragraph): string => trim($paragraph))
            ->filter()
            ->take(self::MAX_PARAGRAPHS)
            ->map(fn (string $paragraph): string => '<p>'.e(mb_substr($paragraph, 0, self::MAX_PARAGRAPH_LENGTH)).'</p>')
            ->implode('');
    }

    /**
     * @param  array<string, mixed>  $response
     * @return list<string>
     */
    private function extractParagraphs(array $response): array
    {
        if (($response['stop_reason'] ?? null) === 'refusal') {
            throw new RuntimeException('The AI could not write this biography. Please try again later.');
        }

        foreach ($response['content'] ?? [] as $block) {
            if (($block['type'] ?? '') === 'tool_use' && ($block['name'] ?? '') === 'submit_biography') {
                $paragraphs = array_values(array_filter(
                    (array) ($block['input']['paragraphs'] ?? []),
                    fn ($paragraph): bool => is_string($paragraph) && trim($paragraph) !== '',
                ));

                if ($paragraphs !== []) {
                    return $paragraphs;
                }
            }
        }

        throw new RuntimeException('The AI did not return a biography (stop reason: '.($response['stop_reason'] ?? 'unknown').').');
    }

    public function userMessage(User $user): string
    {
        $user->loadMissing('schools');

        $programs = Program::query()
            ->where('user_id', $user->id)
            ->with(['school', 'ensembles'])
            ->orderBy('event_date')
            ->get();

        $insights = $this->insights->forUser($user->id);

        $lines = ["Director's name: {$user->name}", '', 'Schools:'];

        $schoolLines = $user->schools->map(fn (School $school): string => '- '.$this->describeSchool($school, $programs));
        $lines = [...$lines, ...($schoolLines->isEmpty() ? ['- none listed'] : $schoolLines->all())];

        $lines[] = '';
        $lines[] = sprintf('Concert programs shared on ChoirTrends: %d, with %d different pieces.', $insights->programCount, $insights->pieceCount);

        if ($programs->isNotEmpty()) {
            $lines[] = sprintf(
                'Concert dates span %s to %s.',
                Carbon::parse($programs->first()->event_date)->format('F Y'),
                Carbon::parse($programs->last()->event_date)->format('F Y'),
            );
        }

        $ensembleNames = $programs->flatMap(fn (Program $program): Collection => $program->ensembles->pluck('ensemble_name'))
            ->filter()
            ->unique()
            ->values();

        if ($ensembleNames->isNotEmpty()) {
            $lines[] = 'Ensembles: '.$ensembleNames->implode(', ');
        }

        $signature = $insights->signaturePieces->take(self::SIGNATURE_PIECE_LIMIT);

        if ($signature->isNotEmpty()) {
            $lines[] = 'Pieces programmed most often:';

            foreach ($signature as $piece) {
                $lines[] = sprintf('- "%s"%s (%d times)', $piece->title, $piece->composer ? " by {$piece->composer}" : '', $piece->timesProgrammed);
            }
        }

        $lines[] = '';
        $lines[] = 'Write the biography, then call submit_biography.';

        return implode("\n", $lines);
    }

    /**
     * @param  Collection<int, Program>  $programs
     */
    private function describeSchool(School $school, Collection $programs): string
    {
        $parts = [$school->school_name];

        if ($school->school_type !== null) {
            $parts[] = $school->school_type->label();
        }

        if ($school->geo_state) {
            $parts[] = $school->geo_state;
        }

        $count = $programs->where('school_id', $school->id)->count();

        return implode(', ', $parts)." ({$count} programs on ChoirTrends)";
    }

    /**
     * @return array<string, mixed>
     */
    private function submitTool(): array
    {
        return [
            'name' => 'submit_biography',
            'description' => 'Submit the finished biography. Call this exactly once, after any web searches, as your last action.',
            'input_schema' => [
                'type' => 'object',
                'required' => ['paragraphs'],
                'properties' => [
                    'paragraphs' => [
                        'type' => 'array',
                        'description' => 'The biography as 2 to '.self::MAX_PARAGRAPHS.' plain-text paragraphs, without HTML or Markdown.',
                        'items' => ['type' => 'string'],
                    ],
                ],
            ],
        ];
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
You write short professional biographies of choral directors for ChoirTrends, a site where school
choral directors share their concert programs. The director will read and may edit the biography, and
may later share it with other ChoirTrends members.

You are given the director's name and what ChoirTrends knows about them: their schools, the concert
programs they shared, their ensembles and the pieces they program most. Use web_search to look for
public, professional information about this director at these schools: their role, years in the
position, education, ensembles, awards, festival or honor choir work, and professional service.

Rules:
- Write in the third person, warm and professional, 120 to 250 words, in 2 to 4 paragraphs.
- Use a fact from the web only when the page clearly names this director at one of their listed
  schools. People share names: when in doubt, leave the fact out.
- Never invent facts, dates, degrees or awards. A shorter biography is better than a wrong one.
- Leave out personal life, family, contact details, age and anything not about their professional
  work as a choral musician and educator.
- Do not mention ChoirTrends, the AI, web searches or the counts you were given as statistics; say
  what they show about the director's work instead (for example, the music they champion).

Call submit_biography exactly once, with the paragraphs as plain text.
PROMPT;
    }
}
