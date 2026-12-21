<?php

declare(strict_types=1);

use App\Enums\EnsembleType;
use App\Models\Artist;
use App\Models\Ensemble;
use App\Models\Program;
use App\Models\School;
use App\Models\SongTitle;
use App\Services\PublicProfileService;
use App\Services\PublicTrendsService;
use App\Services\SchoolYearReportService;

function catalogSong(string $title, ?string $composer = null, ?string $arranger = null): SongTitle
{
    $artistId = fn (?string $name): ?int => $name === null
        ? null
        : Artist::query()->firstOrCreate(['artist_name' => $name])->id;

    return SongTitle::query()->create([
        'song_title' => $title,
        'composer_id' => $artistId($composer),
        'arranger_id' => $artistId($arranger),
    ]);
}

function publicSongUrl(SongTitle $song): string
{
    return route('songs.show', ['id' => $song->id, 'slug' => $song->publicSlug()]);
}

test('spelling variants of one piece are ranked together', function () {
    $main = catalogSong('Carol of the Bells', 'Mykola Leontovich');
    $variant = catalogSong('Carol of the Bells*', 'M. Leontovych');
    $uncredited = catalogSong('Carol Of The Bells');
    performAtNewSchool([$main]);
    performAtNewSchool([$main]);
    performAtNewSchool([$variant]);
    performAtNewSchool([$uncredited]);

    $pieces = app(PublicTrendsService::class)->topPieces();

    expect($pieces)->toHaveCount(1)
        ->and($pieces->first()->id)->toBe($main->id)
        ->and($pieces->first()->schoolCount)->toBe(4)
        ->and($pieces->first()->performanceCount)->toBe(4);
});

test('one school performing several records still counts once', function () {
    $first = catalogSong('Sleigh Ride', 'Leroy Anderson');
    $second = catalogSong('Sleigh Ride', 'L. Anderson');
    $third = catalogSong('Sleigh Ride');
    $school = School::factory()->create();

    foreach ([$first, $second, $third] as $song) {
        Program::factory()->for($school)->create()->songTitles()->attach($song->id);
    }

    $trends = app(PublicTrendsService::class);

    expect($trends->topPieces())->toBeEmpty()
        ->and($trends->isPublicSongTitle($first->id))->toBeFalse();
});

test('two records on one program count as one performance', function () {
    $first = catalogSong('Sleigh Ride', 'Leroy Anderson');
    $second = catalogSong('Sleigh Ride', 'L. Anderson');

    foreach (range(1, 3) as $i) {
        performAtNewSchool([$first, $second], [], ['event_date' => '2025-12-10']);
    }

    expect(app(PublicTrendsService::class)->topPieces()->first()->performanceCount)->toBe(3)
        ->and(app(PublicProfileService::class)->songProfile($first)['performancesBySchoolYear'])->toBe(['2025–26' => 3]);
});

test('different pieces with the same title are not combined', function () {
    performAtNewSchool([catalogSong('Gloria', 'Antonio Vivaldi')]);
    performAtNewSchool([catalogSong('Gloria', 'John Rutter')]);
    performAtNewSchool([catalogSong('Gloria', 'John Gardner')]);

    expect(app(PublicTrendsService::class)->topPieces())->toBeEmpty();
});

test('an uncredited record is not assigned when several pieces share its title', function () {
    $vivaldi = catalogSong('Gloria', 'Antonio Vivaldi');
    performAtNewSchool([$vivaldi]);
    performAtNewSchool([$vivaldi]);
    performAtNewSchool([catalogSong('Gloria', 'John Rutter')]);
    performAtNewSchool([catalogSong('Gloria')]);

    expect(app(PublicTrendsService::class)->topPieces())->toBeEmpty();
});

test('an arranger entered as composer of a traditional tune does not absorb other arrangements', function () {
    performAtNewSchool([catalogSong('Wade in the Water', 'Allen Koepke')]);
    performAtNewSchool([catalogSong('Wade in the Water', null, 'Moses Hogan')]);
    performAtNewSchool([catalogSong('Wade in the Water', 'Traditional', 'Moses Hogan')]);

    expect(app(PublicTrendsService::class)->topPieces())->toBeEmpty();
});

test('an uncredited record joins the piece that names its arranger', function () {
    performAtNewSchool([catalogSong('Gloria', 'Antonio Vivaldi', 'Russell Robinson')]);
    performAtNewSchool([catalogSong('Gloria', 'Vivaldi')]);
    performAtNewSchool([catalogSong('Gloria', 'John Rutter')]);
    performAtNewSchool([catalogSong('Gloria', null, 'R. Robinson')]);

    expect(app(PublicTrendsService::class)->topPieces()->first())
        ->composer->toBe('Antonio Vivaldi')
        ->schoolCount->toBe(3);
});

