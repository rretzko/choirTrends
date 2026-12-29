<?php

declare(strict_types=1);

use App\Livewire\DigitalPrograms\Configure;
use App\Livewire\DigitalPrograms\GuidedWizard;
use App\Livewire\DigitalPrograms\PowerUserForm;
use App\Models\DigitalProgram;
use App\Models\DigitalProgramRoster;
use App\Models\Program;
use App\Models\School;
use App\Models\SongTitle;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/**
 * Another director's program with songs, a published digital program and a roster: the records an
 * attacker would try to overwrite by sending someone else's ids from the browser.
 *
 * @return array{owner: User, program: Program, dp: DigitalProgram, song: SongTitle}
 */
function victimDigitalProgram(): array
{
    $owner = User::factory()->create();
    $program = Program::factory()->for($owner)->for(School::factory())->create();
    $song = SongTitle::factory()->create();
    $program->songTitles()->attach($song->id, ['sort_order' => 1]);

    $dp = DigitalProgram::factory()->for($owner)->published()->create([
        'program_id' => $program->id,
        'welcome_message' => '<p>Original welcome</p>',
    ]);

    DigitalProgramRoster::create([
        'digital_program_id' => $dp->id,
        'student_name' => 'Victim Student',
        'sort_order' => 1,
    ]);

    return ['owner' => $owner, 'program' => $program, 'dp' => $dp, 'song' => $song];
}

function expectVictimUntouched(array $victim): void
{
    $dp = $victim['dp']->fresh();

    expect($dp->welcome_message)->toBe('<p>Original welcome</p>')
        ->and($dp->is_published)->toBeTrue()
        ->and($dp->rosters()->count())->toBe(1)
        ->and($victim['program']->songTitles()->pluck('song_titles.id')->all())->toBe([$victim['song']->id]);
}

test('the browser cannot change the ids the guided wizard saves to', function (string $property) {
    $victim = victimDigitalProgram();

    $this->actingAs(User::factory()->create());

    expect(fn () => Livewire::test(GuidedWizard::class)->set($property, $victim['dp']->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expectVictimUntouched($victim);
})->with(['digitalProgramId', 'resolvedProgramId']);

test('the browser cannot change the ids the power user form saves to', function (string $property) {
    $victim = victimDigitalProgram();

    $this->actingAs(User::factory()->create());

    expect(fn () => Livewire::test(PowerUserForm::class)->set($property, $victim['dp']->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expectVictimUntouched($victim);
})->with(['digitalProgramId', 'resolvedProgramId']);

test('the browser cannot point the configure page at another program', function (string $property, string $victimKey) {
    $victim = victimDigitalProgram();
    $attacker = User::factory()->create();
    $ownDp = DigitalProgram::factory()->for($attacker)->create();

    $this->actingAs($attacker);

    expect(fn () => Livewire::test(Configure::class, ['digitalProgram' => $ownDp])->set($property, $victim[$victimKey]->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expectVictimUntouched($victim);
})->with([
    'digital program' => ['digitalProgramId', 'dp'],
    'program' => ['resolvedProgramId', 'program'],
]);

test('the guided wizard will not open another director\'s program', function () {
    $victim = victimDigitalProgram();

    $this->actingAs(User::factory()->create());

    expect(fn () => Livewire::test(GuidedWizard::class)
        ->set('startChoice', 'existing')
        ->set('selectedProgramId', $victim['program']->id)
        ->call('nextStep'))
        ->toThrow(ModelNotFoundException::class);

    expectVictimUntouched($victim);
});

test('the power user form will not load another director\'s program', function () {
    $victim = victimDigitalProgram();

    $this->actingAs(User::factory()->create());

    expect(fn () => Livewire::test(PowerUserForm::class)
        ->set('startChoice', 'existing')
        ->set('selectedProgramId', $victim['program']->id)
        ->call('loadProgram'))
        ->toThrow(ModelNotFoundException::class);

    expectVictimUntouched($victim);
});

test('a director still saves their own digital program through the power user form', function () {
    $user = User::factory()->create();
    $program = Program::factory()->for($user)->for(School::factory())->create();
    $dp = DigitalProgram::factory()->for($user)->create(['program_id' => $program->id]);

    $this->actingAs($user);

    Livewire::test(PowerUserForm::class, ['digitalProgram' => $dp])
        ->assertSet('digitalProgramId', $dp->id)
        ->assertSet('resolvedProgramId', $program->id)
        ->set('welcomeMessage', '<p>Our own welcome</p>')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('digital-programs.index'));

    expect($dp->fresh()->welcome_message)->toBe('<p>Our own welcome</p>');
});

test('an assistant still saves the director\'s digital program through the configure page', function () {
    $director = User::factory()->create();
    $assistant = User::factory()->assistant($director)->create();
    $program = Program::factory()->for($director)->for(School::factory())->create();
    $dp = DigitalProgram::factory()->for($director)->create(['program_id' => $program->id]);

    $this->actingAs($assistant);

    Livewire::test(Configure::class, ['digitalProgram' => $dp])
        ->set('welcomeMessage', '<p>Edited by the assistant</p>')
        ->call('save')
        ->assertHasNoErrors();

    expect($dp->fresh()->welcome_message)->toBe('<p>Edited by the assistant</p>');
});
