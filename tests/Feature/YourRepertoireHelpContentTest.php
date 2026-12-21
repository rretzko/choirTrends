<?php

declare(strict_types=1);

use App\Mail\OrientationEmail;
use App\Models\User;
use App\Models\UserGuide;
use Database\Seeders\UserGuideSeeder;
use Illuminate\Database\Migrations\Migration;

function yourRepertoireHelpMigration(): Migration
{
    return require database_path('migrations/2026_12_21_120000_add_your_repertoire_user_guide_section.php');
}

function seedGuideWithoutYourRepertoire(): void
{
    foreach (['quick-start', 'song-titles', 'digital-programs', 'feedback'] as $index => $slug) {
        UserGuide::factory()->create(['slug' => $slug, 'title' => $slug, 'sort_order' => $index + 1]);
    }
}

test('migration adds the section after song titles and shifts later sections', function () {
    seedGuideWithoutYourRepertoire();

    yourRepertoireHelpMigration()->up();

    expect(UserGuide::query()->orderBy('sort_order')->pluck('sort_order', 'slug')->all())
        ->toBe(['quick-start' => 1, 'song-titles' => 2, 'your-repertoire' => 3, 'digital-programs' => 4, 'feedback' => 5]);

    $section = UserGuide::query()->where('slug', 'your-repertoire')->sole();

    expect($section->title)->toBe('Your Repertoire')
        ->and($section->is_published)->toBeTrue()
        ->and($section->body)->toBe((new UserGuideSeeder)->bodyFor('your-repertoire'));
});

test('running the migration twice adds nothing more', function () {
    seedGuideWithoutYourRepertoire();
    $migration = yourRepertoireHelpMigration();

    $migration->up();
    $migration->up();

    expect(UserGuide::query()->where('slug', 'your-repertoire')->count())->toBe(1)
        ->and(UserGuide::query()->max('sort_order'))->toBe(5);
});

test('migration leaves an empty guide for the seeder to fill', function () {
    yourRepertoireHelpMigration()->up();

    expect(UserGuide::query()->count())->toBe(0);
});

test('rolling back removes the section and restores the order', function () {
    seedGuideWithoutYourRepertoire();
    $migration = yourRepertoireHelpMigration();

    $migration->up();
    $migration->down();

    expect(UserGuide::query()->orderBy('sort_order')->pluck('sort_order', 'slug')->all())
        ->toBe(['quick-start' => 1, 'song-titles' => 2, 'digital-programs' => 3, 'feedback' => 4]);
});

test('the seeder follows the sidebar order', function () {
    $this->seed(UserGuideSeeder::class);

    $slugs = UserGuide::query()->orderBy('sort_order')->pluck('slug')->all();
    $songTitles = array_search('song-titles', $slugs, true);

    expect(array_slice($slugs, $songTitles, 3))->toBe(['song-titles', 'your-repertoire', 'digital-programs']);
});

test('the your repertoire guide page explains each part of the page', function () {
    $this->seed(UserGuideSeeder::class);

    $this->actingAs(User::factory()->withoutTwoFactor()->create())
        ->get(route('user-guide.index', 'your-repertoire'))
        ->assertSuccessful()
        ->assertSee('Your Programming History')
        ->assertSee('Signature pieces')
        ->assertSee('Time to bring it back?')
        ->assertSee('New and returning');
});

test('the site guide lists your repertoire after song titles', function () {
    $this->actingAs(User::factory()->withoutTwoFactor()->create())
        ->get(route('documentation.site-guide'))
        ->assertSuccessful()
        ->assertSeeInOrder([
            'Discover the most popular repertoire across all programs.',
            'See your own programming history',
        ]);
});

test('the orientation email lists your repertoire between song titles and feedback', function () {
    (new OrientationEmail(User::factory()->withoutTwoFactor()->create()))
        ->assertSeeInOrderInHtml(['Song Titles</strong>', 'Your Repertoire</strong>', 'See your own programming history', 'Feedback</strong>']);
});

test('the orientation email preview page lists your repertoire between song titles and feedback', function () {
    $this->actingAs(User::factory()->withoutTwoFactor()->create())
        ->get(route('documentation.orientation-email'))
        ->assertSuccessful()
        ->assertSeeInOrder(['Song Titles</strong>', 'Your Repertoire</strong>', 'See your own programming history', 'Feedback</strong>'], false);
});
