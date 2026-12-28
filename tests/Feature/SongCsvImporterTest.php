<?php

declare(strict_types=1);

use App\Enums\SongTitleOrigin;
use App\Models\Artist;
use App\Models\SongTitle;
use App\Models\SongTitleAssessment;
use App\Models\User;
use App\Services\SongCsvImporter;
use App\Services\SongCsvImportRow;

function songCsv(string ...$rows): string
{
    return "Title,Composer,Arranger,Voicing\n".implode("\n", $rows)."\n";
}

/**
 * @return array<int, SongCsvImportRow> keyed by line
 */
function importSongs(string $csv, bool $dryRun = false): array
{
    return collect(app(SongCsvImporter::class)->run($csv, $dryRun))->keyBy('line')->all();
}

test('adds new songs as imported, with their composer, arranger and voicing', function () {
    $rows = importSongs(songCsv('Cindy,Alice Parker,,TTBB', 'O Sole Mio,Eduardo Di Capua,Jacob Naverud,TBB'));

    expect($rows[2]->status)->toBe(SongCsvImportRow::ADDED)
        ->and($rows[3]->status)->toBe(SongCsvImportRow::ADDED);

    $song = SongTitle::query()->with(['composer', 'arranger'])->where('song_title', 'O Sole Mio')->sole();
    expect($song->origin)->toBe(SongTitleOrigin::Imported)
        ->and($song->composer->artist_name)->toBe('Eduardo Di Capua')
        ->and($song->arranger->artist_name)->toBe('Jacob Naverud')
        ->and($song->arranger->artist_last_name)->toBe('Naverud')
        ->and(SongTitleAssessment::query()->where('song_title_id', $song->id)->sole()->voicing)->toBe('TBB');
});

test('a dry run saves nothing', function () {
    $rows = importSongs(songCsv('Cindy,Alice Parker,,TTBB'), dryRun: true);

    expect($rows[2]->status)->toBe(SongCsvImportRow::ADDED)
        ->and(SongTitle::count())->toBe(0)
        ->and(Artist::count())->toBe(0)
        ->and(SongTitleAssessment::count())->toBe(0);
});

test('a song already in the catalog is not added again, ignoring case and extra spaces', function () {
    $composer = Artist::factory()->create(['artist_name' => 'Brian Tate']);
    $existing = SongTitle::factory()->create(['song_title' => 'Connected', 'composer_id' => $composer->id, 'arranger_id' => null]);

    $rows = importSongs(songCsv('connected ,Brian  Tate ,,TTBB'));

    expect($rows[2]->status)->toBe(SongCsvImportRow::IN_CATALOG)
        ->and($rows[2]->songTitleId)->toBe($existing->id)
        ->and(SongTitle::count())->toBe(1)
        ->and(Artist::count())->toBe(1);
});

test('a song already in the catalog gets the voicing only when it has none', function () {
    $composer = Artist::factory()->create(['artist_name' => 'Brian Tate']);
    $blank = SongTitle::factory()->create(['song_title' => 'Connected', 'composer_id' => $composer->id, 'arranger_id' => null]);
    $voiced = SongTitle::factory()->create(['song_title' => 'Light', 'composer_id' => $composer->id, 'arranger_id' => null]);
    SongTitleAssessment::factory()->create(['song_title_id' => $voiced->id, 'grade_level_context' => 'general', 'voicing' => 'SATB']);

    $rows = importSongs(songCsv('Connected,Brian Tate,,TTBB', 'Light,Brian Tate,,TTBB'));

    expect(SongTitleAssessment::query()->where('song_title_id', $blank->id)->sole()->voicing)->toBe('TTBB')
        ->and(SongTitleAssessment::query()->where('song_title_id', $voiced->id)->sole()->voicing)->toBe('SATB')
        ->and($rows[3]->note)->toContain('Kept its voicing "SATB"');
});

test('a song repeated in the file is added once, with both voicings', function () {
    $rows = importSongs(songCsv('Jonah,Rollo Dilworth,,TBB', 'Jonah ,Rollo Dilworth,,TTB', 'Jonah,Rollo Dilworth,,TBB'));

    expect($rows[3]->status)->toBe(SongCsvImportRow::REPEATED)
        ->and($rows[4]->status)->toBe(SongCsvImportRow::REPEATED)
        ->and(SongTitle::count())->toBe(1)
        ->and(SongTitleAssessment::query()->sole()->voicing)->toBe('TBB / TTB');
});

test('rows that might be wrong are skipped and reported', function (string $row, string $note) {
    Artist::factory()->create(['artist_name' => 'Traditional']);

    $rows = importSongs(songCsv($row));

    expect($rows[2]->status)->toBe(SongCsvImportRow::NEEDS_REVIEW)
        ->and($rows[2]->note)->toContain($note)
        ->and(SongTitle::count())->toBe(0);
})->with([
    'broken characters' => ["Convidando,Juan Garcia de Z\x82spedes,,TTBB", 'unreadable characters'],
    'not a name' => ['Viva La Vida,Got it from musicnotes website,,Unison', 'does not look like a person'],
    'note in parentheses' => ['Again,Nate Morris (Boyz 2Men),,TTB', 'note in parentheses'],
    'single unknown word' => ['Sto Mi E Milo,Macedonian,Daniel Hughes,TBB', 'single word'],
    'several pieces' => ['Two Latin American Folk Songs (Mi Mama and Nesta Rua),,Bruce Trinkley,TB', 'several pieces'],
    'empty title' => [',Alice Parker,,TB', 'title is empty'],
    'no credit' => ['Cindy,,,TB', 'no composer or arranger'],
]);

