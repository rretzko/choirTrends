<?php

declare(strict_types=1);

use App\Jobs\GenerateUserBiography;
use App\Jobs\ProcessProgram;
use App\Jobs\ProcessRepertoireSearch;
use App\Livewire\Dashboard\RepertoireFinder;
use App\Livewire\Programs\Index as ProgramsIndex;
use App\Livewire\Settings\Biography;
use App\Livewire\Settings\ProfileSchools;
use App\Livewire\SongTitles\Index as SongTitlesIndex;
use App\Models\Program;
use App\Models\School;
use App\Models\User;
use App\Models\UserBiography;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    config([
        'app.founder' => 'founder@example.com',
        'services.anthropic.api_key' => 'test-api-key',
        'services.anthropic.api_version' => '2023-06-01',
        'services.repertoire_search.user_hourly_limit' => 3,
        'services.repertoire_search.user_daily_limit' => 5,
        'services.ai_limits.program_uploads_per_hour' => 2,
        'services.ai_limits.biography_regenerations_per_day' => 2,
    ]);
});

// ── Program details and the "All" gate ───────────────────────────────────────

test('a director without access to All cannot open another director\'s program details', function () {
    $user = User::factory()->create(['created_at' => now()->subYears(2)]);
    $other = Program::factory()->for(User::factory())->for(School::factory())->create(['event_name' => 'Their Concert']);

    $this->actingAs($user);

    $component = Livewire::test(ProgramsIndex::class);

    expect($component->instance()->canViewAll())->toBeFalse();

    $component->call('showProgramDetails', $other->id)
        ->assertSet('selectedProgram', null);
});

test('a director without access to All still opens their own program details', function () {
    $user = User::factory()->create(['created_at' => now()->subYears(2)]);
    $own = Program::factory()->for($user)->for(School::factory())->create(['event_name' => 'Our Concert']);

    $this->actingAs($user);

    Livewire::test(ProgramsIndex::class)
        ->call('showProgramDetails', $own->id)
        ->assertSet('selectedProgram.id', $own->id);
});

test('a director with access to All opens any program\'s details', function () {
    $user = User::factory()->create();
    $other = Program::factory()->for(User::factory())->for(School::factory())->create();

    $this->actingAs($user);

    Livewire::test(ProgramsIndex::class)
        ->call('showProgramDetails', $other->id)
        ->assertSet('selectedProgram.id', $other->id);
});

// ── AI search limits ─────────────────────────────────────────────────────────

test('song titles AI search stops at the hourly limit', function () {
    Queue::fake();
    $user = User::factory()->create();
    $this->actingAs($user);

    $component = Livewire::test(SongTitlesIndex::class);

    foreach (range(1, 3) as $i) {
        $component->call('resetAiSearch')->set('aiQuery', "Upbeat spring pieces {$i}")->call('askAi')->assertSet('aiError', null);
    }

    $component->call('resetAiSearch')->set('aiQuery', 'One more search please')->call('askAi')
        ->assertSet('aiSearching', false)
        ->assertSet('aiError', 'You have reached the limit for AI searches for now. Please try again later.');

    Queue::assertPushed(ProcessRepertoireSearch::class, 3);
});

test('the dashboard and song titles share the same limit', function () {
    Queue::fake();
    $user = User::factory()->create();
    $this->actingAs($user);

    $songTitles = Livewire::test(SongTitlesIndex::class);

    foreach (range(1, 3) as $i) {
        $songTitles->call('resetAiSearch')->set('aiQuery', "Pieces for SATB {$i}")->call('askAi');
    }

    Livewire::test(RepertoireFinder::class)
        ->set('query', 'Pieces for treble choir')
        ->call('askAi')
        ->assertSet('aiError', 'You have reached the limit for AI searches for now. Please try again later.');

    Queue::assertPushed(ProcessRepertoireSearch::class, 3);
});

test('the daily limit holds after the hourly one resets', function () {
    Queue::fake();
    $user = User::factory()->create();
    $this->actingAs($user);

    $component = Livewire::test(SongTitlesIndex::class);

    foreach (range(1, 3) as $i) {
        $component->call('resetAiSearch')->set('aiQuery', "Morning search {$i}")->call('askAi');
    }

    $this->travel(61)->minutes();

    foreach (range(1, 3) as $i) {
        $component->call('resetAiSearch')->set('aiQuery', "Afternoon search {$i}")->call('askAi');
    }

    Queue::assertPushed(ProcessRepertoireSearch::class, 5);
});

test('the founder has no AI search limit', function () {
    Queue::fake();
    $founder = User::factory()->withoutTwoFactor()->founder()->create();
    $this->actingAs($founder);

    $component = Livewire::test(SongTitlesIndex::class);

    foreach (range(1, 6) as $i) {
        $component->call('resetAiSearch')->set('aiQuery', "Founder search {$i}")->call('askAi')->assertSet('aiError', null);
    }

    Queue::assertPushed(ProcessRepertoireSearch::class, 6);
});

