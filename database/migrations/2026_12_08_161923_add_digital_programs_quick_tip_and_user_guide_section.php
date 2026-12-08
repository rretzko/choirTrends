<?php

declare(strict_types=1);

use App\Enums\QuickTipStatus;
use Database\Seeders\UserGuideSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds the Digital Programs section to an existing User's Guide (after Song Titles) and a
 * Digital Programs Quick Tip (as a Draft, after the last tip). Empty tables are left alone:
 * fresh databases get their guide and tips from the seeders.
 */
return new class extends Migration
{
    private const GUIDE_SLUG = 'digital-programs';

    private const GUIDE_AFTER_SLUG = 'song-titles';

    private const TIP_HEADER = 'Create a Digital Concert Program';

    public function up(): void
    {
        $this->addGuideSection();
        $this->addQuickTip();
    }

    public function down(): void
    {
        $section = DB::table('user_guides')->where('slug', self::GUIDE_SLUG)->first();

        if ($section !== null) {
            DB::table('user_guides')->where('id', $section->id)->delete();
            DB::table('user_guides')->where('sort_order', '>', $section->sort_order)->decrement('sort_order');
        }

        DB::table('quick_tips')
            ->where('header', self::TIP_HEADER)
            ->where('status', QuickTipStatus::Draft->value)
            ->delete();
    }

    private function addGuideSection(): void
    {
        if (DB::table('user_guides')->doesntExist() || DB::table('user_guides')->where('slug', self::GUIDE_SLUG)->exists()) {
            return;
        }

        $after = DB::table('user_guides')->where('slug', self::GUIDE_AFTER_SLUG)->value('sort_order')
            ?? DB::table('user_guides')->max('sort_order');
        $sortOrder = (int) $after + 1;

        DB::table('user_guides')->where('sort_order', '>=', $sortOrder)->increment('sort_order');

        DB::table('user_guides')->insert([
            'title' => 'Digital Programs',
            'slug' => self::GUIDE_SLUG,
            'body' => (new UserGuideSeeder)->bodyFor(self::GUIDE_SLUG),
            'sort_order' => $sortOrder,
            'is_published' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function addQuickTip(): void
    {
        if (DB::table('quick_tips')->doesntExist() || DB::table('quick_tips')->where('header', self::TIP_HEADER)->exists()) {
            return;
        }

        DB::table('quick_tips')->insert([
            'sort_order' => (int) DB::table('quick_tips')->max('sort_order') + 1,
            'header' => self::TIP_HEADER,
            'introduction' => '<p>Your audience is already holding their phones. Give them a program worth reading, and let a student do the typing.</p>',
            'tip' => '<p>Click <strong>Create Digital Program</strong> in the sidebar. The Guided Wizard walks you through it one step at a time: start from a program you have already uploaded to ChoirTrends or enter a new one, then add ensembles and songs, a director&rsquo;s note, program notes, acknowledgments, and optional student rosters with honor designations like Section Leader or All-State.</p>'
                .'<p>When you publish, your program gets its own web address and QR code for lobby signs, slides, or a printed insert. Your audience gets a mobile-friendly program, with the lyrics and YouTube links you choose to share, and you can print a booklet version from the same content.</p>'
                .'<p><strong>Let a student help.</strong> On the <strong>Digital Programs</strong> page, click <strong>Create Assistant Login</strong> to give a student, parent volunteer, or colleague their own login. Assistants can enter rosters, songs, and notes and save drafts, but only you can publish, unpublish, or delete a program. They never see the rest of your ChoirTrends account.</p>'
                .'<p>Full details are in the <strong>User&rsquo;s Guide</strong> under <strong>Digital Programs</strong>.</p>',
            'footer' => null,
            'call_to_action' => null,
            'status' => QuickTipStatus::Draft->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
