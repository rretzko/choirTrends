<?php

declare(strict_types=1);

use App\Models\User;

beforeEach(function () {
    config(['app.founder' => 'founder@example.com']);
});

test('every director sees the digital programs links in the sidebar', function () {
    $director = User::factory()->withoutTwoFactor()->create();

    $this->actingAs($director)
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSee(route('digital-programs.create.guided'))
        ->assertSee(route('digital-programs.index'))
        ->assertDontSee(route('founder.createProgram'));
});

test('founder sees the founder create program link in the sidebar', function () {
    $founder = User::factory()->withoutTwoFactor()->create(['email' => 'founder@example.com']);

    $this->actingAs($founder)
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSee(route('founder.createProgram'))
        ->assertSee(route('digital-programs.index'));
});

test('assistant of any director sees the digital programs links', function () {
    $director = User::factory()->withoutTwoFactor()->create();
    $assistant = User::factory()->withoutTwoFactor()->assistant($director)->create();

    $this->actingAs($assistant)
        ->get(route('digital-programs.index'))
        ->assertSuccessful()
        ->assertSee(route('digital-programs.create.guided'))
        ->assertDontSee(route('programs.index'));
});

test('any director can open the digital programs pages', function () {
    $director = User::factory()->withoutTwoFactor()->create();

    $this->actingAs($director)->get(route('digital-programs.index'))->assertSuccessful();
    $this->actingAs($director)->get(route('digital-programs.create.guided'))->assertSuccessful();
});
