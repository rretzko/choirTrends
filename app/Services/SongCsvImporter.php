<?php

declare(strict_types=1);

namespace App\Services;

use App\Console\Commands\SongsFindDuplicates;
use App\Enums\SongTitleOrigin;
use App\Models\Artist;
use App\Models\SongTitle;
use App\Models\SongTitleAssessment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Adds songs from a CSV (Title, Composer, Arranger, Voicing) to the catalog as Imported, with their
 * voicing kept in the general assessment. A song already in the catalog is not added again, and any
 * row that might be wrong or a near-duplicate is skipped and reported instead of guessed at.
 */
class SongCsvImporter
{
    private const string ASSESSMENT_CONTEXT = 'general';

    private const array REQUIRED_HEADERS = ['title', 'composer', 'arranger', 'voicing'];

    /** Words in a composer field that describe where the music came from rather than who wrote it. */
    private const string NOT_A_NAME = '/https?:|www\.|\.com\b|website|got it|musicnotes|downloaded|unknown/i';

    /** A title naming a set of pieces: "Two Latin American Folk Songs (…)", "Three Shakespeare Songs". */
    private const string SEVERAL_PIECES = '/^(?:two|three|four|five|six|seven|\d+)\s+(?:[\w\'’-]+\s+){0,4}(?:songs|pieces|carols|motets|madrigals|settings)\b/i';

    /** Leading articles in other languages, for spotting near-duplicates ("La Chanson de…" / "Chanson de…"). */
    private const string FOREIGN_ARTICLE = '/^(?:la|le|les|el|los|las|il|lo|der|die|das|den)\s+/';

    /** @var array<string, Artist> lower-cased trimmed name => artist */
    private array $artistsByName = [];

    /** @var array<string, SongTitle> exact key => catalog song */
    private array $catalogByKey = [];

    /** @var list<array{song: SongTitle, title: string, composer: string, arranger: string}> loose keys, worked out once */
    private array $catalogLoose = [];

    /** @var list<array{name: string, key: string, loose: string}> */
    private array $artistNames = [];

    public function __construct(
        private ArtistNameParser $artistNameParser = new ArtistNameParser,
        private AiSongTitleChecker $songTitleChecker = new AiSongTitleChecker,
    ) {}

    /**
     * @return list<SongCsvImportRow>
     *
     * @throws \InvalidArgumentException when the file is not a song CSV
     */
    public function run(string $csv, bool $dryRun = true): array
    {
        $rows = $this->parse($csv);
        $this->loadCatalog();

        $this->review($rows);

        if (! $dryRun) {
            DB::transaction(fn () => $this->write($rows));
        }

        return $rows;
    }

    /**
     * @param  list<SongCsvImportRow>  $rows
     * @return array<string, int>
     */
    public static function summarize(array $rows): array
    {
        return collect([SongCsvImportRow::ADDED, SongCsvImportRow::IN_CATALOG, SongCsvImportRow::REPEATED, SongCsvImportRow::NEEDS_REVIEW])
            ->mapWithKeys(fn (string $status): array => [$status => collect($rows)->where('status', $status)->count()])
            ->all();
    }

    /**
     * @return list<SongCsvImportRow>
     */
    private function parse(string $csv): array
    {
        $csv = (string) preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        $lines = preg_split('/\r\n|\r|\n/', $csv) ?: [];
        $header = array_map(fn (string $cell): string => Str::lower(trim($cell)), str_getcsv((string) array_shift($lines), ',', '"', ''));

        if (array_diff(self::REQUIRED_HEADERS, $header) !== []) {
            throw new \InvalidArgumentException('The first row must name the columns Title, Composer, Arranger and Voicing.');
        }

        $columns = array_flip($header);
        $rows = [];

        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }

            $cells = str_getcsv($line, ',', '"', '');
            $unreadableField = null;
            $values = [];

            foreach (self::REQUIRED_HEADERS as $name) {
                $value = trim((string) ($cells[$columns[$name]] ?? ''));

                if (! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\u{FFFD}")) {
                    $unreadableField ??= $name;
                    $value = mb_scrub($value, 'UTF-8');
                }

                $values[$name] = $value;
            }

