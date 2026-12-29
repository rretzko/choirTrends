<?php

declare(strict_types=1);

use App\Enums\SongTitleOrigin;
use App\Enums\SurveyReason;
use App\Jobs\ProcessProgram;
use App\Livewire\DigitalPrograms\Configure;
use App\Livewire\Feedback\Index as FeedbackIndex;
use App\Livewire\Founder\Issues;
use App\Livewire\Programs\Edit;
use App\Livewire\Survey\Show;
use App\Mail\SurveyResponseReceived;
use App\Models\Artist;
use App\Models\DigitalProgram;
use App\Models\Ensemble;
use App\Models\Feedback;
use App\Models\Program;
use App\Models\School;
use App\Models\SongTitle;
use App\Models\SurveyResponse;
use App\Models\User;
use App\Services\TurnstileVerificationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.founder' => 'founder@example.com']);
});

// ── Feedback attachments ─────────────────────────────────────────────────────

test('feedback attachments that could run in a browser are refused', function (string $name) {
    Storage::fake('s3');
    $this->actingAs(User::factory()->create());

    Livewire::test(FeedbackIndex::class)
        ->set('type', 'Bug')
        ->set('body', 'Something is broken here')
        ->set('file', UploadedFile::fake()->create($name, 10))
        ->call('submit')
        ->assertHasErrors('file');

    expect(Feedback::count())->toBe(0);
})->with(['page.html', 'drawing.svg', 'script.js', 'tool.php', 'archive.zip']);

test('screenshots and documents can still be attached to feedback', function (string $name) {
    Storage::fake('s3');
    $this->actingAs(User::factory()->create());

    Livewire::test(FeedbackIndex::class)
        ->set('type', 'Bug')
        ->set('body', 'Something is broken here')
        ->set('file', UploadedFile::fake()->create($name, 10))
        ->call('submit')
        ->assertHasNoErrors();

    Storage::disk('s3')->assertExists(Feedback::first()->file_path);
})->with(['screenshot.png', 'photo.JPG', 'program.pdf', 'notes.docx', 'list.xlsx', 'log.txt']);

test('the founder opens an image attachment in the page and downloads anything else', function (string $path, string $disposition) {
    Storage::fake('s3');
    Storage::disk('s3')->put($path, 'file contents');
    $requestedOptions = [];
    Storage::disk('s3')->buildTemporaryUrlsUsing(function (string $file, $expiration, array $options) use (&$requestedOptions) {
        $requestedOptions = $options;

        return 'https://files.example/'.$file.'?signed=1';
    });
    $feedback = Feedback::factory()->create(['file_path' => $path]);

    $this->actingAs(User::factory()->withoutTwoFactor()->founder()->create())
        ->get(route('founder.feedback.attachment', $feedback))
        ->assertRedirect('https://files.example/'.$path.'?signed=1');

    expect($requestedOptions['ResponseContentDisposition'] ?? '')->toStartWith($disposition);
})->with([
    'image' => ['feedback-files/shot.png', 'inline'],
    'pdf' => ['feedback-files/report.pdf', 'attachment'],
    'old html upload' => ['feedback-files/page.html', 'attachment'],
]);

test('without temporary links the attachment is streamed with the same disposition', function () {
    Storage::fake('s3');
    Storage::disk('s3')->put('feedback-files/page.html', '<script>alert(1)</script>');
    Storage::disk('s3')->buildTemporaryUrlsUsing(fn () => throw new RuntimeException('Not supported'));
    $feedback = Feedback::factory()->create(['file_path' => 'feedback-files/page.html']);

    $response = $this->actingAs(User::factory()->withoutTwoFactor()->founder()->create())
        ->get(route('founder.feedback.attachment', $feedback))
        ->assertOk();

    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
});

test('only the founder can open feedback attachments', function () {
    Storage::fake('s3');
    Storage::disk('s3')->put('feedback-files/shot.png', 'image');
    $feedback = Feedback::factory()->create(['file_path' => 'feedback-files/shot.png']);

    $this->actingAs(User::factory()->withoutTwoFactor()->create())
        ->get(route('founder.feedback.attachment', $feedback))
        ->assertForbidden();

    auth()->logout();

    $this->get(route('founder.feedback.attachment', $feedback))->assertRedirect(route('login'));
});

test('a missing attachment is not found', function (?string $path) {
    Storage::fake('s3');
    $feedback = Feedback::factory()->create(['file_path' => $path]);

    $this->actingAs(User::factory()->withoutTwoFactor()->founder()->create())
        ->get(route('founder.feedback.attachment', $feedback))
        ->assertNotFound();
})->with(['no file' => null, 'deleted file' => 'feedback-files/gone.png']);