// ── Program upload limit ─────────────────────────────────────────────────────

test('program uploads stop at the hourly limit with a message', function () {
    Queue::fake();
    $user = User::factory()->create();
    $this->actingAs($user);

    foreach (range(1, 2) as $i) {
        $this->post(route('addProgram.store'), ['program_uris' => "https://school.example/program-{$i}"])
            ->assertRedirect(route('addProgram'))
            ->assertSessionHasNoErrors();
    }

    $this->post(route('addProgram.store'), ['program_uris' => 'https://school.example/program-3'])
        ->assertRedirect(route('addProgram'))
        ->assertSessionHasErrors('error');

    Queue::assertPushed(ProcessProgram::class, 2);
});

test('one director reaching the upload limit does not block another', function () {
    Queue::fake();
    $first = User::factory()->create();
    $second = User::factory()->create();

    foreach (range(1, 3) as $i) {
        $this->actingAs($first)->post(route('addProgram.store'), ['program_uris' => "https://school.example/{$i}"]);
    }

    $this->actingAs($second)
        ->post(route('addProgram.store'), ['program_uris' => 'https://school.example/mine'])
        ->assertSessionHasNoErrors();

    Queue::assertPushed(ProcessProgram::class, 3);
});

// ── Biography regeneration limit ─────────────────────────────────────────────

test('update with AI stops at the daily limit', function () {
    Queue::fake();
    $user = User::factory()->create();
    UserBiography::factory()->for($user)->create();
    $this->actingAs($user);

    $component = Livewire::test(Biography::class);

    foreach (range(1, 2) as $i) {
        cache()->forget(GenerateUserBiography::ownerCacheKey($user->id));
        $component->call('regenerate')->assertSet('generationError', null);
    }

    cache()->forget(GenerateUserBiography::ownerCacheKey($user->id));

    $component->call('regenerate')
        ->assertSet('generationError', 'You have updated your biography with AI several times today. Please try again tomorrow, or edit it yourself.');

    Queue::assertPushed(GenerateUserBiography::class, 2);

    RateLimiter::clear('biography-regenerate|'.$user->id);
});

// ── Shared schools ───────────────────────────────────────────────────────────

test('a school only this director uses can still be edited', function () {
    $user = User::factory()->create();
    $school = School::factory()->create(['school_name' => 'Lincoln High School']);
    $user->schools()->attach($school);

    $this->actingAs($user);

    Livewire::test(ProfileSchools::class)
        ->call('openEditModal', $school->id)
        ->assertSet('schoolDetailsEditable', true)
        ->set('schoolName', 'Lincoln High School North')
        ->call('saveSchool')
        ->assertHasNoErrors();

    expect($school->fresh()->school_name)->toBe('Lincoln High School North');
});

test('a school another director is linked to cannot be renamed by joining it', function (string $sharedBy) {
    $user = User::factory()->create();
    $school = School::factory()->create(['school_name' => 'Lincoln High School']);
    $other = User::factory()->create();

    if ($sharedBy === 'linked') {
        $other->schools()->attach($school);
    } else {
        Program::factory()->for($other)->for($school)->create();
    }

    $user->schools()->attach($school);

    $this->actingAs($user);

    Livewire::test(ProfileSchools::class)
        ->call('openEditModal', $school->id)
        ->assertSet('schoolDetailsEditable', false)
        ->assertSee('Other directors use this school too')
        ->set('schoolName', 'Hijacked Name')
        ->set('postalCode', '00000')
        ->call('saveSchool')
        ->assertHasErrors('schoolName');

    expect($school->fresh()->school_name)->toBe('Lincoln High School');
})->with(['linked', 'has programs']);

test('the founder can still edit a shared school', function () {
    $founder = User::factory()->withoutTwoFactor()->founder()->create();
    $school = School::factory()->create(['school_name' => 'Lincoln High School']);
    User::factory()->create()->schools()->attach($school);
    $founder->schools()->attach($school);

    $this->actingAs($founder);

    Livewire::test(ProfileSchools::class)
        ->call('openEditModal', $school->id)
        ->assertSet('schoolDetailsEditable', true)
        ->set('schoolName', 'Lincoln High School (Corrected)')
        ->call('saveSchool')
        ->assertHasNoErrors();

    expect($school->fresh()->school_name)->toBe('Lincoln High School (Corrected)');
});

test('the school being edited cannot be switched from the browser', function () {
    $user = User::factory()->create();
    $school = School::factory()->create();
    $user->schools()->attach($school);

    $this->actingAs($user);

    expect(fn () => Livewire::test(ProfileSchools::class)
        ->call('openEditModal', $school->id)
        ->set('editingSchoolId', School::factory()->create()->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});
