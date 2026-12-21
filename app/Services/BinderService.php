<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Ensemble;
use App\Models\Program;
use App\Models\SongTitle;
use Illuminate\Support\Collection;

/**
 * Lays out a director's own programs as binder pages, most recent concert first.
 *
 * @phpstan-import-type BinderSong from BinderPage
 * @phpstan-import-type BinderSection from BinderPage
 */
class BinderService
{
    public const SONGS_PER_PAGE = 12;

    /**
     * @return Collection<int, BinderPage>
     */
    public function pagesFor(int $userId): Collection
    {
        $programs = Program::query()
            ->where('user_id', $userId)
            ->with(['school', 'songTitles.composer', 'songTitles.arranger'])
            ->orderByDesc('event_date')
            ->orderByDesc('id')
            ->get();

        $ensembles = Ensemble::query()
            ->whereIn('id', $programs->flatMap(fn (Program $program): Collection => $program->songTitles->pluck('pivot.ensemble_id'))->filter()->unique())
            ->pluck('ensemble_name', 'id');

        return $programs
            ->flatMap(fn (Program $program): array => $this->pagesForProgram($program, $ensembles))
            ->values();
    }

    /**
     * @param  Collection<int, string>  $ensembles
     * @return list<BinderPage>
     */
    private function pagesForProgram(Program $program, Collection $ensembles): array
    {
        $parts = $this->paginate($this->sections($program, $ensembles));

        return array_map(fn (int $index): BinderPage => new BinderPage(
            program: $program,
            schoolYear: RepertoireInsightsService::schoolYearLabel($program->event_date),
            part: $index + 1,
            partCount: count($parts),
            sections: $parts[$index],
        ), array_keys($parts));
    }

    /**
     * Songs grouped by ensemble, in concert order.
     *
     * @param  Collection<int, string>  $ensembles
     * @return list<BinderSection>
     */
    private function sections(Program $program, Collection $ensembles): array
    {
        $groups = $program->songTitles->groupBy(fn (SongTitle $song): int => (int) $song->pivot->ensemble_id);
        $sections = [];

        foreach ($groups as $ensembleId => $songs) {
            $sections[] = [
                'ensemble' => $ensembles->get($ensembleId) ?? ($groups->count() > 1 ? __('Other') : null),
                'director' => $songs->pluck('pivot.ensemble_director')->filter()->first(),
                'continued' => false,
                'songs' => array_values($songs->map(fn (SongTitle $song): array => [
                    'title' => (string) $song->song_title,
                    'credit' => collect([
                        $song->composer?->artist_name,
                        $song->arranger ? __('arr. :name', ['name' => $song->arranger->artist_name]) : null,
                    ])->filter()->implode(', '),
                ])->all()),
            ];
        }

        return $sections;
    }

    /**
     * Splits sections into pages of at most SONGS_PER_PAGE songs. A program without songs still gets a page.
     *
     * @param  list<BinderSection>  $sections
     * @return non-empty-list<list<BinderSection>>
     */
    private function paginate(array $sections): array
    {
        $pages = [[]];
        $room = self::SONGS_PER_PAGE;

        foreach ($sections as $section) {
            $songs = $section['songs'];

            if (count($songs) > $room && count($songs) <= self::SONGS_PER_PAGE) {
                $room = 0;
            }

            while ($songs !== []) {
                if ($room === 0) {
                    $pages[] = [];
                    $room = self::SONGS_PER_PAGE;
                }

                $taken = array_splice($songs, 0, $room);
                $pages[array_key_last($pages)][] = [...$section, 'songs' => $taken];
                $section['continued'] = true;
                $room -= count($taken);
            }
        }

        return $pages;
    }
}
