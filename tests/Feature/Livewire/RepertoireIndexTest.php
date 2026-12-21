<?php

declare(strict_types=1);

use App\Livewire\Repertoire\Index;
use App\Models\Artist;
use App\Models\Program;
use App\Models\SongTitle;
use App\Models\User;
use App\Services\RepertoireInsights;
use App\Services\RepertoireInsightsService;
use App\Services\RepertoirePiece;
use App\Services\RepertoireSeason;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-21 12:00:00');
    $this->director = User::factory()->withoutTwoFactor()->create();
});

function repertoireSong(string $title, ?string $composer = null, ?string $arranger = null): SongTitle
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

function repertoireProgram(User $user, string $date, SongTitle ...$songs): Program
{
    $program = Program::factory()->create(['user_id' => $user->id, 'event_date' => $date]);
    $program->songTitles()->attach(collect($songs)->pluck('id')->all());

    return $program;
}

function repertoireInsights(User $user): RepertoireInsights
{
    return app(RepertoireInsightsService::class)->forUser($user->id);
}

it('requires a signed-in user', function () {
    $this->get(route('repertoire.index'))->assertRedirect(route('login'));
});

it('shows the page and its sidebar link', function () {
    $this->actingAs($this->director)
        ->get(route('dashboard'))
        ->assertSee(route('repertoire.index'));

    $this->actingAs($this->director)
        ->get(route('repertoire.index'))
        ->assertSuccessful()
        ->assertSeeLivewire(Index::class);
});

it('invites a director with no programs to add one', function () {
    Livewire::actingAs($this->director)->test(Index::class)
        ->assertSee('No repertoire yet')
        ->assertDontSee('Signature pieces');
});

it('ranks signature pieces and ignores other directors', function () {
    $carol = repertoireSong('Carol of the Bells', 'Mykola Leontovich');
    $sleigh = repertoireSong('Sleigh Ride', 'Leroy Anderson');
    $once = repertoireSong('Snow Song', 'Frank Staneck');
    repertoireProgram($this->director, '2024-12-10', $carol, $sleigh);
    repertoireProgram($this->director, '2025-12-10', $carol, $sleigh, $once);
    repertoireProgram($this->director, '2026-12-10', $carol);
    repertoireProgram(User::factory()->create(), '2026-12-10', $once);

    $insights = repertoireInsights($this->director);

    expect($insights->signaturePieces->map(fn (RepertoirePiece $piece): array => [$piece->title, $piece->timesProgrammed])->all())
        ->toBe([['Carol of the Bells', 3], ['Sleigh Ride', 2]])
        ->and($insights->programCount)->toBe(3)
        ->and($insights->pieceCount)->toBe(3)
        ->and($insights->repeatedPercent())->toBe(67);
});

it('combines records that are the same piece', function (array $first, array $second) {
    repertoireProgram($this->director, '2025-12-10', repertoireSong(...$first));
    repertoireProgram($this->director, '2026-12-10', repertoireSong(...$second));

    expect(repertoireInsights($this->director)->pieceCount)->toBe(1);
})->with([
    'composer spelling' => [['Carol of the Bells', 'M. Leontovich'], ['Carol of the Bells', 'Mykola Leontovych']],
    'punctuation' => [['Do You Hear What I Hear', 'Regney and Shayne'], ['Do You Hear What I Hear?', 'Noel Regney, Gloria Shayne']],
    'missing composer' => [['Coventry Carol', null, 'Martin Shaw'], ['Coventry Carol', 'Traditional']],
    'source note' => [['We Go Together', 'Casey and Jacobs'], ['We Go Together (from "Grease")', 'Casey and Jacobs']],
    'composer and arranger swapped' => [['Twas the Night Before Christmas', 'Harry Simeone', 'Ken Darby'], ["'Twas the Night Before Christmas", 'Ken Derby', 'Harry Simeone']],
    'accents' => [['Il Est Né', 'Adolphe Adam'], ['Il Est Ne', 'Adolphe Adam']],
]);

