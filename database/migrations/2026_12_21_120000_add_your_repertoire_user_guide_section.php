<?php

declare(strict_types=1);

use Database\Seeders\UserGuideSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds the Your Repertoire section to an existing User's Guide (after Song Titles). An empty
 * table is left alone: fresh databases get their guide from the seeder.
 */
return new class extends Migration
{
    private const GUIDE_SLUG = 'your-repertoire';

    private const GUIDE_AFTER_SLUG = 'song-titles';

    public function up(): void
    {
        if (DB::table('user_guides')->doesntExist() || DB::table('user_guides')->where('slug', self::GUIDE_SLUG)->exists()) {
            return;
        }

        $after = DB::table('user_guides')->where('slug', self::GUIDE_AFTER_SLUG)->value('sort_order')
            ?? DB::table('user_guides')->max('sort_order');
        $sortOrder = (int) $after + 1;

        DB::table('user_guides')->where('sort_order', '>=', $sortOrder)->increment('sort_order');

        DB::table('user_guides')->insert([
            'title' => 'Your Repertoire',
            'slug' => self::GUIDE_SLUG,
            'body' => (new UserGuideSeeder)->bodyFor(self::GUIDE_SLUG),
            'sort_order' => $sortOrder,
            'is_published' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $section = DB::table('user_guides')->where('slug', self::GUIDE_SLUG)->first();

        if ($section === null) {
            return;
        }

        DB::table('user_guides')->where('id', $section->id)->delete();
        DB::table('user_guides')->where('sort_order', '>', $section->sort_order)->decrement('sort_order');
    }
};