            $rows[] = new SongCsvImportRow(
                line: $index + 2,
                title: $this->collapseSpaces($values['title']),
                composer: $this->collapseSpaces($values['composer']),
                arranger: $this->collapseSpaces($values['arranger']),
                voicing: $values['voicing'],
                unreadableField: $unreadableField,
            );
        }

        return $rows;
    }

    private function loadCatalog(): void
    {
        $this->artistsByName = Artist::query()->get()
            ->keyBy(fn (Artist $artist): string => $this->nameKey((string) $artist->artist_name))
            ->all();

        $this->artistNames = array_map(fn (Artist $artist): array => [
            'name' => (string) $artist->artist_name,
            'key' => $this->nameKey((string) $artist->artist_name),
            'loose' => $this->looseName((string) $artist->artist_name),
        ], array_values($this->artistsByName));

        $this->catalogByKey = [];
        $this->catalogLoose = [];

        SongTitle::query()->with(['composer:id,artist_name', 'arranger:id,artist_name'])->orderBy('id')->each(function (SongTitle $song): void {
            $composer = (string) $song->composer?->artist_name;
            $arranger = (string) $song->arranger?->artist_name;

            $this->catalogByKey[$this->exactKey((string) $song->song_title, $composer, $arranger)] ??= $song;
            $this->catalogLoose[] = [
                'song' => $song,
                'title' => $this->looseTitle((string) $song->song_title),
                'composer' => $composer === '' ? '' : $this->looseName($composer),
                'arranger' => $arranger === '' ? '' : $this->looseName($arranger),
            ];
        });
    }

    /**
     * @param  list<SongCsvImportRow>  $rows
     */
    private function review(array $rows): void
    {
        /** @var array<string, SongCsvImportRow> $seen exact key => first row */
        $seen = [];
        /** @var array<string, SongCsvImportRow> $seenLoosely loose key => first row */
        $seenLoosely = [];
        $fileNames = collect($rows)->flatMap(fn (SongCsvImportRow $row): array => [$row->composer, $row->arranger])->filter()->unique()->values();

        foreach ($rows as $row) {
            if (($problem = $this->problemWith($row, $fileNames)) !== null) {
                $this->flag($row, $problem);

                continue;
            }

            $key = $this->exactKey($row->title, $row->composer, $row->arranger);

            if (isset($seen[$key])) {
                $this->repeatOf($row, $seen[$key]);

                continue;
            }

            if (isset($seenLoosely[$this->looseKey($row)])) {
                $earlier = $seenLoosely[$this->looseKey($row)];
                $this->flag($row, "Looks like line {$earlier->line} (\"{$earlier->title}\"). Fix one spelling, or make them clearly different.");

                continue;
            }

            $seen[$key] = $row;
            $seenLoosely[$this->looseKey($row)] = $row;

            $existing = $this->catalogByKey[$key] ?? null;

            if ($existing !== null) {
                $row->status = SongCsvImportRow::IN_CATALOG;
                $row->songTitleId = $existing->id;

                continue;
            }

            $similar = $this->similarCatalogSong($row);

            if ($similar !== null) {
                $this->flag($row, sprintf('Looks like #%d "%s"%s already in the catalog.', $similar->id, $similar->song_title, $this->byline($similar)));
            }
        }
    }

    /**
     * @param  Collection<int, string>  $fileNames
     */
    private function problemWith(SongCsvImportRow $row, Collection $fileNames): ?string
    {
        if ($row->unreadableField !== null) {
            return "The {$row->unreadableField} has unreadable characters. Save the file as \"CSV UTF-8\" and check the accents.";
        }

        if ($row->title === '') {
            return 'The title is empty.';
        }

        if ($row->composer === '' && $row->arranger === '') {
            return 'There is no composer or arranger.';
        }

        if (preg_match(self::SEVERAL_PIECES, $row->title) || ! $this->songTitleChecker->isSinglePiece($row->title)) {
            return 'The title seems to name several pieces. Add each piece on its own row.';
        }

        foreach (['composer' => $row->composer, 'arranger' => $row->arranger] as $field => $name) {
            if ($name === '') {
                continue;
            }

            if (preg_match(self::NOT_A_NAME, $name)) {
                return "The {$field} \"{$name}\" does not look like a person's name.";
            }

            if (str_contains($name, '(')) {
                return "The {$field} \"{$name}\" has a note in parentheses. Keep only the name.";
            }

            if (! str_contains($name, ' ') && ! isset($this->artistsByName[$this->nameKey($name)])) {
                return "The {$field} \"{$name}\" is a single word that is not in the catalog yet. Use a full name, or a credit already used such as \"Traditional\".";
            }

            $lookalike = isset($this->artistsByName[$this->nameKey($name)]) ? null : $this->lookalikeName($name, $fileNames);

            if ($lookalike !== null) {
                return "The {$field} \"{$name}\" is spelled like \"{$lookalike}\". Use one spelling.";
            }
        }

        return null;
    }

    /**
     * A different spelling of the same person, in the catalog or elsewhere in the file ("Narverud" / "Naverud").
     *
     * @param  Collection<int, string>  $fileNames
     */
    private function lookalikeName(string $name, Collection $fileNames): ?string
    {
        $key = $this->nameKey($name);
        $loose = $this->looseName($name);

        $candidates = [
            ...$this->artistNames,
            ...$fileNames->map(fn (string $fileName): array => ['name' => $fileName, 'key' => $this->nameKey($fileName), 'loose' => $this->looseName($fileName)])->all(),
        ];

        foreach ($candidates as $candidate) {
            if ($candidate['key'] === $key) {
                continue;
            }

            $otherLoose = $candidate['loose'];

            if ($otherLoose === $loose || (min(strlen($loose), strlen($otherLoose)) >= 8 && abs(strlen($loose) - strlen($otherLoose)) <= 2 && levenshtein($loose, $otherLoose) <= 2)) {
                return $candidate['name'];
            }
        }

        return null;
    }

    private function similarCatalogSong(SongCsvImportRow $row): ?SongTitle
    {
        $looseTitle = $this->looseTitle($row->title);
        $composer = $row->composer === '' ? '' : $this->looseName($row->composer);
        $arranger = $row->arranger === '' ? '' : $this->looseName($row->arranger);

        foreach ($this->catalogLoose as $entry) {
            if ($entry['composer'] !== $composer
                || ($arranger !== '' && $entry['arranger'] !== '' && $entry['arranger'] !== $arranger)) {
                continue;
            }

            $otherTitle = $entry['title'];

            if ($otherTitle === $looseTitle
                || (min(strlen($looseTitle), strlen($otherTitle)) >= 10 && levenshtein($looseTitle, $otherTitle) <= 2)) {
                return $entry['song'];
            }
        }

        return null;
    }

    private function repeatOf(SongCsvImportRow $row, SongCsvImportRow $first): void
    {
        $row->status = SongCsvImportRow::REPEATED;
        $row->note = "Same song as line {$first->line}.";

        if ($row->voicing !== '' && ! in_array(Str::lower($row->voicing), array_map(Str::lower(...), explode(' / ', $first->voicing)), true)) {
            $first->voicing = $first->voicing === '' ? $row->voicing : "{$first->voicing} / {$row->voicing}";
            $row->note .= ' Its voicing was added to that line.';
        }
    }

    private function flag(SongCsvImportRow $row, string $note): void
    {
        $row->status = SongCsvImportRow::NEEDS_REVIEW;
        $row->note = $note;
    }

    /**
     * @param  list<SongCsvImportRow>  $rows
     */
    private function write(array $rows): void
    {
        foreach ($rows as $row) {
            if ($row->status === SongCsvImportRow::ADDED) {
                $song = SongTitle::query()->create([
                    'song_title' => $row->title,
                    'composer_id' => $this->artistFor($row->composer)?->id,
                    'arranger_id' => $this->artistFor($row->arranger)?->id,
                    'origin' => SongTitleOrigin::Imported,
                ]);

                $row->songTitleId = $song->id;
                $this->recordVoicing($song->id, $row);
            }

            if ($row->status === SongCsvImportRow::IN_CATALOG && $row->songTitleId !== null) {
                $this->recordVoicing($row->songTitleId, $row);
            }
        }
    }

    /**
     * Adds the voicing to the song's general assessment, without replacing one it already has.
     */
    private function recordVoicing(int $songTitleId, SongCsvImportRow $row): void
    {
        if ($row->voicing === '') {
            return;
        }

        $assessment = SongTitleAssessment::query()
            ->where('song_title_id', $songTitleId)
            ->where('grade_level_context', self::ASSESSMENT_CONTEXT)
            ->first();

        if ($assessment === null) {
            SongTitleAssessment::query()->create([
                'song_title_id' => $songTitleId,
                'grade_level_context' => self::ASSESSMENT_CONTEXT,
                'voicing' => $row->voicing,
                'assessed_at' => now(),
            ]);

            return;
        }

        if ($assessment->voicing === null || $assessment->voicing === '') {
            $assessment->update(['voicing' => $row->voicing]);

            return;
        }

        if ($row->status === SongCsvImportRow::IN_CATALOG && Str::lower($assessment->voicing) !== Str::lower($row->voicing)) {
            $row->note = "Kept its voicing \"{$assessment->voicing}\".";
        }
    }

    private function artistFor(string $name): ?Artist
    {
        if ($name === '') {
            return null;
        }

        $key = $this->nameKey($name);

        if (! isset($this->artistsByName[$key])) {
            $parsed = $this->artistNameParser->parse($name);
            $this->artistsByName[$key] = Artist::query()->create($parsed);
        }

        return $this->artistsByName[$key];
    }

    private function exactKey(string $title, string $composer, string $arranger): string
    {
        return implode('|', [Str::lower($this->collapseSpaces($title)), $this->nameKey($composer), $this->nameKey($arranger)]);
    }

    private function looseKey(SongCsvImportRow $row): string
    {
        return $this->looseTitle($row->title).'|'.$this->looseName($row->composer).'|'.$this->looseName($row->arranger);
    }

    private function looseTitle(string $title): string
    {
        return (string) preg_replace(self::FOREIGN_ARTICLE, '', SongsFindDuplicates::normalizeTitle($title));
    }

    private function nameKey(string $name): string
    {
        return Str::lower($this->collapseSpaces($name));
    }

    private function looseName(string $name): string
    {
        return trim((string) preg_replace('/[^a-z]+/', ' ', Str::lower(Str::ascii($name))));
    }

    private function collapseSpaces(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? preg_replace('/\s+/', ' ', $value) ?? $value);
    }

    private function byline(SongTitle $song): string
    {
        return collect([
            $song->composer?->artist_name ? ' by '.$song->composer->artist_name : null,
            $song->arranger?->artist_name ? ', arr. '.$song->arranger->artist_name : null,
        ])->filter()->implode('');
    }
}
