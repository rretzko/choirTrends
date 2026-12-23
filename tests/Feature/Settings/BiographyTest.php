<?php

declare(strict_types=1);

use App\Enums\AuthorshipType;
use App\Enums\BiographyVisibility;
use App\Jobs\GenerateUserBiography;
use App\Livewire\Settings\Biography;
use App\Models\User;
use App\Models\UserBiography;
use App\Models\UserBiographyRevision;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    Queue::fake();
    Cache::flush();
    config(['app.founder' => 'founder@example.com']);
});

function finishBiographyGeneration(User $user, string $content = '<p>A new AI biography.</p>'): void
{
    Cache::put(GenerateUserBiography::ownerCacheKey($user->id), [
        'status' => 'completed',
        'content' => $content,
        'model' => 'claude-sonnet-5-5',
    ], now()->addHour());
}

test('the settings menu links to the biography page between profile and password', function () {
    $user = User::factory()->withoutTwoFactor()->create();

    $this->actingAs($user)
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertSeeInOrder([route('profile.edit'), route('biography.edit'), route('user-password.edit')]);
});

test('assistants cannot open the biography page', function () {
    $director = User::factory()->withoutTwoFactor()->create();
    $assistant = User::factory()->withoutTwoFactor()->assistant($director)->create();

    $this->actingAs($assistant)->get(route('biography.edit'))->assertRedirect(route('digital-programs.index'));

    Livewire::actingAs($assistant)->test(Biography::class)->assertForbidden();
    Queue::assertNothingPushed();
});

test('guests are redirected to login', function () {
    $this->get(route('biography.edit'))->assertRedirect(route('login'));
});

test('the first visit asks the AI to write a biography', function () {
    $user = User::factory()->withoutTwoFactor()->create();

    Livewire::actingAs($user)
        ->test(Biography::class)
        ->call('startInitialGeneration')
        ->assertSet('generating', true)
        ->assertSee('Writing your biography');

    Queue::assertPushed(GenerateUserBiography::class, fn (GenerateUserBiography $job): bool => $job->userId === $user->id
        && $job->cacheKey === GenerateUserBiography::ownerCacheKey($user->id));
    expect(UserBiography::count())->toBe(0);
});

test('a finished biography is saved as private and AI generated', function () {
    $user = User::factory()->withoutTwoFactor()->create();

    $component = Livewire::actingAs($user)->test(Biography::class)->call('startInitialGeneration');

    finishBiographyGeneration($user);

    $component->call('checkGenerationStatus')
        ->assertSet('generating', false)
        ->assertSee('A new AI biography.')
        ->assertSee('AI generated')
        ->assertSee('Last Updated');

    $biography = $user->fresh()->biography;
    expect($biography->authorship_type)->toBe(AuthorshipType::Ai)
        ->and($biography->visibility)->toBe(BiographyVisibility::Private)
        ->and($biography->ai_generated_at)->not->toBeNull()
        ->and(Cache::has(GenerateUserBiography::ownerCacheKey($user->id)))->toBeFalse();
});

test('visiting again with a biography does not ask the AI', function () {
    $biography = UserBiography::factory()->create();

    Livewire::actingAs($biography->user)
        ->test(Biography::class)
        ->call('startInitialGeneration')
        ->assertSet('generating', false);

    Queue::assertNothingPushed();
});

test('a failed generation shows an error and saves nothing', function () {
    $user = User::factory()->withoutTwoFactor()->create();
    Cache::put(GenerateUserBiography::ownerCacheKey($user->id), ['status' => 'failed', 'error' => 'boom'], now()->addHour());

    Livewire::actingAs($user)
        ->test(Biography::class)
        ->call('checkGenerationStatus')
        ->assertSet('generating', false)
        ->assertSee('could not be written');

    expect(UserBiography::count())->toBe(0);
});

test('impersonating a user without a biography does not create one', function () {
    $user = User::factory()->withoutTwoFactor()->create();
    finishBiographyGeneration($user);

    session(['impersonating_from' => 999]);

    Livewire::actingAs($user)
        ->test(Biography::class)
        ->call('startInitialGeneration')
        ->call('checkGenerationStatus')
        ->assertSet('generating', false)
        ->assertSee('does not have a biography yet')
        ->assertSee('Read-only while impersonating');

    Queue::assertNothingPushed();
    expect(UserBiography::count())->toBe(0);
});

test('impersonating cannot edit, update, restore or change visibility', function (string $method, array $arguments) {
    $biography = UserBiography::factory()->create();

    session(['impersonating_from' => 999]);

    Livewire::actingAs($biography->user)
        ->test(Biography::class)
        ->call($method, ...$arguments)
        ->assertForbidden();

    Queue::assertNothingPushed();
})->with([
    'edit' => ['edit', []],
    'save' => ['save', []],
    'regenerate' => ['regenerate', []],
    'restore' => ['restorePrevious', []],
]);

test('impersonating cannot change visibility', function () {
    $biography = UserBiography::factory()->create();

    session(['impersonating_from' => 999]);

    Livewire::actingAs($biography->user)
        ->test(Biography::class)
        ->set('visibility', 'members')
        ->assertForbidden();

    expect($biography->fresh()->visibility)->toBe(BiographyVisibility::Private);
});