test('the issues page links attachments through the founder route', function () {
    Storage::fake('s3');
    $feedback = Feedback::factory()->create(['file_path' => 'feedback-files/report.pdf']);

    Livewire::actingAs(User::factory()->withoutTwoFactor()->founder()->create())
        ->test(Issues::class)
        ->call('selectFeedback', $feedback->id)
        ->assertSeeHtml(route('founder.feedback.attachment', $feedback))
        ->assertDontSeeHtml('amazonaws.com');
});

// ── Turnstile ────────────────────────────────────────────────────────────────

test('turnstile fails closed in production without a real secret', function (?string $secret) {
    Http::fake();
    app()['env'] = 'production';
    config(['services.turnstile.secret_key' => $secret]);

    expect(app(TurnstileVerificationService::class)->verify('token', '1.2.3.4'))->toBeFalse();

    Http::assertNothingSent();
})->with([
    'missing' => null,
    'empty' => '',
    'always-pass test key' => '1x0000000000000000000000000000000AA',
    'always-fail test key' => '2x0000000000000000000000000000000AA',
]);

test('turnstile checks the token with a real secret in production', function () {
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);
    app()['env'] = 'production';
    config(['services.turnstile.secret_key' => '0x4AAAAAAAreal-secret-value']);

    expect(app(TurnstileVerificationService::class)->verify('token', '1.2.3.4'))->toBeTrue();

    Http::assertSentCount(1);
});

test('the test keys still work outside production', function () {
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);
    config(['services.turnstile.secret_key' => '1x0000000000000000000000000000000AA']);

    expect(app(TurnstileVerificationService::class)->verify('token', '1.2.3.4'))->toBeTrue();
});

// ── Error details ────────────────────────────────────────────────────────────

test('a failed upload does not show storage details to the director', function () {
    Storage::fake();
    Queue::fake();
    $key = 'tmp/'.fake()->uuid();

    $this->actingAs(User::factory()->create())
        ->post(route('addProgram.store'), ['vapor_file_key' => $key, 'vapor_file_name' => 'program.pdf'])
        ->assertSessionHasErrors(['error' => 'Your program could not be uploaded. Please try again, or choose the file again.']);

    expect(session('errors')->first('error'))->not->toContain($key);
});

test('a failed save does not show database details to the director', function () {
    Program::creating(fn () => throw new RuntimeException('SQLSTATE[HY000]: secret internals'));

    $this->actingAs(User::factory()->create())
        ->post(route('addProgram.confirm'), [
            'event_name' => 'Spring Concert',
            'event_date' => '2026-05-01',
            'school_name' => 'Lincoln High School',
        ])
        ->assertSessionHasErrors('error');

    expect(session('errors')->first('error'))
        ->not->toContain('SQLSTATE')
        ->toContain('could not be saved');
});

// ── Survey ───────────────────────────────────────────────────────────────────

test('a survey can only be answered once', function () {
    Mail::fake();
    $user = User::factory()->create();

    $page = Livewire::test(Show::class, ['user' => $user]);

    $page->set('selectedReasons', [SurveyReason::NoTime->value])->call('submit')->assertSet('submitted', true);
    $page->set('submitted', false)->call('submit')->assertSet('alreadyResponded', true);

    expect(SurveyResponse::where('user_id', $user->id)->count())->toBe(1);
    Mail::assertQueued(SurveyResponseReceived::class, 1);
});

