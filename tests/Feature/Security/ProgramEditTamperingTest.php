<?php

declare(strict_types=1);

use App\Enums\EnsembleType;
use App\Livewire\Ensembles\Edit as EnsembleEdit;
use App\Livewire\Programs\Edit;
use App\Livewire\Programs\SongMediaManager;
use App\Models\Artist;
use App\Models\Ensemble;
use App\Models\Program;
use App\Models\School;
use App\Models\SongTitle;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake();
});

/**
 * A director's program with one ensemble and one song that has an uploaded video.
 *
 * @return array{user: User, school: School, program: Program, ensemble: Ensemble, song: SongTitle}
 */
function programWithVideo(string $videoPath = 'mp4s/songs/mine.mp4'): array
{
    $user = User::factory()->create();
    $school = School::factory()->create();
    $user->schools()->attach($school);
    $program = Program::factory()->for($user)->for($school)->create();
    $ensemble = Ensemble::factory()->create(['school_id' => $school->id, 'ensemble_name' => 'Concert Choir']);
    $song = SongTitle::factory()->create();

    Storage::put($videoPath, 'video');

    $program->songTitles()->attach($song->id, [
        'ensemble_id' => $ensemble->id,
        'sort_order' => 1,
        'ensemble_sort_order' => 1,
        'video_path' => $videoPath,
        'video_visibility' => 'Private',
        'video_uploaded_at' => '2026-03-01 10:00:00',
    ]);

    return compact('user', 'school', 'program', 'ensemble', 'song');
}

function songPivot(Program $program, SongTitle $song): object
{
    return DB::table('program_song_title')
        ->where('program_id', $program->id)
        ->where('song_title_id', $song->id)
        ->first();
}

test('another school\'s ensemble cannot be renamed by sending its id', function () {
    $mine = programWithVideo();
    $otherEnsemble = Ensemble::factory()->create(['ensemble_name' => 'Their Choir']);

    $this->actingAs($mine['user']);

    Livewire::test(Edit::class, ['program' => $mine['program']])
        ->set('ensembles.0.id', $otherEnsemble->id)
        ->set('ensembles.0.editable', true)
        ->set('ensembles.0.name', 'Renamed By Attacker')
        ->set('ensembles.0.type', EnsembleType::TenorBass->value)
        ->call('save')
        ->assertHasNoErrors();

    $otherEnsemble->refresh();

    expect($otherEnsemble->ensemble_name)->toBe('Their Choir')
        ->and($otherEnsemble->type)->not->toBe(EnsembleType::TenorBass);

    $newEnsemble = Ensemble::query()->where('ensemble_name', 'Renamed By Attacker')->first();

    expect($newEnsemble?->school_id)->toBe($mine['school']->id)
        ->and(songPivot($mine['program'], $mine['song'])->ensemble_id)->toBe($newEnsemble?->id);
});

test('an ensemble other directors use is not renamed even when the form says it is editable', function () {
    $mine = programWithVideo();
    $colleague = User::factory()->create();
    $colleagueProgram = Program::factory()->for($colleague)->for($mine['school'])->create();
    $colleagueProgram->songTitles()->attach(SongTitle::factory()->create()->id, [
        'ensemble_id' => $mine['ensemble']->id,
        'sort_order' => 1,
    ]);

    $this->actingAs($mine['user']);

    Livewire::test(Edit::class, ['program' => $mine['program']])
        ->assertSet('ensembles.0.editable', false)
        ->set('ensembles.0.editable', true)
        ->set('ensembles.0.name', 'Renamed')
        ->set('ensembles.0.type', EnsembleType::TenorBass->value)
        ->call('save')
        ->assertHasNoErrors();

    expect($mine['ensemble']->fresh()->ensemble_name)->toBe('Concert Choir')
        ->and($mine['ensemble']->fresh()->type)->not->toBe(EnsembleType::TenorBass)
        ->and(songPivot($mine['program'], $mine['song'])->ensemble_id)->toBe($mine['ensemble']->id);
});

test('a director can still rename their own unshared ensemble', function () {
    $mine = programWithVideo();

    $this->actingAs($mine['user']);

    Livewire::test(Edit::class, ['program' => $mine['program']])
        ->set('ensembles.0.name', 'Chamber Singers')
        ->call('save')
        ->assertHasNoErrors();

    expect($mine['ensemble']->fresh()->ensemble_name)->toBe('Chamber Singers');
});

test('a song cannot be pointed at a file that is not this program\'s video', function (string $path) {
    $mine = programWithVideo();
    Storage::put('mp4s/songs/someone-elses.mp4', 'private video');

    $this->actingAs($mine['user']);

    Livewire::test(Edit::class, ['program' => $mine['program']])
        ->set('ensembles.0.songs.0.videoPath', $path)
        ->set('ensembles.0.songs.0.videoVisibility', 'Public')
        ->call('save')
        ->assertHasNoErrors();

    $pivot = songPivot($mine['program'], $mine['song']);

    expect($pivot->video_path)->toBeNull()
        ->and($pivot->video_uploaded_at)->toBeNull();

    $this->get(route('videos.song', [$mine['program'], $mine['song']->id]))->assertNotFound();
})->with([
    'another director\'s video' => 'mp4s/songs/someone-elses.mp4',
    'environment file' => '../../.env',
    'other storage' => 'concert-programs/program.pdf',
]);

