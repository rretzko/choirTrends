<?php

declare(strict_types=1);

use App\Models\User;

test('welcome page displays footer with all sections', function () {
    $response = $this->get('/');

    $response->assertSuccessful();
    $response->assertSee('All rights reserved.');
    $response->assertSee('About');
    $response->assertSee('Powered by MFR Holdings, LLC');
    $response->assertSee('https://mfrholdings.com');
});

test('login page displays footer with all sections', function () {
    $response = $this->get('/login');

    $response->assertSuccessful();
    $response->assertSee('All rights reserved.');
    $response->assertSee('About');
    $response->assertSee('Powered by MFR Holdings, LLC');
});

test('dashboard page displays footer with all sections', function () {
    $user = User::factory()->withoutTwoFactor()->create();

    $response = $this->actingAs($user)->get('/dashboard');

    $response->assertSuccessful();
    $response->assertSee('All rights reserved.');
    $response->assertSee('About');
    $response->assertSee('Powered by MFR Holdings, LLC');
});

test('footer displays current year in copyright', function () {
    $response = $this->get('/');

    $response->assertSuccessful();
    $response->assertSee('&copy; '.date('Y').' '.config('app.name'), false);
});

test('footer displays the last update time in Eastern time with the short git id', function (string $deployedAt, string $expected) {
    config([
        'deployment.commit' => 'baec9beb1ef5ba1a89db47d75813a7492460c2f7',
        'deployment.deployed_at' => $deployedAt,
    ]);

    $this->get(route('home'))
        ->assertSuccessful()
        ->assertSee($expected);
})->with([
    'winter' => ['2026-12-21T20:45:00Z', 'Last Update: Dec 21, 2026 3:45 PM EST (baec9be)'],
    'summer, across midnight' => ['2026-07-02T03:05:00Z', 'Last Update: Jul 1, 2026 11:05 PM EDT (baec9be)'],
]);

test('footer leaves out the last update when there is no deployment record', function () {
    config(['deployment.commit' => null, 'deployment.deployed_at' => null]);

    $this->get(route('home'))
        ->assertSuccessful()
        ->assertSee('Powered by MFR Holdings, LLC')
        ->assertDontSee('Last Update');
});
