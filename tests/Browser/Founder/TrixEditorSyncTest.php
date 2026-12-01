<?php

declare(strict_types=1);

use App\Models\QuickTip;
use App\Models\User;
use App\Models\UserGuide;

beforeEach(function () {
    config(['app.founder' => 'founder@example.com']);

    $this->actingAs(User::factory()->withoutTwoFactor()->create(['email' => 'founder@example.com']));
});

it('saves the tip typed into the trix editor when creating a quick tip', function () {
    $page = visit(route('founder.quickTips.create'));

    $page->assertNoJavascriptErrors()
        ->fill('header', 'Wide search')
        ->type('trix-editor[input=introduction-input]', 'Quick intro')
        ->type('trix-editor[input=tip-input]', 'Search in plain language')
        ->click('Create')
        ->assertSee('Quick tip created successfully!')
        ->assertNoJavascriptErrors();

    $tip = QuickTip::query()->sole();

    expect($tip->header)->toBe('Wide search')
        ->and($tip->introduction)->toContain('Quick intro')
        ->and($tip->tip)->toContain('Search in plain language');
});

it('loads existing tip content into the trix editor and saves edits', function () {
    $quickTip = QuickTip::factory()->create(['tip' => '<div>Original tip text</div>']);

    $page = visit(route('founder.quickTips.edit', $quickTip));

    $page->assertNoJavascriptErrors()
        ->assertSee('Original tip text')
        ->type('trix-editor[input=tip-input]', 'Rewritten tip text')
        ->click('Save Changes')
        ->assertSee('Quick tip updated successfully!')
        ->assertNoJavascriptErrors();

    expect($quickTip->fresh()->tip)->toContain('Rewritten tip text');
});

it('loads and saves the user guide body through the trix editor', function () {
    $section = UserGuide::factory()->create(['body' => '<div>Original guide body</div>']);

    $page = visit(route('founder.userGuide'));

    $page->script("() => document.querySelector('[wire\\\\:click=\"editSection({$section->id})\"]').click()");

    $page->assertSee('Original guide body')
        ->type('trix-editor[input=body-input]', 'Updated guide body')
        ->click('Save Changes')
        ->assertSee('Guide section updated successfully!')
        ->assertNoJavascriptErrors();

    expect($section->fresh()->body)->toContain('Updated guide body');
});
