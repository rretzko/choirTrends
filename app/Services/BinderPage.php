<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Program;

/**
 * One page of a director's binder. A long concert fills several pages.
 *
 * @phpstan-type BinderSong array{title: string, credit: string}
 * @phpstan-type BinderSection array{ensemble: string|null, director: string|null, continued: bool, songs: list<BinderSong>}
 */
final readonly class BinderPage
{
    /**
     * @param  list<BinderSection>  $sections
     */
    public function __construct(
        public Program $program,
        public string $schoolYear,
        public int $part,
        public int $partCount,
        public array $sections,
    ) {}
}
