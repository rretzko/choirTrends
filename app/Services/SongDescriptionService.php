<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AuthorshipType;
use App\Models\SongTitle;
use App\Services\Concerns\CallsAnthropicApi;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Writes general catalog descriptions for songs a repertoire search surfaced, in one call
 * without web search. This used to be part of the search response itself, where it added
 * output (and seconds) the searcher never saw; now it runs in the background afterwards and
 * only for songs that don't have an AI description yet.
 */
class SongDescriptionService
{
    use CallsAnthropicApi;

    private const MAX_DESCRIPTION_LENGTH = 500;

    private string $apiKey;

    private string $apiVersion;

    private string $model;

    public function __construct(private CatalogEnrichmentService $catalog)
    {
        $this->apiKey = (string) config('services.anthropic.api_key');
        $this->apiVersion = (string) config('services.anthropic.api_version');
        $this->model = (string) config('services.anthropic.repertoire_search_model');
    }

    /**
     * @param  list<int>  $songTitleIds
     * @return int how many descriptions were recorded
     */
    public function describeMissing(array $songTitleIds, ?int $repertoireQueryId = null): int
    {
        $songs = $this->songsWithoutAiDescription($songTitleIds);

        if ($songs->isEmpty()) {
            return 0;
        }

        if ($this->apiKey === '') {
            throw new RuntimeException('Anthropic API key is not configured (ANTHROPIC_API_KEY).');
        }

        $response = $this->postToAnthropic([
            'model' => $this->model,
            'max_tokens' => 4096,
            'tools' => [$this->submitTool()],
            'tool_choice' => ['type' => 'auto'],
            'system' => $this->systemPrompt(),
            'messages' => [['role' => 'user', 'content' => $this->userMessage($songs)]],
        ], 'Song description failed');

        $recorded = 0;

        foreach ($this->extractDescriptions($response) as $item) {
            $song = $songs->get($item['song_title_id'] ?? null);
            $description = trim((string) ($item['song_description'] ?? ''));

            if ($song === null || $description === '') {
                continue;
            }

            $this->catalog->recordDescription($song, [
                'song_description' => mb_substr($description, 0, self::MAX_DESCRIPTION_LENGTH),
                'description_source' => AuthorshipType::Ai->value,
            ], $repertoireQueryId, $this->model);

            $recorded++;
        }

        return $recorded;
    }

    /**
     * @param  list<int>  $songTitleIds
     * @return Collection<int, SongTitle>
     */
    private function songsWithoutAiDescription(array $songTitleIds): Collection
    {
        return SongTitle::query()
            ->with(['composer', 'arranger'])
            ->whereIn('id', $songTitleIds)
            ->whereDoesntHave('descriptions', fn ($query) => $query->where('authorship_type', AuthorshipType::Ai->value))
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  array<string, mixed>  $response
     * @return list<array<string, mixed>>
     */
    private function extractDescriptions(array $response): array
    {
        foreach ($response['content'] ?? [] as $block) {
            if (($block['type'] ?? '') === 'tool_use' && ($block['name'] ?? '') === 'submit_song_descriptions') {
                return array_values((array) ($block['input']['descriptions'] ?? []));
            }
        }

        throw new RuntimeException('The AI did not return song descriptions (stop reason: '.($response['stop_reason'] ?? 'unknown').').');
    }

    /**
     * @param  Collection<int, SongTitle>  $songs
     */
    private function userMessage(Collection $songs): string
    {
        $lines = $songs->map(fn (SongTitle $song): string => sprintf(
            '- id %d: "%s" — composer: %s; arranger: %s',
            $song->id,
            $song->song_title,
            $song->composer->artist_name ?? 'unknown',
            $song->arranger->artist_name ?? 'none listed',
        ))->implode("\n");

        return "Describe these choral pieces, then call submit_song_descriptions.\n\n".$lines;
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
You write short catalog descriptions of choral pieces for ChoirTrends, a site where school choral
directors share concert programs. Descriptions can appear on public pages, so accuracy matters more
than completeness: a null description is fine, a wrong one is not.

For each piece, write a neutral, general description (theme or text, mood, notable musical
features) in at most 500 characters. Describe the piece itself, not how to program it. If you do not
know the piece well enough to describe it confidently, set song_description to null.

Call submit_song_descriptions exactly once, with one entry per piece you were given.
PROMPT;
    }

    /**
     * @return array<string, mixed>
     */
    private function submitTool(): array
    {
        return [
            'name' => 'submit_song_descriptions',
            'description' => 'Submit one catalog description per piece. Call this exactly once.',
            'input_schema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['descriptions'],
                'properties' => [
                    'descriptions' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => ['song_title_id', 'song_description'],
                            'properties' => [
                                'song_title_id' => ['type' => 'integer'],
                                'song_description' => [
                                    'type' => ['string', 'null'],
                                    'maxLength' => self::MAX_DESCRIPTION_LENGTH,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