it('keeps different pieces with the same title apart', function (string $first, string $second) {
    repertoireProgram($this->director, '2025-12-10', repertoireSong('Gloria', $first));
    repertoireProgram($this->director, '2026-12-10', repertoireSong('Gloria', $second));

    $insights = repertoireInsights($this->director);

    expect($insights->pieceCount)->toBe(2)->and($insights->signaturePieces)->toBeEmpty();
})->with([
    'different composers' => ['Vivaldi', 'Michael John Trotta'],
    'shared first name' => ['John Rutter', 'John Gardner'],
]);

it('counts a piece once per program', function () {
    repertoireProgram($this->director, '2026-12-10', repertoireSong('Gloria', 'Vivaldi'), repertoireSong('Gloria', 'A. Vivaldi'));

    $insights = repertoireInsights($this->director);

    expect($insights->pieceCount)->toBe(1)->and($insights->signaturePieces)->toBeEmpty();
});

it('suggests only pieces unprogrammed for four years, counting upcoming concerts', function () {
    $old = repertoireSong('White Horses', 'Gwyneth Walker');
    $boundary = repertoireSong('Lullaby', 'John Ness Beck');
    $recent = repertoireSong('Java Jive', 'Ben Oakland');
    $upcoming = repertoireSong('Shenandoah', 'Linda Spevacek');
    repertoireProgram($this->director, '2008-05-10', $old, $upcoming);
    repertoireProgram($this->director, '2010-05-10', $old);
    repertoireProgram($this->director, '2022-12-21', $boundary);
    repertoireProgram($this->director, '2022-12-22', $recent);
    repertoireProgram($this->director, '2027-05-10', $upcoming);

    expect(repertoireInsights($this->director)->bringBackPieces->pluck('title')->all())->toBe(['White Horses', 'Lullaby']);
});

it('explains an empty bring-back list', function (string $date, string $message) {
    $song = repertoireSong('Java Jive', 'Ben Oakland');
    repertoireProgram($this->director, $date, $song);
    repertoireProgram($this->director, '2026-12-10', $song);

    Livewire::actingAs($this->director)->test(Index::class)->assertSee($message);
})->with([
    'short history' => ['2025-12-10', 'This list starts once your programs go back 4 years.'],
    'everything recent' => ['2015-12-10', 'You have programmed all of your older pieces again recently.'],
]);

it('counts new and returning pieces per school year without the earliest one', function () {
    $carol = repertoireSong('Carol of the Bells', 'Mykola Leontovich');
    $sleigh = repertoireSong('Sleigh Ride', 'Leroy Anderson');
    $jive = repertoireSong('Java Jive', 'Ben Oakland');
    repertoireProgram($this->director, '2024-12-10', $carol);
    repertoireProgram($this->director, '2025-12-10', $carol, $sleigh);
    repertoireProgram($this->director, '2026-05-10', $sleigh, $jive);
    repertoireProgram($this->director, '2026-12-10', $carol);

    expect(repertoireInsights($this->director)->seasons
        ->map(fn (RepertoireSeason $season): array => [$season->label, $season->newCount, $season->returningCount, $season->returningPercent()])->all())
        ->toBe([['2026–27', 0, 1, 100], ['2025–26', 2, 1, 33]]);
});

it('renders pieces, credits and seasons', function () {
    $bridge = repertoireSong('Bridge Over Troubled Water', 'Paul Simon', 'Kirby Shaw');
    repertoireProgram($this->director, '2010-05-10', $bridge);
    repertoireProgram($this->director, '2011-05-10', $bridge);

    Livewire::actingAs($this->director)->test(Index::class)
        ->assertSee(['Bridge Over Troubled Water', 'Paul Simon, arr. Kirby Shaw', '2 times', 'Last: May 2011', '2010–11']);
});
