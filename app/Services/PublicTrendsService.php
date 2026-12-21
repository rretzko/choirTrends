<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Artist;
use App\Models\Program;
use App\Models\SongTitle;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Anonymized, aggregate repertoire trends for public (indexable) pages.
 *
 * A piece, composer or arranger is "public" only once it has been performed by
 * at least `trends.minimum_schools` distinct schools. Catalog records for the same piece
 * (spelling variants and different arrangements) are counted together. Nothing here ever exposes
 * school, director or student identity.
 */
class PublicTrendsService
{
    private const CACHE_VERSION = 'v4';

    private const GENERATION_KEY = 'public_trends:generation';

    public function __construct(private PieceMatcher $matcher) {}

    public function minimumSchools(): int
    {
        return (int) config('trends.minimum_schools');
    }

    /**
     * @return Collection<int, TrendingPiece>
     */
    public function topPieces(): Collection
    {
        return $this->remember('pieces', fn (): Collection => $this->publicPieces(limit: $this->listLimit()));
    }

    /**
     * Public pieces ranked by distinct schools, optionally narrowed by a constraint on song_titles.
     * Only performances of records matching the constraint are counted.
     *
     * @param  (Closure(Builder<SongTitle>): mixed)|null  $constraint
     * @return Collection<int, TrendingPiece>
     */
    public function publicPieces(?Closure $constraint = null, ?int $limit = null): Collection
    {
        $publicArtistIds = $this->publicArtistIdLookup();
        $canonicalIds = $this->pieceIndex()['canonical'];

        $performances = SongTitle::query()
            ->join('program_song_title', 'program_song_title.song_title_id', '=', 'song_titles.id')
            ->join('programs', 'programs.id', '=', 'program_song_title.program_id')
            ->when($constraint, fn (Builder $query) => $constraint($query))
            ->get(['song_titles.id', 'programs.id as program_id', 'programs.school_id'])
            ->toBase()
            ->groupBy(fn (SongTitle $row): int => $canonicalIds[$row->id] ?? $row->id)
            ->filter(fn (Collection $rows): bool => $this->countDistinct($rows, 'school_id') >= $this->minimumSchools());

        $songs = SongTitle::query()
            ->with(['composer', 'arranger'])
            ->whereKey($performances->keys()->merge($performances->flatten(1)->pluck('id'))->unique()->all())
            ->get()
            ->keyBy('id');

        return $performances
            ->map(function (Collection $rows, int $canonicalId) use ($songs, $publicArtistIds): ?TrendingPiece {
                $song = $songs->get($canonicalId);

                if ($song === null) {
                    return null;
                }

                $records = $rows->pluck('id')->unique()->map(fn (mixed $id): ?SongTitle => $songs->get((int) $id))->filter()->values();
                $arranger = $this->sharedArranger($song, $records);

                return new TrendingPiece(
                    id: $song->id,
                    title: (string) $song->song_title,
                    url: $this->songUrl($song->id, (string) $song->song_title),
                    composer: $this->nullableString($song->composer?->artist_name),
                    composerUrl: $this->publicArtistUrl($publicArtistIds, $song->composer_id, $song->composer?->artist_name),
                    arranger: $this->nullableString($arranger?->artist_name),
                    arrangerUrl: $this->publicArtistUrl($publicArtistIds, $arranger?->id, $arranger?->artist_name),
                    schoolCount: $this->countDistinct($rows, 'school_id'),
                    performanceCount: $this->countDistinct($rows, 'program_id'),
                );
            })
            ->filter()
            ->sort(fn (TrendingPiece $a, TrendingPiece $b): int => [$b->schoolCount, $b->performanceCount, $a->title]
                <=> [$a->schoolCount, $a->performanceCount, $b->title])
            ->when($limit, fn (Collection $pieces) => $pieces->take((int) $limit))
            ->values();
    }

