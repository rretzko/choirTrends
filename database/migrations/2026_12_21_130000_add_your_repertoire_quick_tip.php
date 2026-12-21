<?php

declare(strict_types=1);

use App\Enums\QuickTipStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds a Your Repertoire Quick Tip as a Draft, after the last tip. An empty table is left
 * alone: fresh databases get their tips from the seeder.
 */
return new class extends Migration
{
    private const TIP_HEADER = 'See Your Own Repertoire History';

    public function up(): void
    {
        if (DB::table('quick_tips')->doesntExist() || DB::table('quick_tips')->where('header', self::TIP_HEADER)->exists()) {
            return;
        }

        DB::table('quick_tips')->insert([
            'sort_order' => (int) DB::table('quick_tips')->max('sort_order') + 1,
            'header' => self::TIP_HEADER,
            'introduction' => '<p>Which pieces do you come back to again and again? And which favorites have your current singers never sung?</p>',
            'tip' => '<p>Click <strong>Your Repertoire</strong> in the sidebar to look back at the programs you have added:</p>'
                .'<ul>'
                .'<li><strong>Signature pieces</strong> shows the pieces you program most, and when you last did each one.</li>'
                .'<li><strong>Time to bring it back?</strong> lists pieces that have not been on your programs for at least four years, so they may be new to your current singers.</li>'
                .'<li><strong>New and returning</strong> shows, for each school year, how many pieces were new to your programs and how many you had programmed before.</li>'
                .'</ul>'
                .'<p><strong>Have a folder of old programs?</strong> The further back your programs go, the more this page can show you. Click <strong>Add Program</strong> and start with your oldest concerts.</p>'
                .'<p>Other directors cannot see this page. Full details are in the <strong>User&rsquo;s Guide</strong> under <strong>Your Repertoire</strong>.</p>',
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
