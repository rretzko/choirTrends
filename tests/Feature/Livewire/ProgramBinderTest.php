<?php

declare(strict_types=1);

use App\Livewire\Programs\Binder;
use App\Models\Artist;
use App\Models\Ensemble;
use App\Models\Program;
use App\Models\School;
use App\Models\SongTitle;
use App\Models\User;
use App\Services\BinderPage;
use App\Services\BinderService;
use Illuminate\Support\Collection;
use Livewire\Livewire;

beforeEach(function () {
    $this->director = User::factory()->withoutTwoFactor()->create(['name' => 'Jordan Rivers']);
});

function binderProgram(User $user, string $name, string $date, array $songsPerEnsemble = []): Program
{
    $program = Program::factory()->for($user)->create(['event_name' => $name, 'event_date' => $date, 'director_name' => $user->name]);
    $ensembleOrder = 0;

    foreach ($songsPerEnsemble as $ensembleName => $count) {
        $ensemble = Ensemble::factory()->create(['ensemble_name' => $ensembleName, 'school_id' => $program->school_id]);
        $ensembleOrder++;

        foreach (range(1, $count) as $order) {
            $song = SongTitle::query()->create(['song_title' => "{$name} {$ensembleName} {$order}"]);
            $program->songTitles()->attach($song->id, ['ensemble_id' => $ensemble->id, 'sort_order' => $order, 'ensemble_sort_order' => $ensembleOrder]);
        }
    }

    return $program;
}

/**
 * @return Collection<int, BinderPage>
 */
function binderPages(User $user): Collection
{
    return app(BinderService::class)->pagesFor($user->id);
}

/**
 * @return list<list<array{0: string|null, 1: bool, 2: int}>>
 */
function binderLayout(User $user): array
{
    return binderPages($user)
        ->map(fn (BinderPage $page): array => array_map(
            fn (array $section): array => [$section['ensemble'], $section['continued'], count($section['songs'])],
            $page->sections,
        ))
        ->all();
}

it('requires a signed-in user', function () {
    $this->get(route('programs.binder'))->assertRedirect(route('login'));
});

it('is not open to assistants', function () {
    $assistant = User::factory()->withoutTwoFactor()->assistant($this->director)->create();

    $this->actingAs($assistant)->get(route('programs.binder'))->assertRedirect();
});

it('is linked from the programs page only when the director has programs', function () {
    $this->actingAs($this->director)->get(route('programs.index'))->assertDontSee(route('programs.binder'));

    binderProgram($this->director, 'Winter Concert', '2025-12-10');

    $this->actingAs($this->director)->get(route('programs.index'))->assertSee(route('programs.binder'));
});

it('invites a director with no programs to add one', function () {
    Livewire::actingAs($this->director)->test(Binder::class)
        ->assertSee('Your binder is empty')
        ->assertSee(route('addProgram'))
        ->assertDontSee('Open binder');
});

it('shows only the directors own programs, most recent first, with a tab for each school year', function () {
    binderProgram($this->director, 'Spring Concert', '2025-05-10');
    binderProgram($this->director, 'Summer Sing', '2025-08-01');
    binderProgram($this->director, 'Winter Concert', '2025-12-10');
    binderProgram(User::factory()->create(), 'Somebody Else', '2025-12-11');

    Livewire::actingAs($this->director)->test(Binder::class)
        ->assertSeeInOrder(['2025–26', '2024–25', 'Jordan Rivers', '3 concerts', 'Winter Concert', 'Summer Sing', 'Spring Concert'])
        ->assertViewHas('tabs', fn (Collection $tabs): bool => $tabs->all() === [0 => '2025–26', 2 => '2024–25'])
        ->assertDontSee('Somebody Else');
});

it('lists songs by ensemble in concert order with composer and arranger', function () {
    $program = binderProgram($this->director, 'Winter Concert', '2025-12-10', ['Concert Choir' => 1, 'Treble Choir' => 1]);
    $song = $program->songTitles->first();
    $song->update([
        'composer_id' => Artist::factory()->create(['artist_name' => 'Ola Gjeilo'])->id,
        'arranger_id' => Artist::factory()->create(['artist_name' => 'Pat Example'])->id,
    ]);

    Livewire::actingAs($this->director)->test(Binder::class)
        ->assertSeeInOrder(['Concert Choir', 'Winter Concert Concert Choir 1', 'Ola Gjeilo, arr. Pat Example', 'Treble Choir', 'Winter Concert Treble Choir 1'])
        ->assertSee(route('programs.edit', $program));
});

it('continues a long ensemble onto the next page', function () {
    binderProgram($this->director, 'Festival', '2025-12-10', ['Concert Choir' => 15]);

    expect(binderLayout($this->director))->toBe([
        [['Concert Choir', false, 12]],
        [['Concert Choir', true, 3]],
    ]);

    Livewire::actingAs($this->director)->test(Binder::class)
        ->assertSeeInOrder(['Part 1 of 2', 'Part 2 of 2', 'Concert Choir (continued)'])
        ->assertSee('1 concert');
});

it('moves an ensemble that fits on one page to the next page instead of splitting it', function () {
    binderProgram($this->director, 'Festival', '2025-12-10', ['Concert Choir' => 8, 'Treble Choir' => 6, 'Bass Choir' => 6]);

    expect(binderLayout($this->director))->toBe([
        [['Concert Choir', false, 8]],
        [['Treble Choir', false, 6], ['Bass Choir', false, 6]],
    ]);
});

it('gives a program without songs its own page', function () {
    binderProgram($this->director, 'Pops Night', '2025-12-10');

    expect(binderLayout($this->director))->toBe([[]]);

    Livewire::actingAs($this->director)->test(Binder::class)
        ->assertSee('Pops Night')
        ->assertSee('No songs have been added to this program yet.');
});

it('leaves out the ensemble heading when a program has no ensembles', function () {
    $program = binderProgram($this->director, 'Pops Night', '2025-12-10');
    $program->songTitles()->attach(SongTitle::query()->create(['song_title' => 'Shenandoah'])->id, ['sort_order' => 1]);

    expect(binderLayout($this->director))->toBe([[[null, false, 1]]]);
});

it('counts schools on the cover when there are more than three', function () {
    foreach (range(1, 4) as $number) {
        binderProgram($this->director, "Concert {$number}", "2025-0{$number}-10")
            ->update(['school_id' => School::factory()->create(['school_name' => "School Number {$number}"])->id]);
    }

    Livewire::actingAs($this->director)->test(Binder::class)->assertSee('4 schools and organizations');
});