    /**
     * The arranger to credit for a combined piece, or null when its performances used different arrangements.
     *
     * @param  Collection<int, SongTitle>  $records  the records actually performed
     */
    private function sharedArranger(SongTitle $song, Collection $records): ?Artist
    {
        $arrangers = $records->map(fn (SongTitle $record): ?Artist => $record->arranger);
        $known = $arrangers->filter()->values();
        $first = $known->first();

        if ($first === null || $known->contains(fn (Artist $arranger): bool => ! $this->matcher->sameArtist($first->artist_name, $arranger->artist_name))) {
            return null;
        }

        if ($song->arranger !== null && $this->matcher->sameArtist($first->artist_name, $song->arranger->artist_name)) {
            return $song->arranger;
        }

        return $known->count() === $arrangers->count() ? $first : null;
    }

    /**
     * @param  Collection<int, SongTitle>  $rows
     */
    private function countDistinct(Collection $rows, string $column): int
    {
        return $rows->map(fn (SongTitle $row): mixed => $row->getAttribute($column))->filter()->unique()->count();
    }

    /**
     * @return Collection<int, TrendingArtist>
     */
    public function topComposers(): Collection
    {
        return $this->remember('composers', fn (): Collection => $this->topArtists('composer_id', $this->listLimit()));
    }

    /**
     * @return Collection<int, TrendingArtist>
     */
    public function topArrangers(): Collection
    {
        return $this->remember('arrangers', fn (): Collection => $this->topArtists('arranger_id', $this->listLimit()));
    }

    /**
     * Every public artist (composer or arranger role combined), ranked by distinct schools.
     *
     * @return Collection<int, TrendingArtist>
     */
    public function allPublicArtists(): Collection
    {
        return $this->remember('all_artists', fn (): Collection => $this->topArtists(null, null));
    }

    /**
     * Headline totals across all uploaded programs. Counts only, no identities.
     *
     * @return array{program_count: int, school_count: int, piece_count: int, performance_count: int}
     */
    public function headlineStats(): array
    {
        return $this->remember('stats', fn (): array => [
            'program_count' => Program::query()->has('songTitles')->count(),
            'school_count' => Program::query()->has('songTitles')->distinct()->count('school_id'),
            'piece_count' => SongTitle::query()->has('programs')->count(),
            'performance_count' => SongTitle::query()
                ->join('program_song_title', 'program_song_title.song_title_id', '=', 'song_titles.id')
                ->count(),
        ]);
    }

    public function isPublicArtist(int $artistId): bool
    {
        return isset($this->publicArtistIdLookup()[$artistId]);
    }

    public function isPublicSongTitle(int $songTitleId): bool
    {
        return isset($this->publicSongTitleIdLookup()[$songTitleId]);
    }

    /**
     * The record that represents a piece publicly; the song's own id when it has no duplicates.
     */
    public function canonicalSongTitleId(int $songTitleId): int
    {
        return $this->pieceIndex()['canonical'][$songTitleId] ?? $songTitleId;
    }

    /**
     * The distinct pieces behind a list of catalog records, in their original order.
     *
     * @param  Collection<array-key, mixed>  $songTitleIds
     * @return Collection<int, int>
     */
    public function canonicalSongTitleIds(Collection $songTitleIds): Collection
    {
        $canonicalIds = $this->pieceIndex()['canonical'];

        return $songTitleIds
            ->map(fn (mixed $id): int => $canonicalIds[(int) $id] ?? (int) $id)
            ->unique()
            ->values();
    }

    /**
     * Every catalog record of the same piece, including the given one.
     *
     * @return list<int>
     */
    public function songTitleIdsForPiece(int $songTitleId): array
    {
        $canonicalId = $this->canonicalSongTitleId($songTitleId);

        return array_values(array_unique([$canonicalId, $songTitleId, ...array_keys($this->pieceIndex()['canonical'], $canonicalId, true)]));
    }

    /**
     * One record id per public piece.
     *
     * @return array<int, true>
     */
    public function publicSongTitleIdLookup(): array
    {
        return $this->pieceIndex()['public'];
    }

