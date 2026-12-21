<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Program;
use App\Models\SongTitle;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Analytics on one director's own programs, with catalog records for the same piece combined.
 *
 * @phpstan-type Performance array{program_id: int, date: CarbonInterface}
 * @phpstan-type PieceGroup array{song: SongTitle, performances: non-empty-list<Performance>}
 */
class RepertoireInsightsService
{
    public const BRING_BACK_YEARS = 4;

    private const LIST_LIMIT = 10;

    private const SEASON_LIMIT = 10;

    private const SEASON_START_MONTH = 8;

    public function __construct(private PieceMatcher $matcher) {}

    public function forUser(int $userId): RepertoireInsights
    {
        $programs = Program::query()
            ->where('user_id', $userId)
            ->whereHas('songTitles')
            ->with(['songTitles.composer', 'songTitles.arranger'])
            ->orderBy('event_date')
            ->orderBy('id')
            ->get();

        $groups = $this->groupPieces($programs);
        $pieces = collect($groups)->map(fn (array $group): RepertoirePiece => $this->toPiece($group))->values();
        $repeated = $pieces->filter(fn (RepertoirePiece $piece): bool => $piece->timesProgrammed > 1);
        $cutoff = today()->subYears(self::BRING_BACK_YEARS);

        return new RepertoireInsights(
            programCount: $programs->count(),
            pieceCount: $pieces->count(),
            repeatedPieceCount: $repeated->count(),
            hasBringBackHistory: $pieces->contains(fn (RepertoirePiece $piece): bool => $piece->firstProgrammed->lte($cutoff)),
            signaturePieces: $this->mostProgrammed($repeated),
            bringBackPieces: $this->mostProgrammed(
                $pieces->filter(fn (RepertoirePiece $piece): bool => $piece->lastProgrammed->lte($cutoff)),
            ),
            seasons: $this->seasons($groups),
        );
    }

    /**
     * @param  Collection<int, RepertoirePiece>  $pieces
     * @return Collection<int, RepertoirePiece>
     */
    private function mostProgrammed(Collection $pieces): Collection
    {
        return $pieces
            ->sort(fn (RepertoirePiece $a, RepertoirePiece $b): int => [$b->timesProgrammed, $b->lastProgrammed->getTimestamp(), $a->title]
                <=> [$a->timesProgrammed, $a->lastProgrammed->getTimestamp(), $b->title])
            ->take(self::LIST_LIMIT)
            ->values();
    }

    /**
     * @param  Collection<int, Program>  $programs
     * @return list<PieceGroup>
     */
    private function groupPieces(Collection $programs): array
    {
        /** @var array<int, SongTitle> $songs */
        $songs = [];
        /** @var array<int, non-empty-list<Performance>> $performances */
        $performances = [];

        foreach ($programs as $program) {
            foreach ($program->songTitles as $song) {
                $songs[$song->id] ??= $song;
                $performances[$song->id][] = ['program_id' => $program->id, 'date' => $program->event_date];
            }
        }

        $mostProgrammedFirst = collect($songs)->sortByDesc(fn (SongTitle $song): int => count($performances[$song->id]));

        return array_map(fn (array $records): array => [
            'song' => $records[0],
            'performances' => array_merge(...array_map(fn (SongTitle $song): array => $performances[$song->id], $records)),
        ], $this->matcher->group($mostProgrammedFirst));
    }

    /**
     * @param  PieceGroup  $group
     */
    private function toPiece(array $group): RepertoirePiece
    {
        $song = $group['song'];
        $performances = collect($group['performances'])
            ->sortBy(fn (array $performance): int => (int) $performance['date']->getTimestamp())
            ->values();

        return new RepertoirePiece(
            title: (string) $song->song_title,
            composer: $song->composer?->artist_name,
            arranger: $song->arranger?->artist_name,
            timesProgrammed: $performances->pluck('program_id')->unique()->count(),
            firstProgrammed: $performances->firstOrFail()['date'],
            lastProgrammed: $performances->reverse()->firstOrFail()['date'],
        );
    }

    /**
     * The earliest season is left out because every piece in it would count as new.
     *
     * @param  list<PieceGroup>  $groups
     * @return Collection<int, RepertoireSeason>
     */
    private function seasons(array $groups): Collection
    {
        /** @var array<int, array{new: int, returning: int}> $counts */
        $counts = [];

        foreach ($groups as $group) {
            $years = array_unique(array_map(
                fn (array $performance): int => self::seasonStartYear($performance['date']),
                $group['performances'],
            ));
            sort($years);

            foreach ($years as $index => $year) {
                $counts[$year] ??= ['new' => 0, 'returning' => 0];
                $counts[$year][$index === 0 ? 'new' : 'returning']++;
            }
        }

        krsort($counts);

        return collect($counts)
            ->map(fn (array $count, int $year): RepertoireSeason => new RepertoireSeason(
                label: self::seasonLabel($year),
                newCount: $count['new'],
                returningCount: $count['returning'],
            ))
            ->values()
            ->slice(0, -1)
            ->take(self::SEASON_LIMIT)
            ->values();
    }

    /**
     * The school year a director's concert belongs to; August concerts open the new school year.
     */
    public static function schoolYearLabel(CarbonInterface $date): string
    {
        return self::seasonLabel(self::seasonStartYear($date));
    }

    private static function seasonLabel(int $startYear): string
    {
        return $startYear.'–'.substr((string) ($startYear + 1), -2);
    }

    private static function seasonStartYear(CarbonInterface $date): int
    {
        return $date->month >= self::SEASON_START_MONTH ? $date->year : $date->year - 1;
    }
}
