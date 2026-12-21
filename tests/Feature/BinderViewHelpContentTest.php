<?php

declare(strict_types=1);

use App\Enums\QuickTipStatus;
use App\Mail\OrientationEmail;
use App\Mail\QuickTipEmail;
use App\Models\QuickTip;
use App\Models\User;
use App\Models\UserGuide;
use Database\Seeders\UserGuideSeeder;
use Illuminate\Database\Migrations\Migration;

function binderViewHelpMigration(): Migration
{
    return require database_path('migrations/2026_12_21_140000_add_binder_view_to_programs_user_guide_section.php');
}

function binderViewTipMigration(): Migration
{
    return require database_path('migrations/2026_12_21_150000_add_binder_view_quick_tip.php');
}

function binderViewTip(): ?QuickTip
{
    return QuickTip::query()->where('header', 'Page Through Your Concerts Like a Binder')->first();
}

function programsGuideBody(): string
{
    return UserGuide::query()->where('slug', 'programs')->sole()->body;
}

test('migration adds binder view once and keeps the existing text', function () {
    UserGuide::factory()->create(['slug' => 'programs', 'body' => '<p>Edited by the founder.</p>']);
    $other = UserGuide::factory()->create(['slug' => 'song-titles', 'body' => '<p>Songs.</p>']);
    $migration = binderViewHelpMigration();

    $migration->up();
    $migration->up();

    expect(programsGuideBody())->toBe("<p>Edited by the founder.</p>\n\n".(new UserGuideSeeder)->binderView())
        ->and($other->fresh()->body)->toBe('<p>Songs.</p>');
});

test('rolling back restores the original text', function () {
    UserGuide::factory()->create(['slug' => 'programs', 'body' => '<p>Edited by the founder.</p>']);
    $migration = binderViewHelpMigration();

    $migration->up();
    $migration->down();

    expect(programsGuideBody())->toBe('<p>Edited by the founder.</p>');
});

test('migration does nothing without a programs section', function () {
    $migration = binderViewHelpMigration();

    $migration->up();
    $migration->down();

    expect(UserGuide::query()->count())->toBe(0);
});

test('migration leaves a freshly seeded guide unchanged', function () {
    $this->seed(UserGuideSeeder::class);
    $seeded = programsGuideBody();

    binderViewHelpMigration()->up();

    expect(programsGuideBody())->toBe($seeded)
        ->and(substr_count($seeded, '<h4>Binder View</h4>'))->toBe(1);
});

test('both guides explain the binder view', function () {
    $this->seed(UserGuideSeeder::class);
    $this->actingAs(User::factory()->withoutTwoFactor()->create());

    $this->get(route('user-guide.index', 'programs'))
        ->assertSuccessful()
        ->assertSeeInOrder(['Working with Your Programs', 'Binder View', 'Turning pages']);

    $this->get(route('documentation.programs-guide'))
        ->assertSuccessful()
        ->assertSeeInOrder(['Editing Your Programs', 'Binder View', 'Turning Pages', 'School-Year Tabs']);
});

test('tip migration adds one draft after the last tip, even when run twice', function () {
    QuickTip::factory()->create(['sort_order' => 19, 'status' => QuickTipStatus::Draft]);
    $migration = binderViewTipMigration();

    $migration->up();
    $migration->up();

    expect(QuickTip::query()->count())->toBe(2)
        ->and(binderViewTip()?->status)->toBe(QuickTipStatus::Draft)
        ->and(binderViewTip()?->sort_order)->toBe(20);
});

test('tip migration leaves an empty table for the seeder to fill', function () {
    binderViewTipMigration()->up();

    expect(QuickTip::query()->count())->toBe(0);
});

test('rolling back removes the draft tip but keeps one that was queued or sent', function (QuickTipStatus $status, bool $kept) {
    QuickTip::factory()->create(['sort_order' => 1]);
    $migration = binderViewTipMigration();

    $migration->up();
    binderViewTip()?->update(['status' => $status]);
    $migration->down();

    expect(binderViewTip() !== null)->toBe($kept);
})->with([
    'draft' => [QuickTipStatus::Draft, false],
    'pending' => [QuickTipStatus::Pending, true],
    'sent' => [QuickTipStatus::Sent, true],
]);

test('the tip email explains how to open and use the binder', function () {
    QuickTip::factory()->create(['sort_order' => 1]);
    binderViewTipMigration()->up();

    (new QuickTipEmail(binderViewTip(), User::factory()->withoutTwoFactor()->create()))
        ->assertSeeInOrderInHtml(['<strong>Programs</strong>', '<strong>Binder View</strong>', 'Turn the pages', 'Jump to a school year', 'Add Program']);
});

test('the site guide and orientation email preview mention the binder view under programs', function (string $routeName) {
    $this->actingAs(User::factory()->withoutTwoFactor()->create())
        ->get(route($routeName))
        ->assertSuccessful()
        ->assertSeeInOrder(['Filter the program selections', 'Click "Binder View" to page through your own concerts', 'Upload a photo']);
})->with(['documentation.site-guide', 'documentation.orientation-email']);

test('the orientation email mentions the binder view under programs', function () {
    (new OrientationEmail(User::factory()->withoutTwoFactor()->make()))
        ->assertSeeInOrderInHtml(['Programs</strong>', 'Click "Binder View" to page through your own concerts', 'Add Program</strong>']);
});
