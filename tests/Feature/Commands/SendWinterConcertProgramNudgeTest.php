<?php

declare(strict_types=1);

use App\Mail\WinterConcertProgramNudge;
use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
    config(['app.founder' => 'founder@example.com']);
    $this->travelTo(Carbon::create(2026, 12, 8, 9));
});

test('queues nudge to verified director with no winter program', function () {
    $user = User::factory()->withoutTwoFactor()->create();

    $this->artisan('programs:nudge-winter')->assertSuccessful();

    Mail::assertQueued(WinterConcertProgramNudge::class, fn (WinterConcertProgramNudge $mail) => $mail->hasTo($user->email));
});

test('does not queue nudge to unverified user', function () {
    User::factory()->withoutTwoFactor()->unverified()->create();

    $this->artisan('programs:nudge-winter')->assertSuccessful();

    Mail::assertNothingQueued();
});

test('does not queue nudge to assistant accounts', function () {
    $director = User::factory()->withoutTwoFactor()->create();
    Program::factory()->create(['user_id' => $director->id, 'event_date' => '2026-12-05']);
    User::factory()->withoutTwoFactor()->assistant($director)->create();

    $this->artisan('programs:nudge-winter')->assertSuccessful();

    Mail::assertNothingQueued();
});

test('does not queue nudge when director has a winter program', function (string $eventDate) {
    $user = User::factory()->withoutTwoFactor()->create();
    Program::factory()->create(['user_id' => $user->id, 'event_date' => $eventDate]);

    $this->artisan('programs:nudge-winter')->assertSuccessful();

    Mail::assertNothingQueued();
})->with([
    'first day of winter' => '2026-09-01',
    'december concert' => '2026-12-15',
    'last day of winter' => '2027-01-31',
]);

test('queues nudge when director only has programs outside this winter', function (string $eventDate) {
    $user = User::factory()->withoutTwoFactor()->create();
    Program::factory()->create(['user_id' => $user->id, 'event_date' => $eventDate]);

    $this->artisan('programs:nudge-winter')->assertSuccessful();

    Mail::assertQueued(WinterConcertProgramNudge::class, fn (WinterConcertProgramNudge $mail) => $mail->hasTo($user->email));
})->with([
    'last spring' => '2026-05-20',
    'last winter' => '2025-12-12',
    'next spring' => '2027-02-01',
]);

test('uses the current school year when run in January', function () {
    $this->travelTo(Carbon::create(2027, 1, 10, 9));
    $user = User::factory()->withoutTwoFactor()->create();
    Program::factory()->create(['user_id' => $user->id, 'event_date' => '2026-12-15']);

    $this->artisan('programs:nudge-winter')->assertSuccessful();

    Mail::assertNothingQueued();
});

test('dry run reports count without queuing', function () {
    User::factory()->withoutTwoFactor()->count(2)->create();

    $this->artisan('programs:nudge-winter', ['--dry-run' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('2 director(s)');

    Mail::assertNothingQueued();
});

test('does not queue nudge to director who already received it this school year', function () {
    $user = User::factory()->withoutTwoFactor()->create();
    Cache::put("winter_concert_nudge:2026:{$user->id}", true, now()->addYear());

    $this->artisan('programs:nudge-winter')->assertSuccessful();

    Mail::assertNothingQueued();
});

test('preview mode sends only to founder and does not mark them as sent', function () {
    User::factory()->withoutTwoFactor()->count(3)->create();
    $founder = User::factory()->withoutTwoFactor()->create(['email' => 'founder@example.com']);

    $this->artisan('programs:nudge-winter', ['--preview' => true])->assertSuccessful();

    Mail::assertQueued(WinterConcertProgramNudge::class, 1);
    Mail::assertQueued(WinterConcertProgramNudge::class, fn (WinterConcertProgramNudge $mail) => $mail->hasTo($founder->email));
    expect(Cache::has("winter_concert_nudge:2026:{$founder->id}"))->toBeFalse();
});

test('email renders the report, community, and data value messages', function () {
    $user = User::factory()->withoutTwoFactor()->create(['name' => 'Jordan Smith']);

    $mailable = new WinterConcertProgramNudge($user);

    $mailable->assertHasSubject('Your winter concert belongs in January\'s State of Choral Singing report');
    $mailable->assertSeeInHtml('Jordan,');
    $mailable->assertSeeInHtml('State of Choral Singing');
    $mailable->assertSeeInHtml('https://choirtrends.com/reports/2025-26');
    $mailable->assertSeeInHtml('choral community');
    $mailable->assertSeeInHtml('relevant');
    $mailable->assertSeeInHtml('accurate');
    $mailable->assertSeeInHtml('timely');
    $mailable->assertSeeInHtml('Winter Concert Program');
    $mailable->assertSeeInHtml('Your winter program belongs in that picture!');
    $mailable->assertSeeInHtml('uploaded before January 12th');
    $mailable->assertDontSeeInHtml('have it yet');
    $mailable->assertSeeInHtml('upload your program as soon as it');
    $mailable->assertSeeInHtml('edit it afterward');
});

test('preview mode sends to the founder even when the founder has a winter program', function () {
    $founder = User::factory()->withoutTwoFactor()->create(['email' => 'founder@example.com']);
    Program::factory()->create(['user_id' => $founder->id, 'event_date' => '2026-12-06']);

    $this->artisan('programs:nudge-winter', ['--preview' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('queued: 1');

    Mail::assertQueued(WinterConcertProgramNudge::class, fn (WinterConcertProgramNudge $mail) => $mail->hasTo($founder->email));
});
