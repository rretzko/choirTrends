<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Program;
use App\Models\SongTitle;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Analytics on one director's own programs.
 *
 * The catalog often holds the same piece under several records ("Leontovich", "M. Leontovich"),
 * so pieces are matched on title and split only when their composers clearly differ.
 *
 * @phpstan-type Performance array{program_id: int, date: CarbonInterface, song: SongTitle}
 * @phpstan-type PieceGroup array{composers: list<string>, arrangers: list<string>, performances: non-empty-list<Performance>}
 */
class RepertoireInsightsService
{
    public const BRING_BACK_YEARS = 4;

    private const LIST_LIMIT = 10;

    private const SEASON_LIMIT = 10;

    private const SEASON_START_MONTH = 8;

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
        /** @var array<string, non-empty-list<Performance>> $byTitle */
        $byTitle = [];

        foreach ($programs as $program) {
            foreach ($program->songTitles as $song) {
                $byTitle['title:'.$this->titleKey((string) $song->song_title)][] = [
                    'program_id' => $program->id,
                    'date' => $program->event_date,
                    'song' => $song,
                ];
            }
        }

        $groups = [];

        foreach ($byTitle as $performances) {
            array_push($groups, ...$this->splitByComposer($performances));
        }

        return $groups;
    }

    /**
     * Performances with no named composer join the most-programmed piece of that title.
     *
     * @param  non-empty-list<Performance>  $performances
     * @return list<PieceGroup>
     */
    private function splitByComposer(array $performances): array
    {
        /** @var list<PieceGroup> $groups */
        $groups = [];
        $uncredited = [];

        foreach ($performances as $performance) {
            $composers = $this->surnames($performance['song']->composer?->artist_name);
            $arrangers = $this->surnames($performance['song']->arranger?->artist_name);

            if ($composers === []) {
                $uncredited[] = $performance;

                continue;
            }

            $match = null;

            foreach ($groups as $index => $group) {
                if ($this->shareName($composers, [...$group['composers'], ...$group['arrangers']])
                    || $this->shareName($arrangers, $group['composers'])) {
                    $match = $index;

                    break;
                }
            }

            if ($match === null) {
                $groups[] = ['composers' => $composers, 'arrangers' => $arrangers, 'performances' => [$performance]];

                continue;
            }

            array_push($groups[$match]['composers'], ...$composers);
            array_push($groups[$match]['arrangers'], ...$arrangers);
            $groups[$match]['performances'][] = $performance;
        }

        if ($uncredited === []) {
            return $groups;
        }

        if ($groups === []) {
            return [['composers' => [], 'arrangers' => [], 'performances' => $uncredited]];
        }

        usort($groups, fn (array $a, array $b): int => count($b['performances']) <=> count($a['performances']));
        array_push($groups[0]['performances'], ...$uncredited);

        return $groups;
    }

    /**
     * Shown under the catalog record the director has programmed most.
     *
     * @param  PieceGroup  $group
     */
    private function toPiece(array $group): RepertoirePiece
    {
        $performances = collect($group['performances'])
            ->sortBy(fn (array $performance): int => (int) $performance['date']->getTimestamp())
            ->values();

        $song = $performances
            ->groupBy(fn (array $performance): int => $performance['song']->id)
            ->sortByDesc(fn (Collection $records): int => $records->count())
            ->firstOrFail()
            ->firstOrFail()['song'];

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
                fn (array $performance): int => $this->seasonStartYear($performance['date']),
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
                label: $year.'–'.substr((string) ($year + 1), -2),
                newCount: $count['new'],
                returningCount: $count['returning'],
            ))
            ->values()
            ->slice(0, -1)
            ->take(self::SEASON_LIMIT)
            ->values();
    }

    private function seasonStartYear(CarbonInterface $date): int
    {
        return $date->month >= self::SEASON_START_MONTH ? $date->year : $date->year - 1;
    }

    /**
     * Ignores case, accents, punctuation and a "(from …)" note.
     */
    private function titleKey(string $title): string
    {
        $withoutSource = (string) preg_replace('/\(\s*from\b[^)]*\)/iu', ' ', $title);
        $withoutApostrophes = str_replace(["'", '’', '‘', '`'], '', $withoutSource);
        $key = trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($withoutApostrophes))));

        return $key !== '' ? $key : Str::lower(trim($title));
    }

    /**
     * Surnames in an artist credit; empty when it names no one ("Traditional", "Irish Carol").
     *
     * @return list<string>
     */
    private function surnames(?string $credit): array
    {
        if ($credit === null || preg_match('/\b(trad|traditional|anon|anonymous|unknown|various|spiritual|folk)\b|\bcarol\s*$/i', $credit)) {
            return [];
        }

        $withoutNotes = (string) preg_replace('/\([^)]*\)/', ' ', str_replace("'", '', Str::ascii($credit)));
        $surnames = [];

        foreach (preg_split('/[,\/&;]|\band\b/i', $withoutNotes) ?: [] as $name) {
            $words = array_values(array_filter(
                preg_split('/[^a-z]+/', Str::lower($name)) ?: [],
                fn (string $word): bool => strlen($word) > 1 && ! in_array($word, ['jr', 'sr', 'ii', 'iii'], true),
            ));

            if ($words !== []) {
                $surnames[] = $words[count($words) - 1];
            }
        }

        return $surnames;
    }

    /**
     * Allows one letter's difference in longer names ("Leontovich" / "Leontovych").
     *
     * @param  list<string>  $first
     * @param  list<string>  $second
     */
    private function shareName(array $first, array $second): bool
    {
        foreach ($first as $a) {
            foreach ($second as $b) {
                if ($a === $b || (min(strlen($a), strlen($b)) >= 5 && levenshtein($a, $b) <= 1)) {
                    return true;
                }
            }
        }

        return false;
    }
}
