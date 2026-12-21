<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SongTitle;
use Illuminate\Support\Str;

/**
 * Finds catalog records that are the same piece, without changing the catalog.
 *
 * The same piece is often stored several times ("Leontovich", "M. Leontovich", or one record
 * per arrangement), so records are matched on title and split when their composers differ.
 */
class PieceMatcher
{
    /**
     * Records that name no composer join a piece only when it is clearly theirs; otherwise they
     * stay together as a piece of their own.
     *
     * @param  iterable<SongTitle>  $songs  most-used first, with composer and arranger loaded
     * @return list<non-empty-list<SongTitle>> each piece's best record first
     */
    public function group(iterable $songs): array
    {
        /** @var array<string, non-empty-list<SongTitle>> $byTitle */
        $byTitle = [];

        foreach ($songs as $song) {
            $byTitle['title:'.$this->titleKey((string) $song->song_title)][] = $song;
        }

        $pieces = [];

        foreach ($byTitle as $sameTitle) {
            array_push($pieces, ...$this->splitByComposer($sameTitle));
        }

        return $pieces;
    }

    /**
     * Whether two artist credits name the same person, allowing for spelling and initials.
     */
    public function sameArtist(string $first, string $second): bool
    {
        return Str::lower(trim($first)) === Str::lower(trim($second))
            || $this->shareName($this->surnames($first), $this->surnames($second));
    }

    /**
     * @param  non-empty-list<SongTitle>  $songs
     * @return list<non-empty-list<SongTitle>>
     */
    private function splitByComposer(array $songs): array
    {
        /** @var list<array{composers: list<string>, arrangers: list<string>, songs: non-empty-list<SongTitle>}> $groups */
        $groups = [];
        $uncredited = [];

        foreach ($songs as $song) {
            $composers = $this->surnames($song->composer?->artist_name);
            $arrangers = $this->surnames($song->arranger?->artist_name);

            if ($composers === []) {
                $uncredited[] = $song;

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
                $groups[] = ['composers' => $composers, 'arrangers' => $arrangers, 'songs' => [$song]];

                continue;
            }

            array_push($groups[$match]['composers'], ...$composers);
            array_push($groups[$match]['arrangers'], ...$arrangers);
            $groups[$match]['songs'][] = $song;
        }

        $unmatched = [];

        foreach ($uncredited as $song) {
            $match = $this->pieceForUncredited($song, $groups);

            if ($match === null) {
                $unmatched[] = $song;

                continue;
            }

            $groups[$match]['songs'][] = $song;
        }

        $pieces = array_map(fn (array $group): array => $group['songs'], $groups);

        return $unmatched === [] ? $pieces : [...$pieces, $unmatched];
    }

    /**
     * A record without a composer belongs to the one piece its arranger is named on, or to the only
     * piece with its title. The latter needs proof that the piece's composer is not just another
     * arranger of a traditional tune ("Wade in the Water"): some record naming both roles.
     *
     * @param  list<array{composers: list<string>, arrangers: list<string>, songs: non-empty-list<SongTitle>}>  $groups
     */
    private function pieceForUncredited(SongTitle $song, array $groups): ?int
    {
        $arrangers = $this->surnames($song->arranger?->artist_name);
        $sharing = array_keys(array_filter(
            $groups,
            fn (array $group): bool => $this->shareName($arrangers, [...$group['composers'], ...$group['arrangers']]),
        ));

        if (count($sharing) === 1) {
            return $sharing[0];
        }

        return count($groups) === 1 && ($arrangers === [] || $groups[0]['arrangers'] !== []) ? 0 : null;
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