test('editing saves cleaned rich text and marks it as edited by the user', function () {
    $biography = UserBiography::factory()->create();

    Livewire::actingAs($biography->user)
        ->test(Biography::class)
        ->call('edit')
        ->assertSet('editing', true)
        ->assertSet('content', $biography->content)
        ->set('content', '<p><strong>Bold</strong> new text<script>alert(1)</script></p>')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('editing', false)
        ->assertSee('Edited by you')
        ->assertSee('Last Edited');

    $biography->refresh();
    expect($biography->content)->toContain('<strong>Bold</strong> new text')
        ->and($biography->content)->not->toContain('script')
        ->and($biography->authorship_type)->toBe(AuthorshipType::User)
        ->and($biography->edited_at)->not->toBeNull();
});

test('an empty biography cannot be saved', function (string $content) {
    $biography = UserBiography::factory()->create();

    Livewire::actingAs($biography->user)
        ->test(Biography::class)
        ->call('edit')
        ->set('content', $content)
        ->call('save')
        ->assertHasErrors('content');

    expect($biography->fresh()->authorship_type)->toBe(AuthorshipType::Ai);
})->with([
    'blank' => [''],
    'empty paragraph' => ['<p></p>'],
    'only a script' => ['<script>alert(1)</script>'],
]);

test('visibility can be shared with members and made private again', function () {
    $biography = UserBiography::factory()->create();

    $component = Livewire::actingAs($biography->user)->test(Biography::class)
        ->assertSet('visibility', 'private')
        ->set('visibility', 'members');

    expect($biography->fresh()->visibility)->toBe(BiographyVisibility::Members);

    $component->set('visibility', 'private');
    expect($biography->fresh()->visibility)->toBe(BiographyVisibility::Private);
});

test('an unknown visibility is rejected', function () {
    $biography = UserBiography::factory()->create();

    Livewire::actingAs($biography->user)->test(Biography::class)
        ->set('visibility', 'public')
        ->assertHasErrors('visibility');

    expect($biography->fresh()->visibility)->toBe(BiographyVisibility::Private);
});

test('updating with AI keeps the edited version and replaces it', function () {
    $biography = UserBiography::factory()->userEdited()->create(['content' => '<p>My own words.</p>']);

    $component = Livewire::actingAs($biography->user)->test(Biography::class)
        ->assertSee('Your edits will be replaced')
        ->call('regenerate')
        ->assertSet('generating', true);

    Queue::assertPushed(GenerateUserBiography::class);

    finishBiographyGeneration($biography->user, '<p>Fresh AI words.</p>');
    $component->call('checkGenerationStatus')->assertSee('Fresh AI words.')->assertSee('Restore previous version');

    $biography->refresh();
    expect($biography->content)->toBe('<p>Fresh AI words.</p>')
        ->and($biography->authorship_type)->toBe(AuthorshipType::Ai)
        ->and($biography->revisions()->count())->toBe(1)
        ->and($biography->revisions()->first()->content)->toBe('<p>My own words.</p>')
        ->and($biography->revisions()->first()->authorship_type)->toBe(AuthorshipType::User);
});

test('restoring brings back the version before the AI update', function () {
    $biography = UserBiography::factory()->create(['content' => '<p>AI words.</p>']);
    $editedAt = now()->subDays(3)->startOfSecond();
    UserBiographyRevision::factory()->for($biography, 'biography')->create([
        'content' => '<p>My own words.</p>',
        'authorship_type' => AuthorshipType::User,
        'edited_at' => $editedAt,
    ]);

    Livewire::actingAs($biography->user)->test(Biography::class)
        ->call('restorePrevious')
        ->assertSee('My own words.')
        ->assertDontSee('Restore previous version');

    $biography->refresh();
    expect($biography->content)->toBe('<p>My own words.</p>')
        ->and($biography->authorship_type)->toBe(AuthorshipType::User)
        ->and($biography->edited_at->equalTo($editedAt))->toBeTrue()
        ->and($biography->revisions()->count())->toBe(0);
});

test('restoring with no earlier version changes nothing', function () {
    $biography = UserBiography::factory()->create(['content' => '<p>AI words.</p>']);

    Livewire::actingAs($biography->user)->test(Biography::class)->call('restorePrevious');

    expect($biography->fresh()->content)->toBe('<p>AI words.</p>');
});

test('a director only ever sees their own biography', function () {
    UserBiography::factory()->create(['content' => '<p>Someone else.</p>']);
    $user = User::factory()->withoutTwoFactor()->create();

    Livewire::actingAs($user)->test(Biography::class)->assertDontSee('Someone else.');
});

test('a request that vanished from the cache shows an error so the director can try again', function () {
    $user = User::factory()->withoutTwoFactor()->create();

    $component = Livewire::actingAs($user)->test(Biography::class)->call('startInitialGeneration');

    Cache::forget(GenerateUserBiography::ownerCacheKey($user->id));

    $component->call('checkGenerationStatus')
        ->assertSet('generating', false)
        ->assertSee('took too long')
        ->call('startInitialGeneration')
        ->assertSet('generating', true);

    Queue::assertPushed(GenerateUserBiography::class, 2);
});
