<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\UserGuide;
use Database\Seeders\UserGuideSeeder;
use Illuminate\Database\Migrations\Migration;

function binderViewHelpMigration(): Migration
{
    return require database_path('migrations/2026_12_21_140000_add_binder_view_to_programs_user_guide_section.php');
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
