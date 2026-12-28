<?php

declare(strict_types=1);

namespace App\Services;

/**
 * One row of a song CSV import and what happened to it.
 */
final class SongCsvImportRow
{
    public const string ADDED = 'added';

    public const string IN_CATALOG = 'in_catalog';

    public const string REPEATED = 'repeated';

    public const string NEEDS_REVIEW = 'needs_review';

    public function __construct(
        public readonly int $line,
        public readonly string $title,
        public readonly string $composer,
        public readonly string $arranger,
        public string $voicing,
        public string $status = self::ADDED,
        public string $note = '',
        public ?int $songTitleId = null,
        public readonly ?string $unreadableField = null,
    ) {}

    /**
     * @return array{line: int, title: string, composer: string, arranger: string, voicing: string, status: string, note: string, song_title_id: int|null}
     */
    public function toArray(): array
    {
        return [
            'line' => $this->line,
            'title' => $this->title,
            'composer' => $this->composer,
            'arranger' => $this->arranger,
            'voicing' => $this->voicing,
            'status' => $this->status,
            'note' => $this->note,
            'song_title_id' => $this->songTitleId,
        ];
    }
}
