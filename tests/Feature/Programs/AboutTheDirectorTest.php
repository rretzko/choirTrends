<?php

declare(strict_types=1);

use App\Livewire\Programs\Index;
use App\Livewire\Settings\Biography;
use App\Models\Program;
use App\Models\School;
use App\Models\User;
use App\Models\UserBiography;
use App\Models\UserPrivacy;
use Carbon\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-02-19'));

    $this->school = School::factory()->create();
    $this->viewer = User::factory()->withoutTwoFactor()->create(['created_at' => Carbon::parse('2026-01-01')]);
    Program::factory()->for($this->viewer)->for($this->school)->create(['event_date' => '2026-01-15', 'event_name' => 'Viewer Winter Concert']);

    $this->director = User::factory()->withoutTwoFactor()->create(['name' => 'Harriet Bellweather']);
    $this->program = Program::factory()->for($this->director)->for($this->school)->create(['event_date' => '2026-01-20', 'event_name' => 'Bellweather Spring Concert']);
});

afterEach(function () {
    Carbon::setTestNow();
});

test('a director who shares their biography gets an About the Director button that opens it', function () {
    UserBiography::factory()->for($this->director)->visibleToMembers()->userEdited()->create(['content' => '<p><strong>Harriet</strong> leads the choirs.</p>']);

    Livewire::actingAs($this->viewer)->test(Index::class)
        ->assertSeeHtml('showDirectorBiography('.$this->program->id.')')
        ->call('showDirectorBiography', $this->program->id)
        ->assertSet('directorBiographyProgramId', $this->program->id)
        ->assertSee('About the Director')
        ->assertSeeHtml('<strong>Harriet</strong> leads the choirs.')
        ->assertSee('Last Edited');
});

test('a private biography gets no button and cannot be opened', function () {
    UserBiography::factory()->for($this->director)->create(['content' => '<p>Secret words.</p>']);

    Livewire::actingAs($this->viewer)->test(Index::class)
        ->assertDontSeeHtml('showDirectorBiography('.$this->program->id.')')
        ->call('showDirectorBiography', $this->program->id)
        ->assertSet('directorBiographyProgramId', null)
        ->assertDontSee('Secret words.');
});

test('a director without a biography gets no button', function () {
    Livewire::actingAs($this->viewer)->test(Index::class)
        ->assertSee('Bellweather Spring Concert')
        ->assertDontSee('About the Director');
});

test('a director who hides their name or school on programs gets no button', function (array $privacy) {
    UserPrivacy::create(['user_id' => $this->director->id, 'name' => false, 'school' => false, 'ensemble_name' => false, ...$privacy]);
    UserBiography::factory()->for($this->director)->visibleToMembers()->create(['content' => '<p>Shared words.</p>']);

    Livewire::actingAs($this->viewer)->test(Index::class)
        ->assertDontSeeHtml('showDirectorBiography('.$this->program->id.')')
        ->call('showDirectorBiography', $this->program->id)
        ->assertDontSee('Shared words.');
})->with([
    'name hidden' => [['name' => true]],
    'school hidden' => [['school' => true]],
]);

test('a viewer who cannot see all programs cannot open another director\'s biography', function () {
    $newcomer = User::factory()->withoutTwoFactor()->create(['created_at' => Carbon::parse('2026-01-01')]);
    UserBiography::factory()->for($this->director)->visibleToMembers()->create(['content' => '<p>Shared words.</p>']);

    Livewire::actingAs($newcomer)->test(Index::class)
        ->assertSet('filter', 'my')
        ->call('showDirectorBiography', $this->program->id)
        ->assertSet('directorBiographyProgramId', null)
        ->assertDontSee('Shared words.');
});

test('directors see the button on their own programs once they share, even with privacy on', function () {
    UserPrivacy::create(['user_id' => $this->viewer->id, 'name' => true, 'school' => true, 'ensemble_name' => false]);
    UserBiography::factory()->for($this->viewer)->visibleToMembers()->create(['content' => '<p>My shared words.</p>']);
    $ownProgram = $this->viewer->programs()->first();

    Livewire::actingAs($this->viewer)->test(Index::class)
        ->set('filter', 'my')
        ->assertSeeHtml('showDirectorBiography('.$ownProgram->id.')')
        ->call('showDirectorBiography', $ownProgram->id)
        ->assertSee('My shared words.');
});

test('a missing program opens nothing', function () {
    Livewire::actingAs($this->viewer)->test(Index::class)
        ->call('showDirectorBiography', 999999)
        ->assertSet('directorBiographyProgramId', null);
});

test('making the biography private again closes access', function () {
    $biography = UserBiography::factory()->for($this->director)->visibleToMembers()->create(['content' => '<p>Shared words.</p>']);

    $component = Livewire::actingAs($this->viewer)->test(Index::class)
        ->call('showDirectorBiography', $this->program->id)
        ->assertSee('Shared words.');

    $biography->update(['visibility' => 'private']);

    $component->call('$refresh')->assertDontSee('Shared words.');
});

test('the settings page explains when name or school privacy hides the button', function (bool $hidden) {
    UserPrivacy::create(['user_id' => $this->director->id, 'name' => $hidden, 'school' => false, 'ensemble_name' => false]);
    UserBiography::factory()->for($this->director)->visibleToMembers()->create();

    $component = Livewire::actingAs($this->director)->test(Biography::class);

    $hidden
        ? $component->assertSee('will not see an About the Director button')
        : $component->assertDontSee('will not see an About the Director button');
})->with(['name hidden' => [true], 'nothing hidden' => [false]]);
