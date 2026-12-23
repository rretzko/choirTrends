<?php

declare(strict_types=1);

use App\Enums\QuickTipStatus;
use App\Livewire\Settings\Biography;
use App\Mail\QuickTipEmail;
use App\Models\QuickTip;
use App\Models\User;
use App\Models\UserBiography;
use App\Models\UserBiographyRevision;
use Illuminate\Database\Migrations\Migration;

function biographyTipMigration(): Migration
{
    return require database_path('migrations/2026_12_23_170000_add_biography_quick_tip.php');
}

function biographyTip(): ?QuickTip
{
    return QuickTip::query()->where('header', 'Skip the Blank Page: Let AI Draft Your Bio')->first();
}

test('tip migration adds one draft after the last tip, even when run twice', function () {
    QuickTip::factory()->create(['sort_order' => 20, 'status' => QuickTipStatus::Draft]);
    $migration = biographyTipMigration();

    $migration->up();
    $migration->up();

    expect(QuickTip::query()->count())->toBe(2)
        ->and(biographyTip()?->status)->toBe(QuickTipStatus::Draft)
        ->and(biographyTip()?->sort_order)->toBe(21);
});

test('tip migration leaves an empty table for the seeder to fill', function () {
    biographyTipMigration()->up();

    expect(QuickTip::query()->count())->toBe(0);
});

test('rolling back removes the draft tip but keeps one that was queued or sent', function (QuickTipStatus $status, bool $kept) {
    QuickTip::factory()->create(['sort_order' => 1]);
    $migration = biographyTipMigration();

    $migration->up();
    biographyTip()?->update(['status' => $status]);
    $migration->down();

    expect(biographyTip() !== null)->toBe($kept);
})->with([
    'draft' => [QuickTipStatus::Draft, false],
    'pending' => [QuickTipStatus::Pending, true],
    'sent' => [QuickTipStatus::Sent, true],
]);

test('the tip email explains how to find, edit, refresh and download the biography', function () {
    QuickTip::factory()->create(['sort_order' => 1]);
    biographyTipMigration()->up();

    (new QuickTipEmail(biographyTip(), User::factory()->withoutTwoFactor()->create()))
        ->assertHasSubject('ChoirTrends Quick Tip: Skip the Blank Page: Let AI Draft Your Bio in 90 Seconds')
        ->assertSeeInOrderInHtml([
            'blank page',
            '<strong>Profile</strong>',
            '<strong>Biography</strong>',
            '<strong>Edit</strong>',
            '<strong>Update with AI</strong>',
            '<strong>Restore previous version</strong>',
            '<strong>Download PDF</strong>',
            'Read it before you send it',
            'private',
        ]);
});

test('the buttons the tip names exist on the biography page', function () {
    $biography = UserBiography::factory()->create();
    UserBiographyRevision::factory()->for($biography, 'biography')->create();

    Livewire\Livewire::actingAs($biography->user)
        ->test(Biography::class)
        ->assertSee(['Edit', 'Update with AI', 'Restore previous version', 'Download PDF']);
});