test('a survey cannot be answered for another user', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    expect(fn () => Livewire::test(Show::class, ['user' => $user])->set('userId', $other->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

// ── Program uploads ──────────────────────────────────────────────────────────

test('the uploaded file is deleted once processing has failed for good', function () {
    Storage::fake();
    Mail::fake();
    Storage::put('concert-programs/upload.pdf', 'pdf');
    $user = User::factory()->create();

    (new ProcessProgram($user->id, 'concert-programs/upload.pdf'))->failed(new RuntimeException('AI unavailable'));

    Storage::assertMissing('concert-programs/upload.pdf');
});

// ── Digital program songs ────────────────────────────────────────────────────

/**
 * @return array{user: User, program: Program, dp: DigitalProgram, ensemble: Ensemble}
 */
function digitalProgramWithEnsemble(): array
{
    $user = User::factory()->create();
    $school = School::factory()->create();
    $program = Program::factory()->for($user)->for($school)->create();
    $ensemble = Ensemble::factory()->create(['school_id' => $school->id]);
    $dp = DigitalProgram::factory()->for($user)->create(['program_id' => $program->id]);

    return compact('user', 'program', 'dp', 'ensemble');
}

test('a song is matched by title and composer, not by title alone', function () {
    $setup = digitalProgramWithEnsemble();
    $schubert = Artist::factory()->create(['artist_name' => 'Franz Schubert']);
    SongTitle::factory()->create(['song_title' => 'Ave Maria', 'composer_id' => $schubert->id]);
    $setup['program']->songTitles()->attach(SongTitle::factory()->create()->id, ['ensemble_id' => $setup['ensemble']->id, 'sort_order' => 1]);

    $this->actingAs($setup['user']);

    Livewire::test(Configure::class, ['digitalProgram' => $setup['dp']])
        ->set('ensembleSongs.0', [[
            'songTitleId' => null,
            'title' => 'Ave Maria',
            'composer' => 'Franz Biebl',
            'arranger' => '',
            'showLyrics' => false,
            'programNotes' => '',
        ]])
        ->call('save')
        ->assertHasNoErrors();

    $attached = $setup['program']->songTitles()->with('composer')->get();

    expect($attached)->toHaveCount(1)
        ->and($attached->first()->song_title)->toBe('Ave Maria')
        ->and($attached->first()->composer->artist_name)->toBe('Franz Biebl');
});

test('an unchanged song keeps its catalog entry and the notes and video on the program', function () {
    $setup = digitalProgramWithEnsemble();
    $song = SongTitle::factory()->create(['song_title' => 'Shenandoah']);
    $setup['program']->songTitles()->attach($song->id, [
        'ensemble_id' => $setup['ensemble']->id,
        'sort_order' => 1,
        'notes' => '<p>Kept notes</p>',
        'video_path' => 'mp4s/songs/kept.mp4',
    ]);

    $this->actingAs($setup['user']);

    Livewire::test(Configure::class, ['digitalProgram' => $setup['dp']])
        ->call('save')
        ->assertHasNoErrors();

    $pivot = DB::table('program_song_title')->where('program_id', $setup['program']->id)->first();

    expect($pivot->song_title_id)->toBe($song->id)
        ->and($pivot->notes)->toBe('<p>Kept notes</p>')
        ->and($pivot->video_path)->toBe('mp4s/songs/kept.mp4');
});

test('new composers are parsed like everywhere else', function () {
    $setup = digitalProgramWithEnsemble();
    $setup['program']->songTitles()->attach(SongTitle::factory()->create()->id, ['ensemble_id' => $setup['ensemble']->id, 'sort_order' => 1]);

    $this->actingAs($setup['user']);

    Livewire::test(Configure::class, ['digitalProgram' => $setup['dp']])
        ->set('ensembleSongs.0', [[
            'songTitleId' => null,
            'title' => 'The Seal Lullaby',
            'composer' => 'Eric Whitacre',
            'arranger' => 'arr. John Rutter',
            'showLyrics' => false,
            'programNotes' => '',
        ]])
        ->call('save');

    $song = $setup['program']->songTitles()->with(['composer', 'arranger'])->first();

    expect($song->composer->artist_last_name)->toBe('Whitacre')
        ->and($song->arranger->artist_name)->toBe('John Rutter');
});

test('an imported catalog song becomes performed when a digital program adds it', function () {
    $setup = digitalProgramWithEnsemble();
    $imported = SongTitle::factory()->create(['song_title' => 'Imported Piece', 'composer_id' => null, 'arranger_id' => null, 'origin' => SongTitleOrigin::Imported]);
    $setup['program']->songTitles()->attach(SongTitle::factory()->create()->id, ['ensemble_id' => $setup['ensemble']->id, 'sort_order' => 1]);

    $this->actingAs($setup['user']);

    Livewire::test(Configure::class, ['digitalProgram' => $setup['dp']])
        ->set('ensembleSongs.0', [[
            'songTitleId' => null,
            'title' => 'Imported Piece',
            'composer' => '',
            'arranger' => '',
            'showLyrics' => false,
            'programNotes' => '',
        ]])
        ->call('save');

    expect($imported->fresh()->origin)->toBe(SongTitleOrigin::Performed)
        ->and($setup['program']->songTitles()->pluck('song_titles.id')->all())->toBe([$imported->id]);
});

test('an imported catalog song becomes performed when edit program adds it', function () {
    $user = User::factory()->create();
    $program = Program::factory()->for($user)->for(School::factory())->create();
    $imported = SongTitle::factory()->create(['song_title' => 'Imported Piece', 'composer_id' => null, 'arranger_id' => null, 'origin' => SongTitleOrigin::Imported]);

    $this->actingAs($user);

    Livewire::test(Edit::class, ['program' => $program])
        ->call('addEnsemble')
        ->set('ensembles.0.name', 'Concert Choir')
        ->set('ensembles.0.songs.0.title', 'Imported Piece')
        ->call('save')
        ->assertHasNoErrors();

    expect($imported->fresh()->origin)->toBe(SongTitleOrigin::Performed);
});
