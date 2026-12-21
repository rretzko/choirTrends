<?php

declare(strict_types=1);

use App\Enums\QuickTipStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds a Binder View Quick Tip as a Draft, after the last tip. An empty table is left alone:
 * fresh databases get their tips from the seeder.
 */
return new class extends Migration
{
    private const TIP_HEADER = 'Page Through Your Concerts Like a Binder';

    public function up(): void
    {
        if (DB::table('quick_tips')->doesntExist() || DB::table('quick_tips')->where('header', self::TIP_HEADER)->exists()) {
            return;
        }

        DB::table('quick_tips')->insert([
            'sort_order' => (int) DB::table('quick_tips')->max('sort_order') + 1,
            'header' => self::TIP_HEADER,
            'introduction' => '<p>Remember the binder of old concert programs on your office shelf? Now you have one in ChoirTrends.</p>',
            'tip' => '<p>Click <strong>Programs</strong> in the sidebar, then <strong>Binder View</strong> at the top of the page. Your concerts open like a binder, most recent first, with each one starting on its own page.</p>'
                .'<ul>'
                .'<li><strong>Turn the pages</strong> with the Previous and Next buttons, the arrow keys on your keyboard, or a swipe on your phone.</li>'
                .'<li><strong>Jump to a school year</strong> by clicking its tab.</li>'
                .'<li><strong>Fix a detail</strong> by clicking the pencil icon on the page.</li>'
                .'</ul>'
                .'<p><strong>Fill your binder.</strong> Every program you add becomes a new page. Click <strong>Add Program</strong> to add concerts from past years.</p>'
                .'<p>Other directors cannot see your binder. Full details are in the <strong>User&rsquo;s Guide</strong> under <strong>Programs</strong>.</p>',
            'footer' => null,
            'call_to_action' => null,
            'status' => QuickTipStatus::Draft->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('quick_tips')
            ->where('header', self::TIP_HEADER)
            ->where('status', QuickTipStatus::Draft->value)
            ->delete();
    }
};
