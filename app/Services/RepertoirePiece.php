<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonInterface;

/**
 * One piece in a director's own repertoire, combining catalog records that are the same piece.
 */
final readonly class RepertoirePiece
{
    public function __construct(
        public string $title,
        public ?string $composer,
        public ?string $arranger,
        public int $timesProgrammed,
        public CarbonInterface $firstProgrammed,
        public CarbonInterface $lastProgrammed,
    ) {}
}
