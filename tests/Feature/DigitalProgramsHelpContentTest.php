<?php

declare(strict_types=1);

use App\Enums\QuickTipStatus;
use App\Mail\OrientationEmail;
use App\Models\QuickTip;
use App\Models\User;
use App\Models\UserGuide;
use Database\Seeders\UserGuideSeeder;
use Illuminate\Database\Migrations\Migration;

function digitalProgramsHelpMigration(): Migration
{
    return require database_path('migrations/2026_12_08_161923_add_digital_programs_quick_tip_and_user_guide_section.php');
}

function seedExistingGuideAndTips(): void
{
    foreach (['quick-start', 'programs', 'song-titles', 'feedback', 'page-conventions'] as $index => $slug) {
        UserGuide::factory()->create(['slug' => $slug, 'title' => $slug, 'sort_order' => $index + 1]);
    }

    QuickTip::factory()->create(['sort_order' => 1, 'status' => QuickTipStatus::Sent]);
    QuickTip::factory()->create(['sort_order' => 16, 'status' => QuickTipStatus::Sent]);
}

test('migration adds the guide section after song titles and shifts later sections', function () {
    seedExistingGuideAndTips();

    digitalProgramsHelpMigration()->up();

    expect(UserGuide::query()->orderBy('sort_order')->pluck('slug')->all())
        ->toBe(['quick-start', 'programs', 'song-titles', 'digital-programs', 'feedback', 'page-conventions'])
        ->and(UserGuide::query()->orderBy('sort_order')->pluck('sort_order')->all())->toBe([1, 2, 3, 4, 5, 6]);

    $section = UserGuide::query()->where('slug', 'digital-programs')->sole();

    expect($section->title)->toBe('Digital Programs')
        ->and($section->is_published)->toBeTrue()
        ->and($section->body)->toBe((new UserGuideSeeder)->bodyFor('digital-programs'))
        ->and($section->body)->toContain('Create Assistant Login');
});

test('migration adds the quick tip as a draft after the last tip', function () {
    seedExistingGuideAndTips();

    digitalProgramsHelpMigration()->up();

    $tip = QuickTip::query()->where('header', 'Create a Digital Concert Program')->sole();

    expect($tip->status)->toBe(QuickTipStatus::Draft)
        ->and($tip->sort_order)->toBe(17)
        ->and($tip->tip)->toContain('Create Assistant Login')
        ->and($tip->tip)->toContain('only you can publish, unpublish, or delete');
});

test('running the migration twice adds nothing more', function () {
    seedExistingGuideAndTips();
    $migration = digitalProgramsHelpMigration();

    $migration->up();
    $migration->up();

    expect(UserGuide::query()->where('slug', 'digital-programs')->count())->toBe(1)
        ->and(QuickTip::query()->where('header', 'Create a Digital Concert Program')->count())->toBe(1)
        ->and(UserGuide::query()->max('sort_order'))->toBe(6);
});

test('migration leaves empty tables for the seeders to fill', function () {
    digitalProgramsHelpMigration()->up();

    expect(UserGuide::query()->count())->toBe(0)
        ->and(QuickTip::query()->count())->toBe(0);
});

test('rolling back removes the section and draft tip and restores the order', function () {
    seedExistingGuideAndTips();
    $migration = digitalProgramsHelpMigration();

    $migration->up();
    $migration->down();

    expect(UserGuide::query()->orderBy('sort_order')->pluck('slug')->all())
        ->toBe(['quick-start', 'programs', 'song-titles', 'feedback', 'page-conventions'])
        ->and(UserGuide::query()->max('sort_order'))->toBe(5)
        ->and(QuickTip::query()->where('header', 'Create a Digital Concert Program')->exists())->toBeFalse();
});

test('rolling back keeps the tip once it has been queued or sent', function () {
    seedExistingGuideAndTips();
    $migration = digitalProgramsHelpMigration();

    $migration->up();
    QuickTip::query()->where('header', 'Create a Digital Concert Program')->update(['status' => QuickTipStatus::Sent->value]);
    $migration->down();

    expect(QuickTip::query()->where('header', 'Create a Digital Concert Program')->exists())->toBeTrue();
});

test('the seeder places digital programs right after your repertoire', function () {
    $this->seed(UserGuideSeeder::class);

    $slugs = UserGuide::query()->orderBy('sort_order')->pluck('slug')->all();

    expect(array_search('digital-programs', $slugs, true))->toBe(array_search('your-repertoire', $slugs, true) + 1);
});

test('the digital programs guide page shows the assistant login instructions', function () {
    $this->seed(UserGuideSeeder::class);

    $this->actingAs(User::factory()->withoutTwoFactor()->create())
        ->get(route('user-guide.index', 'digital-programs'))
        ->assertSuccessful()
        ->assertSee('Digital Concert Programs')
        ->assertSee('Let a Student Help: Assistant Logins')
        ->assertSee('only you can publish, unpublish, or delete a program', false);
});

test('the orientation email lists digital programs between your repertoire and feedback', function () {
    (new OrientationEmail(User::factory()->withoutTwoFactor()->create()))
        ->assertSeeInOrderInHtml(['Your Repertoire</strong>', 'Digital Programs</strong>', 'Turn a concert program into a mobile-friendly page', 'Feedback</strong>']);
});

test('the site guide and orientation email preview list digital programs between your repertoire and feedback', function (string $routeName) {
    $this->actingAs(User::factory()->withoutTwoFactor()->create())
        ->get(route($routeName))
        ->assertSuccessful()
        ->assertSeeInOrder(['See your own programming history', 'Digital Programs', 'Turn a concert program into a mobile-friendly page', 'Hit a bug']);
})->with(['documentation.site-guide', 'documentation.orientation-email']);
