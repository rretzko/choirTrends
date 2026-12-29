<?php

declare(strict_types=1);

use App\Livewire\DigitalPrograms\Configure;
use App\Models\DigitalProgram;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

dataset('rich text fields', [
    'welcome message' => 'welcome_message',
    'acknowledgments' => 'acknowledgments',
    'sponsors' => 'sponsor_text',
]);

dataset('unsafe markup', [
    'script tag' => ['<p>Hello</p><script>alert(document.cookie)</script>', '<script'],
    'event handler' => ['<p>Hi</p><img src=x onerror="alert(1)">', 'onerror'],
    'javascript link' => ['<p><a href="javascript:alert(1)">click</a></p>', 'javascript:'],
    'iframe' => ['<iframe src="https://evil.example"></iframe><p>ok</p>', '<iframe'],
    'style tag' => ['<style>body{display:none}</style><p>ok</p>', '<style'],
]);

test('unsafe markup is removed when a digital program is saved', function (string $field, string $html, string $forbidden) {
    $dp = DigitalProgram::factory()->create([$field => $html]);

    expect((string) $dp->fresh()->{$field})->not->toContain($forbidden);
})->with('rich text fields')->with('unsafe markup');

test('the editor\'s formatting is kept', function (string $field) {
    $html = '<h2>From the Director</h2><p style="text-align: center"><strong>Bold</strong> <em>italic</em> <u>under</u> <s>strike</s></p>'
        .'<ul><li>One</li></ul><ol><li>Two</li></ol><blockquote><p>Quote</p></blockquote><p></p>';

    $dp = DigitalProgram::factory()->create([$field => $html]);

    expect($dp->fresh()->{$field})
        ->toContain('<h2>From the Director</h2>')
        ->toContain('<p style="text-align:center;">')
        ->toContain('<strong>Bold</strong>')
        ->toContain('<em>italic</em>')
        ->toContain('<u>under</u>')
        ->toContain('<s>strike</s>')
        ->toContain('<ul><li>One</li></ul>')
        ->toContain('<ol><li>Two</li></ol>')
        ->toContain('<blockquote><p>Quote</p></blockquote>');
})->with('rich text fields');

test('links are kept and open safely in a new tab', function () {
    $dp = DigitalProgram::factory()->create(['sponsor_text' => '<p><a href="https://florist.example">Hometown Florists</a></p>']);

    expect($dp->fresh()->sponsor_text)
        ->toContain('href="https://florist.example"')
        ->toContain('target="_blank"')
        ->toContain('nofollow')
        ->toContain('Hometown Florists');
});

test('plain text without markup is kept as written', function () {
    $dp = DigitalProgram::factory()->create(['acknowledgments' => "Thank you:\n- Mr. Callanan, Principal"]);

    expect($dp->fresh()->acknowledgments)->toBe("Thank you:\n- Mr. Callanan, Principal");
});

test('empty and blank values are stored as null', function (?string $value) {
    $dp = DigitalProgram::factory()->create(['welcome_message' => $value]);

    expect($dp->fresh()->welcome_message)->toBeNull();
})->with([null, '', '   ', '<script>alert(1)</script>']);

test('a script sent straight to the configure page never reaches the public program page', function () {
    $user = User::factory()->create();
    $dp = DigitalProgram::factory()->for($user)->create();

    $this->actingAs($user);

    Livewire::test(Configure::class, ['digitalProgram' => $dp])
        ->set('welcomeMessage', '<p>Welcome!</p><script>fetch("/founder/impersonate")</script>')
        ->set('acknowledgments', '<p onmouseover="alert(1)">Thanks</p>')
        ->set('sponsorText', '<a href="javascript:alert(1)">Sponsor</a>')
        ->call('save', true)
        ->assertHasNoErrors();

    auth()->logout();

    $this->get(route('program.public', $dp->slug))
        ->assertOk()
        ->assertSee('Welcome!')
        ->assertDontSee('fetch("/founder/impersonate")', false)
        ->assertDontSee('onmouseover', false)
        ->assertDontSee('javascript:alert', false);

    $this->get(route('program.booklet', $dp->slug))
        ->assertOk()
        ->assertDontSee('fetch("/founder/impersonate")', false);
});

test('the data migration cleans unsafe markup already stored', function () {
    $dp = DigitalProgram::factory()->create();

    DB::table('digital_programs')->where('id', $dp->id)->update([
        'welcome_message' => '<p>Hello</p><script>alert(1)</script>',
        'acknowledgments' => '<p onclick="steal()">Thanks</p>',
        'sponsor_text' => '<p><strong>Sponsors</strong></p>',
    ]);

    $migration = require database_path('migrations/2026_12_29_130355_clean_digital_program_rich_text.php');
    $migration->up();

    $row = DB::table('digital_programs')->where('id', $dp->id)->first();

    expect($row->welcome_message)->toBe('<p>Hello</p>')
        ->and($row->acknowledgments)->toBe('<p>Thanks</p>')
        ->and($row->sponsor_text)->toBe('<p><strong>Sponsors</strong></p>');
});

test('the data migration can run again and on an empty table', function () {
    $migration = require database_path('migrations/2026_12_29_130355_clean_digital_program_rich_text.php');

    $migration->up();

    $dp = DigitalProgram::factory()->create(['welcome_message' => '<p>Clean</p>']);
    $updatedAt = $dp->fresh()->updated_at;

    $migration->up();
    $migration->up();

    expect($dp->fresh()->welcome_message)->toBe('<p>Clean</p>')
        ->and($dp->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
});
