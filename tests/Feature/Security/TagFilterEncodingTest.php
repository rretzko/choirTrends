<?php

declare(strict_types=1);

use App\Livewire\Catalog\Index as CatalogIndex;
use App\Livewire\SongTitles\Index;
use App\Models\Program;
use App\Models\School;
use App\Models\SongTitle;
use App\Models\SongTitleTag;
use App\Models\User;
use Illuminate\Support\Js;
use Livewire\Livewire;

const MALICIOUS_TAG = "x'),\$event.view.eval('alert(document.cookie)'),('";

test('a tag with quotes cannot break out of the filter button\'s click handler', function () {
    $user = User::factory()->create();
    $song = SongTitle::factory()->create();
    SongTitleTag::factory()->create(['song_title_id' => $song->id, 'tag' => MALICIOUS_TAG]);

    $this->actingAs($user);

    $html = Livewire::test(Index::class)->html();

    expect($html)
        ->toContain('toggleTagFilter('.Js::from(MALICIOUS_TAG)->toHtml().')')
        ->not->toContain("toggleTagFilter('x&#039;)")
        ->not->toContain("toggleTagFilter('x')");
});

test('a tag with an apostrophe still filters songs', function () {
    $user = User::factory()->create();
    $program = Program::factory()->for($user)->for(School::factory())->create();
    $tagged = SongTitle::factory()->create(['song_title' => 'Tagged Piece']);
    $untagged = SongTitle::factory()->create(['song_title' => 'Untagged Piece']);
    $program->songTitles()->attach([$tagged->id, $untagged->id]);
    SongTitleTag::factory()->create(['song_title_id' => $tagged->id, 'tag' => "Women's choir"]);

    $this->actingAs($user);

    Livewire::test(Index::class)
        ->call('toggleTagFilter', "Women's choir")
        ->assertSet('tagFilter', ["Women's choir"])
        ->assertSee('Tagged Piece')
        ->assertDontSee('Untagged Piece');
});

test('song titles with quotes are passed to the video player as encoded strings', function () {
    $user = User::factory()->create();
    $program = Program::factory()->for($user)->for(School::factory())->create(['video_path' => null]);
    $song = SongTitle::factory()->create(['song_title' => "O'Neil \"Sings\" \\ </script>"]);
    $program->songTitles()->attach($song->id, [
        'sort_order' => 1,
        'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'video_visibility' => 'Public',
    ]);

    $this->actingAs($user);

    $html = Livewire::test(Index::class)->html();

    expect($html)
        ->toContain(Js::from($song->song_title)->toHtml())
        ->not->toContain('addslashes');
});

test('the shared catalog passes song titles as encoded strings', function () {
    $user = User::factory()->create(['catalog_token' => 'share-token', 'catalog_enabled_at' => now()]);
    $program = Program::factory()->for($user)->for(School::factory())->create();
    $song = SongTitle::factory()->create(['song_title' => "Jesu', Joy"]);
    $program->songTitles()->attach($song->id, [
        'sort_order' => 1,
        'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'video_visibility' => 'Public',
    ]);

    Livewire::test(CatalogIndex::class, ['token' => 'share-token'])
        ->call('showProgramDetails', $program->id)
        ->assertSeeHtml('playSongYouTube('.$song->id.', '.Js::from($song->song_title)->toHtml().')');
});