test('saving keeps the song\'s video and its original upload date', function () {
    $mine = programWithVideo();

    $this->actingAs($mine['user']);

    Livewire::test(Edit::class, ['program' => $mine['program']])
        ->set('eventName', 'Renamed Concert')
        ->call('save')
        ->assertHasNoErrors();

    $pivot = songPivot($mine['program'], $mine['song']);

    expect($pivot->video_path)->toBe('mp4s/songs/mine.mp4')
        ->and($pivot->video_uploaded_at)->toBe('2026-03-01 10:00:00');
});

test('an unknown visibility value is saved as private', function () {
    $mine = programWithVideo();

    $this->actingAs($mine['user']);

    Livewire::test(Edit::class, ['program' => $mine['program']])
        ->set('ensembles.0.songs.0.videoVisibility', 'Everyone')
        ->call('save')
        ->assertHasNoErrors();

    expect(songPivot($mine['program'], $mine['song'])->video_visibility)->toBe('Private');
});

test('a composer id that is not already on this program is replaced by the typed name', function () {
    $mine = programWithVideo();
    $unrelated = Artist::factory()->create(['artist_name' => 'Unrelated Composer']);

    $this->actingAs($mine['user']);

    Livewire::test(Edit::class, ['program' => $mine['program']])
        ->set('ensembles.0.songs.0.composer', 'Moses Hogan')
        ->set('ensembles.0.songs.0.composerEditable', false)
        ->set('ensembles.0.songs.0.composerId', $unrelated->id)
        ->call('save')
        ->assertHasNoErrors();

    $songTitleId = songPivotFor($mine['program'])->song_title_id;

    expect(SongTitle::find($songTitleId)->composer_id)->not->toBe($unrelated->id)
        ->and(SongTitle::find($songTitleId)->composer->artist_name)->toContain('Hogan');
});

function songPivotFor(Program $program): object
{
    return DB::table('program_song_title')->where('program_id', $program->id)->first();
}

test('the media manager will not take a video path or song from the browser', function (string $property, mixed $value) {
    $mine = programWithVideo();

    $this->actingAs($mine['user']);

    expect(fn () => Livewire::test(SongMediaManager::class, ['program' => $mine['program']])
        ->call('open', $mine['song']->id)
        ->set($property, $value))
        ->toThrow(CannotUpdateLockedPropertyException::class);
})->with([
    'video path' => ['videoPath', 'mp4s/songs/someone-elses.mp4'],
    'song' => ['songTitleId', 999],
]);

test('removing a song\'s video deletes only that song\'s stored file', function () {
    $mine = programWithVideo();
    Storage::put('mp4s/songs/someone-elses.mp4', 'private video');

    $this->actingAs($mine['user']);

    Livewire::test(SongMediaManager::class, ['program' => $mine['program']])
        ->call('open', $mine['song']->id)
        ->call('removeAudioVideo');

    Storage::assertMissing('mp4s/songs/mine.mp4');
    Storage::assertExists('mp4s/songs/someone-elses.mp4');
    expect(songPivot($mine['program'], $mine['song'])->video_path)->toBeNull();
});

test('removing a video another song still uses keeps the file', function () {
    $mine = programWithVideo();
    $otherSong = SongTitle::factory()->create();
    $mine['program']->songTitles()->attach($otherSong->id, ['sort_order' => 2, 'video_path' => 'mp4s/songs/mine.mp4']);

    $this->actingAs($mine['user']);

    Livewire::test(SongMediaManager::class, ['program' => $mine['program']])
        ->call('open', $mine['song']->id)
        ->call('removeAudioVideo');

    Storage::assertExists('mp4s/songs/mine.mp4');
    expect(songPivot($mine['program'], $mine['song'])->video_path)->toBeNull();
});

test('the ensemble page will not take the editable flag from the browser', function () {
    $mine = programWithVideo();

    $this->actingAs($mine['user']);

    expect(fn () => Livewire::test(EnsembleEdit::class, ['ensemble' => $mine['ensemble']])->set('editable', true))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

test('an ensemble other directors use cannot be removed or renamed from its page', function () {
    $mine = programWithVideo();
    $colleagueProgram = Program::factory()->for(User::factory())->for($mine['school'])->create();
    $colleagueProgram->songTitles()->attach(SongTitle::factory()->create()->id, ['ensemble_id' => $mine['ensemble']->id, 'sort_order' => 1]);

    $this->actingAs($mine['user']);

    Livewire::test(EnsembleEdit::class, ['ensemble' => $mine['ensemble']])
        ->assertSet('editable', false)
        ->call('remove')
        ->assertForbidden();

    Livewire::test(EnsembleEdit::class, ['ensemble' => $mine['ensemble']])
        ->set('ensembleName', 'Renamed')
        ->call('save');

    expect($mine['ensemble']->fresh()->ensemble_name)->toBe('Concert Choir');
});

test('a director leaving the school cannot keep editing its ensemble from an open page', function () {
    $mine = programWithVideo();

    $this->actingAs($mine['user']);

    $page = Livewire::test(EnsembleEdit::class, ['ensemble' => $mine['ensemble']]);

    $mine['user']->schools()->detach($mine['school']);

    $page->set('ensembleName', 'Renamed')->call('save')->assertForbidden();

    expect($mine['ensemble']->fresh()->ensemble_name)->toBe('Concert Choir');
});