test('a combined piece credits an arranger only when the arrangements match', function (string $otherArranger, ?string $expected) {
    $main = catalogSong('Homeward Bound', 'Paul Simon', 'Kirby Shaw');
    performAtNewSchool([$main]);
    performAtNewSchool([$main]);
    performAtNewSchool([catalogSong('Homeward Bound', 'P. Simon', $otherArranger)]);

    expect(app(PublicTrendsService::class)->topPieces()->first()->arranger)->toBe($expected);
})->with([
    'same arranger' => ['K. Shaw', 'Kirby Shaw'],
    'different arranger' => ['Linda Spevacek', null],
]);

test('an arranger page counts only that arranger\'s version', function () {
    $shaw = catalogSong('Homeward Bound', 'Paul Simon', 'Kirby Shaw');
    $spevacek = catalogSong('Homeward Bound', 'Paul Simon', 'Linda Spevacek');

    foreach (range(1, 4) as $i) {
        performAtNewSchool([$shaw]);
    }
    foreach (range(1, 3) as $i) {
        performAtNewSchool([$spevacek]);
    }

    $piece = app(PublicProfileService::class)->artistProfile($spevacek->arranger)['arrangedPieces']->first();

    expect($piece->schoolCount)->toBe(3)
        ->and($piece->arranger)->toBe('Linda Spevacek')
        ->and($piece->url)->toBe(publicSongUrl($shaw));
});

test('a composer page counts combined records as one piece', function () {
    $first = catalogSong('Northern Lights', 'Ola Gjeilo');
    $second = catalogSong('Northern Lights!', 'Ola Gjeilo');
    performAtNewSchool([$first]);
    performAtNewSchool([$first]);
    performAtNewSchool([$second]);

    $profile = app(PublicProfileService::class)->artistProfile($first->composer);

    expect($profile['pieceCount'])->toBe(1)
        ->and($profile['unlistedPieceCount'])->toBe(0)
        ->and($profile['composedPieces'])->toHaveCount(1);
});

test('duplicate records redirect to one public song page', function () {
    $main = catalogSong('Carol of the Bells', 'Mykola Leontovich');
    $variant = catalogSong('Carol of the Bells', 'M. Leontovich');
    $satb = Ensemble::factory()->create(['type' => EnsembleType::Satb]);
    $treble = Ensemble::factory()->create(['type' => EnsembleType::SopranoAlto]);
    performAtNewSchool([$main], [], [], ['ensemble_id' => $satb->id]);
    performAtNewSchool([$main], [], [], ['ensemble_id' => $satb->id]);
    performAtNewSchool([$variant], [], [], ['ensemble_id' => $treble->id]);

    $this->get(publicSongUrl($variant))->assertRedirect(publicSongUrl($main))->assertStatus(301);
    $this->get(publicSongUrl($main))->assertSuccessful()->assertSee('has been performed at 3 schools in 3 concert performances', false);
    $this->get('/sitemap.xml')->assertSee(publicSongUrl($main), false)->assertDontSee(publicSongUrl($variant), false);

    expect(app(PublicProfileService::class)->songProfile($main)['voicings'])->toHaveCount(2);
});

test('duplicates that together miss the threshold stay private', function () {
    $main = catalogSong('Carol of the Bells', 'Mykola Leontovich');
    $variant = catalogSong('Carol of the Bells', 'M. Leontovich');
    performAtNewSchool([$main]);
    performAtNewSchool([$variant]);

    $this->get(publicSongUrl($main))->assertNotFound();
    $this->get(publicSongUrl($variant))->assertNotFound();
});

test('often programmed with lists a combined piece once and never the piece itself', function () {
    $main = catalogSong('Carol of the Bells', 'Mykola Leontovich');
    $variant = catalogSong('Carol of the Bells', 'M. Leontovich');
    $partner = catalogSong('Sleigh Ride', 'Leroy Anderson');
    $partnerVariant = catalogSong('Sleigh Ride', 'L. Anderson');
    performAtNewSchool([$main, $partner]);
    performAtNewSchool([$main, $partner]);
    performAtNewSchool([$variant, $partnerVariant]);

    $related = app(PublicProfileService::class)->songProfile($main)['alsoProgrammed'];

    expect($related->pluck('id')->all())->toBe([$partner->id])
        ->and($related->first()->schoolCount)->toBe(3);
});

test('school year reports combine records but count only that year', function () {
    $main = catalogSong('Carol of the Bells', 'Mykola Leontovich');
    performAtNewSchool([$main], [], ['event_date' => '2024-12-10']);
    performAtNewSchool([$main], [], ['event_date' => '2024-12-11']);

    foreach (['M. Leontovich', 'Leontovich', 'Leontovych'] as $spelling) {
        performAtNewSchool([catalogSong('Carol of the Bells', $spelling)], [], ['event_date' => '2025-12-10']);
    }

    $pieces = app(SchoolYearReportService::class)->report(2025)['pieces'];

    expect($pieces)->toHaveCount(1)
        ->and($pieces->first()->id)->toBe($main->id)
        ->and($pieces->first()->schoolCount)->toBe(3);
});
