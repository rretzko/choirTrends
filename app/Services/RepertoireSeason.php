<?php

declare(strict_types=1);

namespace App\Services;

/**
 * How many of a school year's pieces were new to the director's repertoire and how many had returned.
 */
final readonly class RepertoireSeason
{
    public function __construct(
        public string $label,
        public int $newCount,
        public int $returningCount,
    ) {}

    public function total(): int
    {
        return $this->newCount + $this->returningCount;
    }

    public function returningPercent(): int
    {
        return $this->total() === 0 ? 0 : (int) round($this->returningCount / $this->total() * 100);
    }
}