test('a known one-word credit such as Traditional is fine', function () {
    Artist::factory()->create(['artist_name' => 'Traditional']);

    expect(importSongs(songCsv('Shenandoah,Traditional,,TTBB'))[2]->status)->toBe(SongCsvImportRow::ADDED);
});

test('a near-duplicate of a catalog song is skipped and names it', function (string $row) {
    $composer = Artist::factory()->create(['artist_name' => 'Kyle Pederson']);
    $existing = SongTitle::factory()->create(['song_title' => "Hands are Knockin'", 'composer_id' => $composer->id, 'arranger_id' => null]);

    $rows = importSongs(songCsv($row));

    expect($rows[2]->status)->toBe(SongCsvImportRow::NEEDS_REVIEW)
        ->and($rows[2]->note)->toContain("#{$existing->id}")
        ->and(SongTitle::count())->toBe(1);
})->with([
    'punctuation' => ['Hands Are Knockin,Kyle Pederson,,TTB'],
    'leading article' => ['The Hands are Knockin,Kyle Pederson,,TTB'],
    'typo' => ['Hands are Knockim,Kyle Pederson,,TTB'],
]);

test('the same title by a different composer is a new song', function () {
    $composer = Artist::factory()->create(['artist_name' => 'Ruth Morris Gray']);
    SongTitle::factory()->create(['song_title' => 'Dies Irae', 'composer_id' => $composer->id, 'arranger_id' => null]);

    expect(importSongs(songCsv('Dies Irae,Ryan Main,,TTB'))[2]->status)->toBe(SongCsvImportRow::ADDED);
});

test('a composer spelled like an existing artist is skipped', function () {
    Artist::factory()->create(['artist_name' => 'Ruth Morris Gray']);

    $rows = importSongs(songCsv('Dies Irae,Ruth Morris Grey,,TTB'));

    expect($rows[2]->status)->toBe(SongCsvImportRow::NEEDS_REVIEW)
        ->and($rows[2]->note)->toContain('spelled like "Ruth Morris Gray"');
});

test('two spellings of one name within the file are both skipped', function () {
    $rows = importSongs(songCsv('Sisi Ni Moja,Jacob Narverud,,TBB', 'Stitches,Shawn Mendes,Jacob Naverud,TBB'));

    expect($rows[2]->status)->toBe(SongCsvImportRow::NEEDS_REVIEW)
        ->and($rows[3]->status)->toBe(SongCsvImportRow::NEEDS_REVIEW)
        ->and(SongTitle::count())->toBe(0);
});

test('a near-duplicate within the file is skipped and points to the first line', function () {
    $rows = importSongs(songCsv('Chanson de Mardi Gras,Michael McGlynn,,TTBB', 'La Chanson De Mardi Gras,Michael McGlynn,,TTBB'));

    expect($rows[2]->status)->toBe(SongCsvImportRow::ADDED)
        ->and($rows[3]->status)->toBe(SongCsvImportRow::NEEDS_REVIEW)
        ->and($rows[3]->note)->toContain('line 2');
});

test('quoted titles with commas, a byte order mark and Windows line endings are read', function () {
    $rows = importSongs("\xEF\xBB\xBFTitle,Composer,Arranger,Voicing\r\n\"Red, Red Rose\",Jen Wagner,,TTBB\r\n\r\n");

    expect($rows)->toHaveCount(1)
        ->and($rows[2]->title)->toBe('Red, Red Rose')
        ->and($rows[2]->status)->toBe(SongCsvImportRow::ADDED);
});

test('importing the same file twice adds nothing the second time', function () {
    $csv = songCsv('Cindy,Alice Parker,,TTBB', 'Joy,Hans Bridger Heruth,,TTBB');

    importSongs($csv);
    $second = importSongs($csv);

    expect(collect($second)->pluck('status')->unique()->all())->toBe([SongCsvImportRow::IN_CATALOG])
        ->and(SongTitle::count())->toBe(2)
        ->and(SongTitleAssessment::count())->toBe(2);
});

test('a file without the expected columns is refused', function () {
    importSongs("Name,Writer\nCindy,Alice Parker\n");
})->throws(InvalidArgumentException::class, 'Title, Composer, Arranger and Voicing');

test('summarize counts each status', function () {
    $rows = app(SongCsvImporter::class)->run(songCsv('Cindy,Alice Parker,,TTBB', 'Cindy,Alice Parker,,TTBB', 'Cindy,,,TB'));

    expect(SongCsvImporter::summarize($rows))->toBe(['added' => 1, 'in_catalog' => 0, 'repeated' => 1, 'needs_review' => 1]);
});

test('an imported song becomes performed once a director adds it in a program', function () {
    importSongs(songCsv('Cindy,Alice Parker,,TTBB'));
    $user = User::factory()->withoutTwoFactor()->create();

    $this->actingAs($user)->post(route('addProgram.confirm'), [
        'event_name' => 'Winter Concert',
        'event_date' => '2025-12-15',
        'school_name' => 'Import Test High School',
        'director_name' => 'John Doe',
        'ensembles' => [
            ['name' => 'Tenor Bass Choir', 'songs' => [
                ['title' => 'Cindy', 'composer' => 'Alice Parker', 'arranger' => null, 'notes' => null],
            ]],
        ],
    ])->assertRedirect(route('dashboard'));

    expect(SongTitle::query()->sole()->origin)->toBe(SongTitleOrigin::Performed);
});

test('unreadable characters are replaced in the report so it can be shown', function () {
    $rows = importSongs(songCsv("Convidando,Juan Garcia de Z\x82spedes,,TTBB"), dryRun: true);

    expect($rows[2]->composer)->toBe('Juan Garcia de Z?spedes')
        ->and(json_encode($rows[2]->toArray(), JSON_THROW_ON_ERROR))->toBeString();
});
