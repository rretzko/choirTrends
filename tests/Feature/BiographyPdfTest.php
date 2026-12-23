<?php

declare(strict_types=1);

use App\Livewire\Founder\UserBiography as FounderUserBiography;
use App\Livewire\Settings\Biography;
use App\Models\User;
use App\Models\UserBiography;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    Queue::fake();
    config(['app.founder' => 'founder@example.com']);
});

test('a director downloads their own biography as a PDF', function () {
    $user = User::factory()->withoutTwoFactor()->create(['name' => 'Harriet Bellweather']);
    UserBiography::factory()->for($user)->create();

    $response = $this->actingAs($user)->get(route('biography.pdf'));

    $response->assertOk()->assertDownload('harriet-bellweather-biography.pdf');
    expect($response->headers->get('content-type'))->toBe('application/pdf')
        ->and($response->getContent())->toStartWith('%PDF');
});

test('the PDF keeps the rich text formatting', function () {
    $user = User::factory()->withoutTwoFactor()->create(['name' => 'Harriet Bellweather']);
    $biography = UserBiography::factory()->for($user)->userEdited()->create([
        'content' => '<p><strong>Bold</strong> and <em>italic</em> and <u>underlined</u></p><ul><li>First award</li></ul><ol><li>Step</li></ol><p><a href="https://example.com">Site</a></p>',
    ]);

    $html = view('pdf.biography', ['user' => $user, 'biography' => $biography])->render();

    expect($html)->toContain('<strong>Bold</strong>')
        ->toContain('<em>italic</em>')
        ->toContain('<u>underlined</u>')
        ->toContain('<ul><li>First award</li></ul>')
        ->toContain('<ol><li>Step</li></ol>')
        ->toContain('<a href="https://example.com">Site</a>')
        ->toContain('Harriet Bellweather')
        ->toContain('Edited by Harriet Bellweather')
        ->toContain('Last Edited');
});

test('an AI biography PDF says it was written with AI', function () {
    $biography = UserBiography::factory()->create();

    $html = view('pdf.biography', ['user' => $biography->user, 'biography' => $biography])->render();

    expect($html)->toContain('Written with AI')->toContain('Last Updated');
});

test('downloading without a biography is not found and writes none', function () {
    $user = User::factory()->withoutTwoFactor()->create();

    $this->actingAs($user)->get(route('biography.pdf'))->assertNotFound();

    Queue::assertNothingPushed();
    expect(UserBiography::count())->toBe(0);
});

test('a director never downloads someone else\'s biography', function () {
    UserBiography::factory()->create();
    $user = User::factory()->withoutTwoFactor()->create();

    $this->actingAs($user)->get(route('biography.pdf'))->assertNotFound();
});

test('the download also works while impersonating', function () {
    $biography = UserBiography::factory()->create();

    $this->actingAs($biography->user)
        ->withSession(['impersonating_from' => 999])
        ->get(route('biography.pdf'))
        ->assertOk();
});

test('guests and assistants cannot download', function () {
    $this->get(route('biography.pdf'))->assertRedirect(route('login'));

    $director = User::factory()->withoutTwoFactor()->create();
    UserBiography::factory()->for($director)->create();
    $assistant = User::factory()->withoutTwoFactor()->assistant($director)->create();

    $this->actingAs($assistant)->get(route('biography.pdf'))->assertRedirect(route('digital-programs.index'));
});

test('the founder downloads any saved biography, private included', function () {
    $founder = User::factory()->withoutTwoFactor()->founder()->create();
    $biography = UserBiography::factory()->create();

    $this->actingAs($founder)
        ->get(route('founder.userBiography.pdf', $biography->user))
        ->assertOk()
        ->assertDownload();
});

test('the founder cannot download a director who has no saved biography', function () {
    $founder = User::factory()->withoutTwoFactor()->founder()->create();
    $user = User::factory()->withoutTwoFactor()->create();

    $this->actingAs($founder)->get(route('founder.userBiography.pdf', $user))->assertNotFound();
});

test('other users cannot use the founder download', function () {
    $biography = UserBiography::factory()->create();
    $user = User::factory()->withoutTwoFactor()->create();

    $this->actingAs($user)->get(route('founder.userBiography.pdf', $biography->user))->assertForbidden();
});

test('both pages show a Download PDF button for a saved biography', function () {
    $founder = User::factory()->withoutTwoFactor()->founder()->create();
    $biography = UserBiography::factory()->create();

    Livewire::actingAs($biography->user)->test(Biography::class)
        ->assertSee('Download PDF')
        ->assertSeeHtml(route('biography.pdf'));

    Livewire::actingAs($founder)->test(FounderUserBiography::class)
        ->call('selectUser', $biography->user_id)
        ->assertSeeHtml(route('founder.userBiography.pdf', $biography->user));
});

test('the founder preview has no Download PDF button', function () {
    $founder = User::factory()->withoutTwoFactor()->founder()->create();
    $user = User::factory()->withoutTwoFactor()->create();

    Livewire::actingAs($founder)->test(FounderUserBiography::class)
        ->call('selectUser', $user->id)
        ->assertDontSee('Download PDF');
});
