<?php

declare(strict_types=1);

use App\Enums\AuthorshipType;
use App\Jobs\DescribeSongsFromRepertoireSearch;
use App\Models\RepertoireQuery;
use App\Models\SongTitle;
use App\Models\SongTitleDescription;
use App\Services\SongDescriptionService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.anthropic.api_key' => 'test-api-key',
        'services.anthropic.api_version' => '2023-06-01',
        'services.anthropic.repertoire_search_model' => 'claude-haiku-5-5',
        'services.anthropic.song_research_model' => 'claude-sonnet-4-6',
    ]);
});

/**
 * @param  list<array{song_title_id: int, song_description: ?string}>  $descriptions
 */
function fakeSongDescriptionsResponse(array $descriptions): void
{
    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'stop_reason' => 'tool_use',
            'content' => [
                [
                    'type' => 'tool_use',
                    'id' => 'toolu_01',
                    'name' => 'submit_song_descriptions',
                    'input' => ['descriptions' => $descriptions],
                ],
            ],
        ], 200),
    ]);
}

test('records an ai description for each song that lacks one, in a single request without web search', function () {
    $first = SongTitle::factory()->create(['song_title' => 'Ave Maria']);
    $second = SongTitle::factory()->create(['song_title' => 'Shenandoah']);
    $query = RepertoireQuery::factory()->create();

    fakeSongDescriptionsResponse([
        ['song_title_id' => $first->id, 'song_description' => 'A serene Latin motet.'],
        ['song_title_id' => $second->id, 'song_description' => 'An American folk song about the river.'],
    ]);

    $recorded = app(SongDescriptionService::class)->describeMissing([$first->id, $second->id], $query->id);

    expect($recorded)->toBe(2);

    $description = SongTitleDescription::where('song_title_id', $first->id)->sole();
    expect($description->description)->toBe('A serene Latin motet.')
        ->and($description->authorship_type)->toBe(AuthorshipType::Ai)
        ->and($description->repertoire_query_id)->toBe($query->id)
        ->and($description->model_version)->toBe('claude-sonnet-4-6');

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($first, $second): bool {
        if ($request['model'] !== 'claude-sonnet-4-6') {
            return false;
        }

        $toolNames = collect($request['tools'])->pluck('name')->all();
        $message = $request['messages'][0]['content'];

        return $toolNames === ['submit_song_descriptions']
            && str_contains($message, "id {$first->id}: \"Ave Maria\"")
            && str_contains($message, "id {$second->id}: \"Shenandoah\"");
    });
});

test('makes no request when every song already has an ai description', function () {
    $song = SongTitle::factory()->create();
    SongTitleDescription::factory()->create(['song_title_id' => $song->id, 'description' => 'Already described.']);
    Http::fake();

    $recorded = app(SongDescriptionService::class)->describeMissing([$song->id]);

    expect($recorded)->toBe(0)
        ->and(SongTitleDescription::where('song_title_id', $song->id)->sole()->description)->toBe('Already described.');

    Http::assertNothingSent();
});

test('only asks about songs without an ai description and leaves existing ones untouched', function () {
    $described = SongTitle::factory()->create(['song_title' => 'Already Described']);
    SongTitleDescription::factory()->create(['song_title_id' => $described->id, 'description' => 'Keep me.']);
    $undescribed = SongTitle::factory()->create(['song_title' => 'Needs Words']);

    fakeSongDescriptionsResponse([
        ['song_title_id' => $undescribed->id, 'song_description' => 'A new description.'],
        ['song_title_id' => $described->id, 'song_description' => 'Should not overwrite.'],
    ]);

    app(SongDescriptionService::class)->describeMissing([$described->id, $undescribed->id]);

    expect(SongTitleDescription::where('song_title_id', $described->id)->sole()->description)->toBe('Keep me.')
        ->and(SongTitleDescription::where('song_title_id', $undescribed->id)->sole()->description)->toBe('A new description.');

    Http::assertSent(fn (Request $request): bool => ! str_contains($request['messages'][0]['content'], 'Already Described'));
});

test('a publisher description does not count as an ai description', function () {
    $song = SongTitle::factory()->create();
    SongTitleDescription::factory()->create([
        'song_title_id' => $song->id,
        'authorship_type' => AuthorshipType::Publisher->value,
    ]);

    fakeSongDescriptionsResponse([['song_title_id' => $song->id, 'song_description' => 'An AI description.']]);

    expect(app(SongDescriptionService::class)->describeMissing([$song->id]))->toBe(1)
        ->and(SongTitleDescription::where('song_title_id', $song->id)->count())->toBe(2);
});

test('skips null, blank, and unrequested song ids in the response', function () {
    $unknownPiece = SongTitle::factory()->create();
    $blankPiece = SongTitle::factory()->create();
    $notAsked = SongTitle::factory()->create();

    fakeSongDescriptionsResponse([
        ['song_title_id' => $unknownPiece->id, 'song_description' => null],
        ['song_title_id' => $blankPiece->id, 'song_description' => '   '],
        ['song_title_id' => $notAsked->id, 'song_description' => 'Was never requested.'],
        ['song_title_id' => 999999, 'song_description' => 'No such song.'],
    ]);

    $recorded = app(SongDescriptionService::class)->describeMissing([$unknownPiece->id, $blankPiece->id]);

    expect($recorded)->toBe(0)
        ->and(SongTitleDescription::count())->toBe(0);
});

test('truncates a description longer than 500 characters', function () {
    $song = SongTitle::factory()->create();
    fakeSongDescriptionsResponse([['song_title_id' => $song->id, 'song_description' => str_repeat('a', 600)]]);

    app(SongDescriptionService::class)->describeMissing([$song->id]);

    expect(mb_strlen(SongTitleDescription::where('song_title_id', $song->id)->sole()->description))->toBe(500);
});

test('throws when the model does not call the submit tool, so the job can retry', function () {
    $song = SongTitle::factory()->create();
    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'stop_reason' => 'end_turn',
            'content' => [['type' => 'text', 'text' => 'I am not sure.']],
        ], 200),
    ]);

    app(SongDescriptionService::class)->describeMissing([$song->id]);
})->throws(RuntimeException::class, 'did not return song descriptions');

test('makes no request for an empty id list', function () {
    Http::fake();

    expect(app(SongDescriptionService::class)->describeMissing([]))->toBe(0);

    Http::assertNothingSent();
});

test('the job passes its song ids and query id to the service', function () {
    $song = SongTitle::factory()->create();
    $query = RepertoireQuery::factory()->create();
    fakeSongDescriptionsResponse([['song_title_id' => $song->id, 'song_description' => 'From the job.']]);

    (new DescribeSongsFromRepertoireSearch([$song->id], $query->id))->handle(app(SongDescriptionService::class));

    expect(SongTitleDescription::where('song_title_id', $song->id)->sole())
        ->description->toBe('From the job.')
        ->repertoire_query_id->toBe($query->id);
});
