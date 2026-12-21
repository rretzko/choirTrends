<?php

declare(strict_types=1);

use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\Vite;

beforeEach(function () {
    Vite::useHotFile(storage_path('framework/testing/no-vite-dev-server'));
});

it('pages through the binder with buttons, arrow keys and school-year tabs', function () {
    $director = User::factory()->withoutTwoFactor()->create();
    foreach (['Winter Concert' => '2025-12-10', 'Fall Concert' => '2025-10-10', 'Spring Concert' => '2025-05-10'] as $name => $date) {
        Program::factory()->for($director)->create(['event_name' => $name, 'event_date' => $date]);
    }
    $this->actingAs($director);

    visit(route('programs.binder'))
        ->assertSee('Open binder')
        ->assertDontSee('Winter Concert')
        ->click('Open binder')
        ->assertSee('Winter Concert')
        ->assertSee('Page 1 of 3')
        ->click('Next')
        ->assertSee('Fall Concert')
        ->assertDontSee('Winter Concert')
        ->keys('nav[aria-label="School years"]', 'ArrowLeft')
        ->assertSee('Winter Concert')
        ->click('2024–25')
        ->assertSee('Spring Concert')
        ->assertSee('Page 3 of 3')
        ->keys('nav[aria-label="School years"]', 'ArrowRight')
        ->assertSee('Page 3 of 3')
        ->assertNoJavascriptErrors();

    visit(route('programs.binder').'#page-2')
        ->assertSee('Fall Concert')
        ->assertSee('Page 2 of 3');
});
