<?php

declare(strict_types=1);

use App\Mail\OrientationEmail;
use App\Models\User;

test('email subject is correct', function () {
    $user = User::factory()->withoutTwoFactor()->make(['name' => 'Jane Doe']);

    $mailable = new OrientationEmail($user);

    $mailable->assertHasSubject('Welcome to ChoirTrends - Your Orientation Guide');
});

test('email contains user name', function () {
    $user = User::factory()->withoutTwoFactor()->make(['name' => 'Jane Doe']);

    $mailable = new OrientationEmail($user);

    $mailable->assertSeeInHtml('Jane Doe');
});

test('email contains all sidebar feature names', function () {
    $user = User::factory()->withoutTwoFactor()->make(['name' => 'Jane Doe']);

    $mailable = new OrientationEmail($user);

    $mailable->assertSeeInHtml('Dashboard');
    $mailable->assertSeeInHtml('Programs');
    $mailable->assertSeeInHtml('Add Program');
    $mailable->assertSeeInHtml('Composers/Arrangers');
    $mailable->assertSeeInHtml('Ensembles');
    $mailable->assertSeeInHtml('Schools');
    $mailable->assertSeeInHtml('Song Titles');
    $mailable->assertSeeInHtml('Feedback');
    $mailable->assertSeeInHtml('Dark Mode');
});

test('email lists the users guide and quick tips in sidebar order', function () {
    (new OrientationEmail(User::factory()->withoutTwoFactor()->make()))
        ->assertSeeInOrderInHtml([
            'Digital Programs</strong>',
            "User's Guide</strong>",
            'Step-by-step help for each part of ChoirTrends.',
            'Feedback</strong>',
            'Quick Tips</strong>',
            'Short tips to help you get the most out of ChoirTrends.',
            'Dark Mode</strong>',
        ]);
});