    /**
     * Which record represents each performed song, and which pieces are public. Kept in one cache
     * entry so the two can never disagree.
     *
     * @return array{canonical: array<int, int>, public: array<int, true>}
     */
    private function pieceIndex(): array
    {
        return $this->remember('piece_index', function (): array {
            $performances = SongTitle::query()
                ->join('program_song_title', 'program_song_title.song_title_id', '=', 'song_titles.id')
                ->join('programs', 'programs.id', '=', 'program_song_title.program_id')
                ->get(['song_titles.id', 'programs.id as program_id', 'programs.school_id'])
                ->toBase()
                ->groupBy('id');

            $songs = SongTitle::query()
                ->with(['composer', 'arranger'])
                ->whereKey($performances->keys()->all())
                ->get()
                ->sortBy([
                    fn (SongTitle $a, SongTitle $b): int => $this->countDistinct($performances[$b->id], 'school_id') <=> $this->countDistinct($performances[$a->id], 'school_id'),
                    fn (SongTitle $a, SongTitle $b): int => $performances[$b->id]->count() <=> $performances[$a->id]->count(),
                    fn (SongTitle $a, SongTitle $b): int => $a->id <=> $b->id,
                ]);

            $index = ['canonical' => [], 'public' => []];

            foreach ($this->matcher->group($songs) as $records) {
                $canonicalId = $records[0]->id;
                $rows = collect($records)->flatMap(fn (SongTitle $song): Collection => $performances[$song->id])->values();

                foreach ($records as $record) {
                    $index['canonical'][$record->id] = $canonicalId;
                }

                if ($this->countDistinct($rows, 'school_id') >= $this->minimumSchools()) {
                    $index['public'][$canonicalId] = true;
                }
            }

            return $index;
        });
    }

    /**
     * @return array<int, true>
     */
    public function publicArtistIdLookup(): array
    {
        return $this->remember('public_artist_ids', fn (): array => $this->idLookup(
            $this->artistAggregateQuery(null)->pluck('artists.id'),
        ));
    }

    /**
     * @param  Collection<array-key, mixed>  $ids
     * @return array<int, true>
     */
    private function idLookup(Collection $ids): array
    {
        return array_fill_keys($ids->map(fn (mixed $id): int => (int) $id)->all(), true);
    }

    public function artistUrl(int $artistId, string $artistName): string
    {
        return route('composers.show', ['id' => $artistId, 'slug' => Artist::slugFor($artistName)]);
    }

    public function songUrl(int $songTitleId, string $title): string
    {
        return route('songs.show', ['id' => $songTitleId, 'slug' => SongTitle::slugFor($title)]);
    }

    /**
     * Public artists ranked by distinct schools, optionally narrowed by a constraint on the
     * joined programs/song_titles (e.g. a school-year date window).
     *
     * @param  'composer_id'|'arranger_id'|null  $roleColumn  null counts both roles together
     * @param  (Closure(Builder<Artist>): mixed)|null  $constraint
     * @return Collection<int, TrendingArtist>
     */
    public function publicArtists(?string $roleColumn, ?Closure $constraint = null, ?int $limit = null): Collection
    {
        return $this->topArtists($roleColumn, $limit, $constraint);
    }

    /**
     * @param  'composer_id'|'arranger_id'|null  $roleColumn  null counts both roles together
     * @param  (Closure(Builder<Artist>): mixed)|null  $constraint
     * @return Collection<int, TrendingArtist>
     */
    private function topArtists(?string $roleColumn, ?int $limit, ?Closure $constraint = null): Collection
    {
        $artists = $this->artistAggregateQuery($roleColumn)
            ->when($constraint, fn (Builder $query) => $constraint($query))
            ->select(['artists.id', 'artists.artist_name', 'artists.artist_first_name', 'artists.artist_last_name'])
            ->selectRaw('COUNT(DISTINCT programs.school_id) as school_count')
            ->selectRaw('COUNT(*) as performance_count')
            ->orderByDesc('school_count')
            ->orderByDesc('performance_count')
            ->orderBy('artists.artist_name')
            ->when($limit, fn (Builder $query) => $query->limit((int) $limit))
            ->get()
            ->toBase();

        $songIdsByArtist = $this->artistPerformancesQuery($roleColumn)
            ->when($constraint, fn (Builder $query) => $constraint($query))
            ->whereIn('artists.id', $artists->pluck('id')->all())
            ->distinct()
            ->get(['artists.id', 'song_titles.id as song_title_id'])
            ->toBase()
            ->groupBy('id');

        return $artists
            ->map(fn (Artist $row): TrendingArtist => new TrendingArtist(
                id: $row->id,
                name: $row->artist_name,
                sortKey: $row->sortKey(),
                url: $this->artistUrl($row->id, $row->artist_name),
                schoolCount: (int) $row->getAttribute('school_count'),
                pieceCount: $this->canonicalSongTitleIds($songIdsByArtist->get($row->id, collect())->pluck('song_title_id'))->count(),
                performanceCount: (int) $row->getAttribute('performance_count'),
            ));
    }

