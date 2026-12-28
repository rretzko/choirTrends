<?php

declare(strict_types=1);

use App\Livewire\Founder\ImportSongs;
use App\Models\SongTitle;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.founder' => 'founder@example.com']);
    $this->founder = User::factory()->withoutTwoFactor()->founder()->create();
});

function songUpload(string $contents, string $name = 'songs.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $contents);
}

test('the founder can open the page from the founder menu', function () {
    $this->actingAs($this->founder)
        ->get(route('founder.importSongs'))
        ->assertOk()
        ->assertSee('Import Songs');
});

test('other users cannot use it', function () {
    $user = User::factory()->withoutTwoFactor()->create();

    $this->actingAs($user)->get(route('founder.importSongs'))->assertForbidden();
    Livewire::actingAs($user)->test(ImportSongs::class)->assertForbidden();
});

test('guests are redirected to login', function () {
    $this->get(route('founder.importSongs'))->assertRedirect(route('login'));
});

test('checking a file shows what would happen and saves nothing', function () {
    Livewire::actingAs($this->founder)->test(ImportSongs::class)
        ->set('csvFile', songUpload("Title,Composer,Arranger,Voicing\nCindy,Alice Parker,,TTBB\nViva La Vida,Got it from musicnotes website,,Unison\n"))
        ->call('check')
        ->assertHasNoErrors()
        ->assertSee('Nothing has been saved yet')
        ->assertSee('Import 1 new songs')
        ->assertSee('Needs review (skipped)')
        ->assertSee('does not look like a person');

    expect(SongTitle::count())->toBe(0);
});

test('importing adds the new songs and reports the result', function () {
    $component = Livewire::actingAs($this->founder)->test(ImportSongs::class)
        ->set('csvFile', songUpload("Title,Composer,Arranger,Voicing\nCindy,Alice Parker,,TTBB\n"))
        ->call('check')
        ->call('import')
        ->assertSet('imported', true)
        ->assertSee('1 songs added to the catalog');

    expect(SongTitle::query()->where('song_title', 'Cindy')->exists())->toBeTrue();

    $component->call('check')->assertSee('Already in the catalog');
    expect(SongTitle::count())->toBe(1);
});

test('a file is required and must be a CSV with the right columns', function () {
    Livewire::actingAs($this->founder)->test(ImportSongs::class)
        ->call('check')
        ->assertHasErrors(['csvFile' => 'required'])
        ->set('csvFile', UploadedFile::fake()->image('photo.png'))
        ->call('check')
        ->assertHasErrors(['csvFile' => 'mimes'])
        ->set('csvFile', songUpload("Name,Writer\nCindy,Alice Parker\n"))
        ->call('check')
        ->assertHasErrors('csvFile')
        ->assertSet('report', []);
});

test('choosing a new file clears the last report', function () {
    Livewire::actingAs($this->founder)->test(ImportSongs::class)
        ->set('csvFile', songUpload("Title,Composer,Arranger,Voicing\nCindy,Alice Parker,,TTBB\n"))
        ->call('check')
        ->set('csvFile', songUpload("Title,Composer,Arranger,Voicing\nJoy,Hans Bridger Heruth,,TTBB\n"))
        ->assertSet('report', []);
});

test('a file with characters that are not UTF-8 is checked and imported without breaking the page', function () {
    $csv = "Title,Composer,Arranger,Voicing\nConvidando est la noche,Juan Garcia de Z\x82spedes,Eugene Rogers,TTBB\nCindy,Alice Parker,,TTBB\n";

    Livewire::actingAs($this->founder)->test(ImportSongs::class)
        ->set('csvFile', songUpload($csv))
        ->call('check')
        ->assertOk()
        ->assertSee('unreadable characters')
        ->assertSee('Juan Garcia de Z?spedes')
        ->call('import')
        ->assertOk()
        ->assertSee('1 songs added to the catalog');

    expect(SongTitle::query()->pluck('song_title')->all())->toBe(['Cindy']);
});
