<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Collection;

final readonly class RepertoireInsights
{
    /**
     * @param  Collection<int, RepertoirePiece>  $signaturePieces
     * @param  Collection<int, RepertoirePiece>  $bringBackPieces
     * @param  Collection<int, RepertoireSeason>  $seasons  newest first, without the earliest season on record
     */
    public function __construct(
        public int $programCount,
        public int $pieceCount,
        public int $repeatedPieceCount,
        public bool $hasBringBackHistory,
        public Collection $signaturePieces,
        public Collection $bringBackPieces,
        public Collection $seasons,
    ) {}

    public function repeatedPercent(): int
    {
        return $this->pieceCount === 0 ? 0 : (int) round($this->repeatedPieceCount / $this->pieceCount * 100);
    }
}