    /**
     * Artists joined to their performances, grouped per artist and filtered to the public threshold.
     *
     * @param  'composer_id'|'arranger_id'|null  $roleColumn
     * @return Builder<Artist>
     */
    private function artistAggregateQuery(?string $roleColumn): Builder
    {
        return $this->artistPerformancesQuery($roleColumn)
            ->groupBy('artists.id', 'artists.artist_name', 'artists.artist_first_name', 'artists.artist_last_name')
            ->havingRaw('COUNT(DISTINCT programs.school_id) >= ?', [$this->minimumSchools()]);
    }

    /**
     * @param  'composer_id'|'arranger_id'|null  $roleColumn
     * @return Builder<Artist>
     */
    private function artistPerformancesQuery(?string $roleColumn): Builder
    {
        return Artist::query()
            ->join('song_titles', function ($join) use ($roleColumn): void {
                if ($roleColumn !== null) {
                    $join->on("song_titles.{$roleColumn}", '=', 'artists.id');

                    return;
                }

                $join->on('song_titles.composer_id', '=', 'artists.id')
                    ->orOn('song_titles.arranger_id', '=', 'artists.id');
            })
            ->join('program_song_title', 'program_song_title.song_title_id', '=', 'song_titles.id')
            ->join('programs', 'programs.id', '=', 'program_song_title.program_id')
            ->tap(fn (Builder $query) => $this->excludePlaceholderArtists($query));
    }

    /**
     * @param  Builder<Artist>  $query
     */
    private function excludePlaceholderArtists(Builder $query): void
    {
        /** @var array<int, string> $patterns */
        $patterns = config('trends.excluded_artist_patterns', []);

        foreach ($patterns as $pattern) {
            $query->whereRaw('LOWER(artists.artist_name) NOT LIKE ?', [$pattern]);
        }
    }

    /**
     * @param  array<int, true>  $publicArtistIds
     */
    private function publicArtistUrl(array $publicArtistIds, mixed $artistId, ?string $artistName): ?string
    {
        if ($artistName === null || ! is_numeric($artistId) || ! isset($publicArtistIds[(int) $artistId])) {
            return null;
        }

        return $this->artistUrl((int) $artistId, $artistName);
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function listLimit(): int
    {
        return (int) config('trends.list_limit');
    }

    /**
     * @template TValue
     *
     * @param  callable(): TValue  $callback
     * @return TValue
     */
    public function remember(string $key, callable $callback): mixed
    {
        return Cache::remember(
            'public_trends:'.self::CACHE_VERSION.":g{$this->cacheGeneration()}:{$key}:min{$this->minimumSchools()}",
            now()->addMinutes((int) config('trends.cache_minutes')),
            $callback,
        );
    }

    /**
     * Invalidates every cached public trends value at once (after catalog edits such as
     * artist merges). Works on stores without tag support by bumping a key generation.
     */
    public function flush(): void
    {
        Cache::forever(self::GENERATION_KEY, $this->cacheGeneration() + 1);
    }

    private function cacheGeneration(): int
    {
        return (int) Cache::get(self::GENERATION_KEY, 1);
    }
}
