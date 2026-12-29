<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureUserIsFounder;
use App\Livewire\Founder\ChangeUserPassword;
use App\Livewire\Founder\CreateProgram;
use App\Livewire\Founder\CreateUser;
use App\Livewire\Founder\Dashboard;
use App\Livewire\Founder\Duplicates;
use App\Livewire\Founder\ImpersonateUser;
use App\Livewire\Founder\ImportSongs;
use App\Livewire\Founder\Issues;
use App\Livewire\Founder\Newsletter;
use App\Livewire\Founder\QuickTipForm;
use App\Livewire\Founder\QuickTips;
use App\Livewire\Founder\SongTitleConflicts;
use App\Livewire\Founder\UserBiography;
use App\Livewire\Founder\UserGuideEditor;
use App\Livewire\Founder\Users;
use App\Mail\Newsletter as NewsletterMailable;
use App\Models\QuickTip;
use App\Models\User;
use App\Models\UserGuide;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.founder' => 'founder@example.com']);
});

dataset('founder components', [
    'change user password' => ChangeUserPassword::class,
    'create program' => CreateProgram::class,
    'create user' => CreateUser::class,
    'dashboard' => Dashboard::class,
    'duplicates' => Duplicates::class,
    'impersonate' => ImpersonateUser::class,
    'import songs' => ImportSongs::class,
    'issues' => Issues::class,
    'newsletter' => Newsletter::class,
    'quick tip form' => QuickTipForm::class,
    'quick tips' => QuickTips::class,
    'song title conflicts' => SongTitleConflicts::class,
    'user biography' => UserBiography::class,
    'user guide editor' => UserGuideEditor::class,
    'users' => Users::class,
]);

test('every founder component refuses a director', function (string $component) {
    Livewire::actingAs(User::factory()->withoutTwoFactor()->create())
        ->test($component)
        ->assertForbidden();
})->with('founder components');

test('every founder component still loads for the founder', function (string $component) {
    Livewire::actingAs(User::factory()->withoutTwoFactor()->founder()->create())
        ->test($component)
        ->assertSuccessful();
})->with('founder components');

test('livewire re-checks the founder middleware on every update request', function () {
    expect(Livewire::getPersistentMiddleware())->toContain(EnsureUserIsFounder::class);
});

test('a founder page left open cannot send the newsletter for someone else', function () {
    Mail::fake();

    founderPageUsedBy(User::factory()->withoutTwoFactor()->create(), Newsletter::class)
        ->call('sendToAll')
        ->assertForbidden();

    Mail::assertNotSent(NewsletterMailable::class);
    Mail::assertNotQueued(NewsletterMailable::class);
});

test('a founder page left open cannot delete a quick tip for someone else', function () {
    $tip = QuickTip::factory()->create();

    founderPageUsedBy(User::factory()->withoutTwoFactor()->create(), QuickTips::class, fn (Testable $page) => $page->call('confirmDelete', $tip->id))
        ->call('delete')
        ->assertForbidden();

    expect(QuickTip::find($tip->id))->not->toBeNull();
});

test('a founder page left open cannot change the user guide for someone else', function () {
    $section = UserGuide::factory()->create(['body' => '<p>Original</p>']);

    founderPageUsedBy(User::factory()->withoutTwoFactor()->create(), UserGuideEditor::class, fn (Testable $page) => $page->call('editSection', $section->id))
        ->call('moveDown', $section->id)
        ->assertForbidden();

    expect($section->fresh()->body)->toBe('<p>Original</p>');
});
