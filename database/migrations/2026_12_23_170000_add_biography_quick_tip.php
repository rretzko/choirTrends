<?php

declare(strict_types=1);

use App\Enums\QuickTipStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds a Biography Quick Tip as a Draft, after the last tip. An empty table is left alone:
 * fresh databases get their tips from the seeder.
 */
return new class extends Migration
{
    private const TIP_HEADER = 'Skip the Blank Page: Let AI Draft Your Bio';

    public function up(): void
    {
        if (DB::table('quick_tips')->doesntExist() || DB::table('quick_tips')->where('header', self::TIP_HEADER)->exists()) {
            return;
        }

        DB::table('quick_tips')->insert([
            'sort_order' => (int) DB::table('quick_tips')->max('sort_order') + 1,
            'header' => self::TIP_HEADER,
            'introduction' => '<p>A concert program, a conference session, an honor choir or a grant application needs a short bio, usually by Friday. Starting from a blank page is hard, and so is updating a resume from years ago.</p>',
            'tip' => '<p>Click your name at the bottom of the sidebar, choose <strong>Profile</strong>, then click <strong>Biography</strong>. The first time you open it, ChoirTrends writes a draft for you in about a minute. It uses your schools, ensembles, concert programs and the pieces you program most, plus public information about your work.</p>'
                .'<ul>'
                .'<li><strong>Make it yours</strong> with <strong>Edit</strong>: add degrees, awards or anything the draft missed, with bold, italics, lists and links.</li>'
                .'<li><strong>Refresh it</strong> after a new school year with <strong>Update with AI</strong>. Your current version is kept, so <strong>Restore previous version</strong> brings it back.</li>'
                .'<li><strong>Take it with you</strong> with <strong>Download PDF</strong>. Your formatting comes along.</li>'
                .'</ul>'
                .'<p><strong>Read it before you send it.</strong> The draft only says what it can find, so check the facts and add what only you know.</p>'
                .'<p>Your biography is private unless you choose to share it with other ChoirTrends members.</p>',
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
