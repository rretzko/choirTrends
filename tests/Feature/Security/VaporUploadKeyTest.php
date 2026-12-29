<?php

declare(strict_types=1);

use App\Jobs\ProcessProgram;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake();
    Queue::fake();
    config(['app.founder' => 'founder@example.com']);
});

test('only a temporary upload can be submitted as the program file', function (string $key) {
    Storage::put($key, 'someone else\'s file');

    $this->actingAs(User::factory()->create())
        ->post(route('addProgram.store'), [
            'vapor_file_key' => $key,
            'vapor_file_name' => 'program.pdf',
        ])
        ->assertSessionHasErrors('vapor_file_key');

    Storage::assertExists($key);
    Queue::assertNothingPushed();
})->with([
    'another program' => 'concert-programs/0b1e7c9e-2f61-4f8e-9a4b-1c2d3e4f5a6b.pdf',
    'sheet music' => 'user-song-files/42/score.pdf',
    'a private video' => 'mp4s/songs/abcdef.mp4',
    'feedback attachment' => 'feedback-files/screenshot.png',
    'tmp with traversal' => 'tmp/../concert-programs/program.pdf',
    'tmp with extra path' => 'tmp/0b1e7c9e-2f61-4f8e-9a4b-1c2d3e4f5a6b/../../x',
    'tmp but not a uuid' => 'tmp/program.pdf',
]);

test('the founder\'s add program form has the same limit', function () {
    $founder = User::factory()->withoutTwoFactor()->founder()->create();
    $target = User::factory()->create();
    Storage::put('concert-programs/other.pdf', 'file');

    $this->actingAs($founder)
        ->post(route('founder.addProgram.store'), [
            'target_user_id' => $target->id,
            'vapor_file_key' => 'concert-programs/other.pdf',
            'vapor_file_name' => 'program.pdf',
        ])
        ->assertSessionHasErrors('vapor_file_key');

    Storage::assertExists('concert-programs/other.pdf');
});

test('the uploaded file must have an allowed extension', function (?string $name) {
    $key = 'tmp/'.fake()->uuid();
    Storage::put($key, 'content');

    $this->actingAs(User::factory()->create())
        ->post(route('addProgram.store'), array_filter([
            'vapor_file_key' => $key,
            'vapor_file_name' => $name,
        ]))
        ->assertSessionHasErrors('vapor_file_name');

    Storage::assertExists($key);
    Queue::assertNothingPushed();
})->with([
    'html' => 'program.html',
    'svg' => 'program.svg',
    'php' => 'program.php',
    'no extension' => 'program',
    'missing name' => null,
]);

test('a temporary upload is moved into place and processed', function (string $name) {
    $key = 'tmp/'.strtoupper(fake()->uuid());
    Storage::put($key, 'content');

    $this->actingAs(User::factory()->create())
        ->post(route('addProgram.store'), [
            'vapor_file_key' => $key,
            'vapor_file_name' => $name,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('addProgram'));

    Storage::assertMissing($key);
    Queue::assertPushed(ProcessProgram::class, fn (ProcessProgram $job): bool => str_starts_with($job->filePath, 'concert-programs/'));
})->with(['program.pdf', 'Program.JPEG', 'scan.webp', 'notes.txt']);
