<?php

declare(strict_types=1);

use Database\Seeders\UserGuideSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds the Binder View help to the end of an existing User's Guide Programs section, keeping
 * whatever is already there. Fresh databases get it from the seeder.
 */
return new class extends Migration
{
    private const GUIDE_SLUG = 'programs';

    public function up(): void
    {
        $body = $this->body();

        if ($body === null || str_contains($body, 'Binder View')) {
            return;
        }

        $this->save($body."\n\n".(new UserGuideSeeder)->binderView());
    }

    public function down(): void
    {
        $body = $this->body();

        if ($body === null) {
            return;
        }

        $this->save(str_replace("\n\n".(new UserGuideSeeder)->binderView(), '', $body));
    }

    private function body(): ?string
    {
        return DB::table('user_guides')->where('slug', self::GUIDE_SLUG)->value('body');
    }

    private function save(string $body): void
    {
        DB::table('user_guides')->where('slug', self::GUIDE_SLUG)->update(['body' => $body, 'updated_at' => now()]);
    }
};
