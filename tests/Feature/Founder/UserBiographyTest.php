<?php

declare(strict_types=1);

use App\Jobs\GenerateUserBiography;
use App\Livewire\Founder\UserBiography;
use App\Livewire\Settings\Biography;
use App\Models\User;
use App\Models\UserBiography as UserBiographyModel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    Queue::fake();
    Cache::flush();
    config(['app.founder' => 'founder@example.com']);
    $this->founder = User::factory()->withoutTwoFactor()->founder()->create();
});

test('the founder can open the page and sees it in the founder menu', function () {
    $this->actingAs($this->founder)
        ->get(route('founder.userBiography'))
        ->assertOk()
        ->assertSee('User Biography');
});

test('other users get 403', function () {
    $user = User::factory()->withoutTwoFactor()->create();

    $this->actingAs($user)->get(route('founder.userBiography'))->assertForbidden();
    Livewire::actingAs($user)->test(UserBiography::class)->assertForbidden();
});

test('guests are redirected to login', function () {
    $this->get(route('founder.userBiography'))->assertRedirect(route('login'));
});

test('searching by name or email lists matching directors but not assistants', function () {
    $director = User::factory()->withoutTwoFactor()->create(['name' => 'Harriet Bellweather', 'email' => 'hb@school.test']);
    User::factory()->withoutTwoFactor()->assistant($director)->create(['name' => 'Bellweather Helper']);
    User::factory()->withoutTwoFactor()->create(['name' => 'Someone Else']);

    Livewire::actingAs($this->founder)->test(UserBiography::class)
        ->set('search', 'Bellw')
        ->assertSee('Bellweather, Harriet')
        ->assertDontSee('Bellweather Helper')
        ->assertDontSee('Someone Else')
        ->set('search', 'hb@school')
        ->assertSee('Bellweather, Harriet')
        ->set('search', 'b')
        ->assertDontSee('Bellweather, Harriet');
});

test('a saved biography is shown, private or not, without asking the AI', function () {
    $biography = UserBiographyModel::factory()->create(['content' => '<p>Saved words.</p>']);

    Livewire::actingAs($this->founder)->test(UserBiography::class)
        ->call('selectUser', $biography->user_id)
        ->assertSee('Saved words.')
        ->assertSee('Private')
        ->assertSee('AI generated')
        ->assertDontSeeHtml('wire:click="edit"')
        ->assertDontSeeHtml('wire:submit="save"');

    Queue::assertNothingPushed();
});

test('without a biography an AI preview is written but never saved', function () {
    $user = User::factory()->withoutTwoFactor()->create();
    $key = GenerateUserBiography::previewCacheKey($user->id);

    $component = Livewire::actingAs($this->founder)->test(UserBiography::class)
        ->call('selectUser', $user->id)
        ->assertSet('generating', true)
        ->assertSee('Writing an AI preview');

    Queue::assertPushed(GenerateUserBiography::class, fn (GenerateUserBiography $job): bool => $job->userId === $user->id && $job->cacheKey === $key);

    Cache::put($key, ['status' => 'completed', 'content' => '<p>Preview words.</p>', 'model' => 'm'], now()->addHour());

    $component->call('checkPreviewStatus')
        ->assertSet('generating', false)
        ->assertSee('Preview words.')
        ->assertSee('Preview only');

    expect(UserBiographyModel::count())->toBe(0)
        ->and(Cache::has(GenerateUserBiography::ownerCacheKey($user->id)))->toBeFalse();
});

test('a finished preview is reused instead of asking the AI again', function () {
    $user = User::factory()->withoutTwoFactor()->create();
    Cache::put(GenerateUserBiography::previewCacheKey($user->id), ['status' => 'completed', 'content' => '<p>Kept preview.</p>'], now()->addHour());

    Livewire::actingAs($this->founder)->test(UserBiography::class)
        ->call('selectUser', $user->id)
        ->assertSee('Kept preview.');

    Queue::assertNothingPushed();
});

test('a failed preview can be retried', function () {
    $user = User::factory()->withoutTwoFactor()->create();
    Cache::put(GenerateUserBiography::previewCacheKey($user->id), ['status' => 'failed', 'error' => 'x'], now()->addHour());

    Livewire::actingAs($this->founder)->test(UserBiography::class)
        ->call('selectUser', $user->id)
        ->assertSee('could not be written')
        ->call('retryPreview')
        ->assertSet('generating', true);

    Queue::assertPushed(GenerateUserBiography::class, 1);
});

test('the director\'s own page does not pick up the founder\'s preview', function () {
    $user = User::factory()->withoutTwoFactor()->create();
    Cache::put(GenerateUserBiography::previewCacheKey($user->id), ['status' => 'completed', 'content' => '<p>Preview words.</p>'], now()->addHour());

    Livewire::actingAs($user)->test(Biography::class)
        ->call('checkGenerationStatus');

    expect(UserBiographyModel::count())->toBe(0);
});

test('selecting an assistant or a missing user does nothing', function () {
    $director = User::factory()->withoutTwoFactor()->create();
    $assistant = User::factory()->withoutTwoFactor()->assistant($director)->create();

    Livewire::actingAs($this->founder)->test(UserBiography::class)
        ->call('selectUser', $assistant->id)
        ->assertSet('selectedUserId', null)
        ->call('selectUser', 999999)
        ->assertSet('selectedUserId', null);

    Queue::assertNothingPushed();
});
