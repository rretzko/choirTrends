<?php

declare(strict_types=1);

use App\Enums\RepertoireQuerySource;
use App\Models\Program;
use App\Models\RepertoireQuery;
use App\Models\SongTitle;
use App\Models\SongTitleAssessment;
use App\Models\User;
use App\Services\RepertoireSearchService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.anthropic.api_key' => 'test-api-key',
        'services.anthropic.api_version' => '2023-06-01',
        'services.anthropic.repertoire_search_model' => 'claude-sonnet-4-6',
        'services.anthropic.repertoire_search_max_web_searches' => 6,
    ]);
});

function fakeSubmitResultsResponse(array $results, array $interpretation = []): array
{
    return [
        'content' => [
            [
                'type' => 'tool_use',
                'id' => 'toolu_01',
                'name' => 'submit_repertoire_results',
                'input' => [
                    'query_interpretation' => array_merge([
                        'voicing' => 'SATB',
                        'school_level' => 'high_school',
                        'primary_ask' => 'difficulty_balance',
                        'interpretation_notes' => 'Easy tenor/bass, challenging soprano/alto.',
                    ], $interpretation),
                    'results' => $results,
                ],
            ],
        ],
    ];
}

/**
 * Runs the full create-then-process flow, mirroring how the Livewire components
 * and queued job use the service in production.
 */
function runSearch(
    string $query,
    RepertoireQuerySource $source,
    ?User $user = null,
    ?string $ipAddress = null,
    bool $restrictToOwnCatalog = false
): RepertoireQuery {
    $service = new RepertoireSearchService;

    $repertoireQuery = $service->createPendingQuery($query, $source, $user, $ipAddress);

    return $service->process($repertoireQuery, $restrictToOwnCatalog);
}

test('persists a repertoire query with the validated results when a matched candidate is returned', function () {
    $program = Program::factory()->create();
    $songTitle = SongTitle::factory()->create(['song_title' => 'Ave Maria']);
    $program->songTitles()->attach($songTitle);

    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([
            [
                'song_title' => 'Ave Maria',
                'composer' => 'Franz Biebl',
                'arranger' => null,
                'voicing' => 'SATB',
                'source' => 'internal_catalog',
                'matched_song_title_id' => $songTitle->id,
                'difficulty_by_part' => [
                    'soprano' => 'challenging',
                    'alto' => 'challenging',
                    'tenor' => 'easy',
                    'bass' => 'easy',
                ],
                'difficulty_source' => 'ai',
                'song_description' => 'A serene Latin motet setting the Ave Maria text.',
                'description_source' => 'ai',
                'fit_rationale' => 'Easy tenor/bass lines with a more demanding soprano/alto divisi.',
                'youtube_url' => 'https://www.youtube.com/watch?v=abc123',
                'youtube_confidence' => 'found_via_search',
                'citation_urls' => [],
                'tags' => [],
            ],
        ]), 200),
    ]);

    $result = runSearch(
        'High school SATB pieces easy for the men, challenging for the ladies',
        RepertoireQuerySource::Welcome,
        ipAddress: '203.0.113.5',
    );

    expect($result)->toBeInstanceOf(RepertoireQuery::class)
        ->and($result->error)->toBeNull()
        ->and($result->ip_address)->toBe('203.0.113.5')
        ->and($result->source)->toBe(RepertoireQuerySource::Welcome)
        ->and($result->response['results'])->toHaveCount(1)
        ->and($result->response['results'][0]['matched_song_title_id'])->toBe($songTitle->id)
        ->and($result->response['results'][0]['source'])->toBe('internal_catalog');
});

test('nulls out a hallucinated matched_song_title_id and demotes the result to web_knowledge', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([
            [
                'song_title' => 'Some Piece Not In The Catalog',
                'composer' => 'A Composer',
                'arranger' => null,
                'voicing' => 'SATB',
                'source' => 'internal_catalog',
                'matched_song_title_id' => 999999,
                'difficulty_by_part' => [
                    'soprano' => 'moderate', 'alto' => 'moderate', 'tenor' => 'moderate', 'bass' => 'moderate',
                ],
                'difficulty_source' => 'ai',
                'song_description' => null,
                'description_source' => null,
                'fit_rationale' => 'Fits the request.',
                'youtube_url' => null,
                'youtube_confidence' => null,
                'citation_urls' => [],
                'tags' => [],
            ],
        ]), 200),
    ]);

    $result = runSearch('Something festive', RepertoireQuerySource::SongTitles);

    expect($result->response['results'][0]['matched_song_title_id'])->toBeNull()
        ->and($result->response['results'][0]['source'])->toBe('web_knowledge');
});

test('strips a non-youtube url and its confidence', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([
            [
                'song_title' => 'Some Piece',
                'composer' => null,
                'arranger' => null,
                'voicing' => 'SATB',
                'source' => 'web_knowledge',
                'matched_song_title_id' => null,
                'difficulty_by_part' => [
                    'soprano' => 'unknown', 'alto' => 'unknown', 'tenor' => 'unknown', 'bass' => 'unknown',
                ],
                'difficulty_source' => null,
                'song_description' => null,
                'description_source' => null,
                'fit_rationale' => 'Fits the request.',
                'youtube_url' => 'https://not-youtube.example.com/watch?v=abc123',
                'youtube_confidence' => 'found_via_search',
                'citation_urls' => [],
                'tags' => [],
            ],
        ]), 200),
    ]);

    $result = runSearch('Something festive', RepertoireQuerySource::SongTitles);

    expect($result->response['results'][0]['youtube_url'])->toBeNull()
        ->and($result->response['results'][0]['youtube_confidence'])->toBeNull();
});

test('caches an assessment for a matched song title for reuse on future queries', function () {
    $program = Program::factory()->create();
    $songTitle = SongTitle::factory()->create();
    $program->songTitles()->attach($songTitle);

    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([
            [
                'song_title' => $songTitle->song_title,
                'composer' => null,
                'arranger' => null,
                'voicing' => 'SATB',
                'source' => 'internal_catalog',
                'matched_song_title_id' => $songTitle->id,
                'difficulty_by_part' => [
                    'soprano' => 'challenging', 'alto' => 'challenging', 'tenor' => 'easy', 'bass' => 'easy',
                ],
                'difficulty_source' => 'ai',
                'song_description' => null,
                'description_source' => null,
                'fit_rationale' => 'Fits the request.',
                'youtube_url' => 'https://youtu.be/abc123',
                'youtube_confidence' => 'found_via_search',
                'citation_urls' => [],
                'tags' => [],
            ],
        ]), 200),
    ]);

    runSearch('Easy for men, hard for ladies', RepertoireQuerySource::Welcome);

    $assessment = SongTitleAssessment::where('song_title_id', $songTitle->id)->first();

    expect($assessment)->not->toBeNull()
        ->and($assessment->voicing)->toBe('SATB')
        ->and($assessment->difficulty_by_part['tenor'])->toBe('easy')
        ->and($assessment->youtube_url)->toBe('https://youtu.be/abc123');
});

test('records the error on the existing query record when the AI never calls the results tool', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'content' => [
                ['type' => 'text', 'text' => 'I was unable to find a clear match.'],
            ],
        ], 200),
    ]);

    $result = runSearch('Gibberish query', RepertoireQuerySource::Welcome, ipAddress: '198.51.100.9');

    expect($result->error)->not->toBeNull()
        ->and($result->response)->toBeNull()
        ->and($result->ip_address)->toBe('198.51.100.9');
});

test('associates the query with an authenticated user and no ip when searched from Song Titles', function () {
    $user = User::factory()->withoutTwoFactor()->create();

    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([]), 200),
    ]);

    $result = runSearch('Anything', RepertoireQuerySource::SongTitles, user: $user);

    expect($result->user_id)->toBe($user->id)
        ->and($result->source)->toBe(RepertoireQuerySource::SongTitles);
});

test('createPendingQuery persists immediately, before the AI call runs', function () {
    $repertoireQuery = (new RepertoireSearchService)->createPendingQuery(
        'A query in flight',
        RepertoireQuerySource::Welcome,
        ipAddress: '203.0.113.20',
    );

    expect($repertoireQuery->exists)->toBeTrue()
        ->and($repertoireQuery->response)->toBeNull()
        ->and($repertoireQuery->error)->toBeNull()
        ->and(RepertoireQuery::guestQueriesFrom('203.0.113.20')->count())->toBe(1);
});

test('guestQueriesFrom scope counts only unauthenticated queries from a given ip', function () {
    RepertoireQuery::factory()->count(3)->create(['ip_address' => '203.0.113.10', 'user_id' => null]);
    RepertoireQuery::factory()->create(['ip_address' => '203.0.113.99', 'user_id' => null]);
    RepertoireQuery::factory()->forUser()->create(['ip_address' => null]);

    expect(RepertoireQuery::guestQueriesFrom('203.0.113.10')->count())->toBe(3);
});

test('limits web searches to the configured number', function (int $limit) {
    config(['services.anthropic.repertoire_search_max_web_searches' => $limit]);
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([]), 200),
    ]);

    runSearch('Something festive', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.40');

    Http::assertSent(fn (Request $request): bool => collect($request['tools'])->firstWhere('name', 'web_search')['max_uses'] === $limit);
})->with([3, 6]);

test('defaults to 3 web searches when no limit is set in the environment', function () {
    $services = require base_path('config/services.php');

    expect($services['anthropic']['repertoire_search_max_web_searches'])->toBe(3);
})->skip(fn (): bool => env('ANTHROPIC_REPERTOIRE_SEARCH_MAX_WEB_SEARCHES') !== null, 'limit is set in this environment');

test('sends no sampling parameters and leaves room for thinking, as Claude 5 models require', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([]), 200),
    ]);

    runSearch('Something festive', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.50');

    Http::assertSent(fn (Request $request): bool => ! array_key_exists('temperature', $request->data())
        && ! array_key_exists('top_p', $request->data())
        && $request['max_tokens'] === 16000);
});

test('sends the configured effort level', function () {
    config([
        'services.anthropic.repertoire_search_model' => 'claude-haiku-5-5',
        'services.anthropic.repertoire_search_effort' => 'low',
    ]);
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([]), 200),
    ]);

    runSearch('Something festive', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.51');

    Http::assertSent(fn (Request $request): bool => $request['model'] === 'claude-haiku-5-5'
        && $request['output_config'] === ['effort' => 'low']);
});

test('omits output_config when no effort level is configured', function (?string $effort) {
    config(['services.anthropic.repertoire_search_effort' => $effort]);
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([]), 200),
    ]);

    runSearch('Something festive', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.52');

    Http::assertSent(fn (Request $request): bool => ! array_key_exists('output_config', $request->data()));
})->with(['unset' => null, 'empty' => '']);

test('finds the results tool after thinking blocks at the start of the response', function () {
    $response = fakeSubmitResultsResponse([]);
    array_unshift($response['content'], ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig']);
    Http::fake(['api.anthropic.com/*' => Http::response($response, 200)]);

    $result = runSearch('Something festive', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.53');

    expect($result->error)->toBeNull()
        ->and($result->response['results'])->toBe([]);
});

test('records a rephrase message when the model declines the search', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'stop_reason' => 'refusal',
            'stop_details' => ['type' => 'refusal', 'category' => 'general_harms'],
            'content' => [],
        ], 200),
    ]);

    $result = runSearch('Something odd', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.54');

    expect($result->error)->toBe('The AI could not answer this search. Please try rephrasing it.')
        ->and($result->response)->toBeNull();
});

test('decodes a results list that the model sent as a JSON string', function () {
    $result = [
        'song_title' => 'Some Piece', 'composer' => null, 'arranger' => null, 'voicing' => 'SATB',
        'source' => 'web_knowledge', 'matched_song_title_id' => null,
        'difficulty_by_part' => ['soprano' => 'easy', 'alto' => 'easy', 'tenor' => 'easy', 'bass' => 'easy'],
        'difficulty_source' => 'ai',
        'fit_rationale' => 'Fits the request.', 'youtube_url' => null, 'youtube_confidence' => null,
    ];
    $response = fakeSubmitResultsResponse([]);
    $response['content'][0]['input']['results'] = json_encode([$result]);
    Http::fake(['api.anthropic.com/*' => Http::response($response, 200)]);

    $search = runSearch('Something festive', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.60');

    expect($search->error)->toBeNull()
        ->and($search->response['results'])->toHaveCount(1)
        ->and($search->response['results'][0]['song_title'])->toBe('Some Piece');
});

test('records a friendly error instead of crashing when the results are malformed', function (mixed $results) {
    $response = fakeSubmitResultsResponse([]);
    $response['content'][0]['input']['results'] = $results;
    Http::fake(['api.anthropic.com/*' => Http::response($response, 200)]);

    $search = runSearch('Something festive', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.61');

    expect($search->error)->toBe('The AI returned repertoire results in an unexpected format. Please try your search again.')
        ->and($search->response)->toBeNull();
})->with([
    'unparseable string' => 'not json at all',
    'list of strings' => [['oops']],
    'object instead of list' => [['song_title' => 'Lonely']],
    'number' => 42,
]);

test('records an error instead of crashing when a result is missing a required field', function () {
    $response = fakeSubmitResultsResponse([['song_title' => 'Some Piece']]);
    Http::fake(['api.anthropic.com/*' => Http::response($response, 200)]);

    $search = runSearch('Something festive', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.62');

    expect($search->error)->not->toBeNull()
        ->and($search->response)->toBeNull();
});

test('tells the model to search the web at least once before submitting', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([]), 200),
    ]);

    runSearch('Something festive', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.70');

    Http::assertSent(fn (Request $request): bool => str_contains($request['system'], 'Always make at least one web_search before submitting')
        && ! str_contains($request['system'], "don't burn search budget")
        && str_contains($request['messages'][0]['content'], 'Search the web (at least once)'));
});

test('sends the results tool in strict mode with no schema keywords strict mode rejects', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([]), 200),
    ]);

    runSearch('Something festive', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.80');

    Http::assertSent(function (Request $request): bool {
        $submitTool = collect($request['tools'])->firstWhere('name', 'submit_repertoire_results');
        $schemaJson = json_encode($submitTool['input_schema']);

        $voicing = $submitTool['input_schema']['properties']['query_interpretation']['properties']['voicing'];
        $matchedId = $submitTool['input_schema']['properties']['results']['items']['properties']['matched_song_title_id'];

        return $submitTool['strict'] === true
            && $voicing['anyOf'][0]['type'] === 'string'
            && ! in_array(null, $voicing['anyOf'][0]['enum'], true)
            && $voicing['anyOf'][1] === ['type' => 'null']
            && $matchedId === ['anyOf' => [['type' => 'integer'], ['type' => 'null']]]
            && ! preg_match('/"type":\[[^\]]*"null"/', $schemaJson)
            && ! str_contains($schemaJson, 'maxLength')
            && ! str_contains($schemaJson, 'minLength')
            && ! str_contains($schemaJson, 'maxItems')
            && ! str_contains($schemaJson, 'minItems');
    });
});

test('records a friendly error when the query interpretation is malformed', function (mixed $interpretation) {
    $response = fakeSubmitResultsResponse([]);
    $response['content'][0]['input']['query_interpretation'] = $interpretation;
    Http::fake(['api.anthropic.com/*' => Http::response($response, 200)]);

    $search = runSearch('High school festival closer', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.81');

    expect($search->error)->toBe('The AI returned repertoire results in an unexpected format. Please try your search again.')
        ->and($search->response)->toBeNull();
})->with([
    'leaked tool-call markup' => "\n<parameter name=\"voicing\">SATB",
    'null' => null,
    'missing primary_ask' => [['voicing' => 'SATB', 'school_level' => null, 'interpretation_notes' => 'n/a']],
    'non-string notes' => [['voicing' => null, 'school_level' => null, 'primary_ask' => 'other', 'interpretation_notes' => ['x']]],
    'non-string voicing' => [['voicing' => ['SATB'], 'school_level' => null, 'primary_ask' => 'other', 'interpretation_notes' => 'n/a']],
]);

test('enforces the limits that strict mode cannot express', function () {
    $result = fn (int $i): array => [
        'song_title' => "Piece {$i}", 'composer' => null, 'arranger' => null, 'voicing' => 'SATB',
        'source' => 'web_knowledge', 'matched_song_title_id' => null,
        'difficulty_by_part' => ['soprano' => 'easy', 'alto' => 'easy', 'tenor' => 'easy', 'bass' => 'easy'],
        'difficulty_source' => 'ai',
        'fit_rationale' => str_repeat('r', 400), 'youtube_url' => null, 'youtube_confidence' => null,
        'citation_urls' => ['https://a.test', 'https://b.test', 'https://c.test', 'https://d.test'],
        'tags' => ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'],
    ];
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse(
            array_map($result, range(1, 10)),
            ['interpretation_notes' => str_repeat('n', 300)],
        ), 200),
    ]);

    $search = runSearch('Something festive', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.82');
    $first = $search->response['results'][0];

    expect($search->response['results'])->toHaveCount(8)
        ->and($search->response['results'][7]['song_title'])->toBe('Piece 8')
        ->and(mb_strlen($first['fit_rationale']))->toBe(240)
        ->and($first['citation_urls'])->toBe(['https://a.test', 'https://b.test', 'https://c.test'])
        ->and($first['tags'])->toHaveCount(6)
        ->and(mb_strlen($search->response['query_interpretation']['interpretation_notes']))->toBe(200);
});

test('asks for the server-side refusal fallback on Sonnet 5.5', function () {
    config(['services.anthropic.repertoire_search_model' => 'claude-sonnet-5-5']);
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([]), 200),
    ]);

    runSearch('Something festive', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.90');

    Http::assertSent(fn (Request $request): bool => $request['fallbacks'] === 'default'
        && $request->header('anthropic-beta') === ['server-side-fallback-2026-07-01']
        && $request->header('x-api-key') === ['test-api-key']);
});

test('keeps the refusal fallback on every resumed request after a pause', function () {
    config(['services.anthropic.repertoire_search_model' => 'claude-sonnet-5-5']);
    Http::fakeSequence('api.anthropic.com/*')
        ->push(['stop_reason' => 'pause_turn', 'content' => []], 200)
        ->push(fakeSubmitResultsResponse([]), 200);

    runSearch('Something festive', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.91');

    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $request): bool => ($request->data()['fallbacks'] ?? null) !== 'default');
});

test('does not send the refusal fallback to models that reject it', function (string $model) {
    config(['services.anthropic.repertoire_search_model' => $model]);
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([]), 200),
    ]);

    runSearch('Something festive', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.92');

    Http::assertSent(fn (Request $request): bool => ! array_key_exists('fallbacks', $request->data())
        && ! $request->hasHeader('anthropic-beta'));
})->with(['claude-sonnet-4-6', 'claude-haiku-5-5']);

test('defaults to Sonnet 5.5 at medium effort when the environment sets neither', function () {
    $services = require base_path('config/services.php');

    expect($services['anthropic']['repertoire_search_model'])->toBe('claude-sonnet-5-5')
        ->and($services['anthropic']['repertoire_search_effort'])->toBe('medium')
        ->and($services['anthropic']['song_research_model'])->toBe('claude-sonnet-4-6');
})->skip(
    fn (): bool => env('ANTHROPIC_REPERTOIRE_SEARCH_MODEL') !== null || env('ANTHROPIC_REPERTOIRE_SEARCH_EFFORT') !== null || env('ANTHROPIC_SONG_RESEARCH_MODEL') !== null,
    'set in this environment'
);

test('cleans placeholder and note-filled composer and arranger names before saving', function () {
    $result = fn (string $title, ?string $composer, ?string $arranger): array => [
        'song_title' => $title, 'composer' => $composer, 'arranger' => $arranger, 'voicing' => 'SATB',
        'source' => 'web_knowledge', 'matched_song_title_id' => null,
        'difficulty_by_part' => ['soprano' => 'easy', 'alto' => 'easy', 'tenor' => 'easy', 'bass' => 'easy'],
        'difficulty_source' => 'ai',
        'fit_rationale' => 'Fits the request.', 'youtube_url' => null, 'youtube_confidence' => null,
    ];
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([
            $result('Poor Wayfaring Stranger', 'Traditional Appalachian folk hymn', 'Various (e.g., Robert DeCormier, Mack Wilberg, Mark Hayes)'),
            $result('Shenandoah', 'trad., arr. Jonathan Quilter / various', null),
            $result('We Shall Overcome', 'Traditional', '(GIA SATB divisi setting)'),
            $result('Sure on This Shining Night', 'Morten Lauridsen', null),
        ]), 200),
    ]);

    $search = runSearch('Appalachian concert', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.95');
    $names = collect($search->response['results'])->map(fn (array $r): array => [$r['composer'], $r['arranger']])->all();

    expect($names)->toBe([
        ['Traditional Appalachian folk hymn', null],
        ['Traditional', 'Jonathan Quilter'],
        ['Traditional', null],
        ['Morten Lauridsen', null],
    ]);
});

test('tells the model to give names only in the composer and arranger fields', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([]), 200),
    ]);

    runSearch('Something festive', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.96');

    Http::assertSent(function (Request $request): bool {
        $properties = collect($request['tools'])->firstWhere('name', 'submit_repertoire_results')['input_schema']['properties']['results']['items']['properties'];

        return str_contains($properties['composer']['description'], "Never a description, a list of options, 'various'")
            && str_contains($properties['arranger']['description'], 'The one arranger of the specific edition')
            && str_contains($properties['song_title']['description'], 'Not a collection, suite or set');
    });
});

test('does not ask the model for a song description, which the search never shows', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([]), 200),
    ]);

    runSearch('Something festive', RepertoireQuerySource::SongTitles);

    Http::assertSent(function (Request $request): bool {
        $submitTool = collect($request['tools'])->firstWhere('name', 'submit_repertoire_results');
        $itemSchema = $submitTool['input_schema']['properties']['results']['items'];

        return ! array_key_exists('song_description', $itemSchema['properties'])
            && ! array_key_exists('description_source', $itemSchema['properties'])
            && ! in_array('song_description', $itemSchema['required'], true)
            && ! str_contains($request['system'], 'song_description');
    });
});

test('strips song_description and description_source if the model returns them anyway', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([
            [
                'song_title' => 'Some Piece', 'composer' => null, 'arranger' => null, 'voicing' => 'SATB',
                'source' => 'web_knowledge', 'matched_song_title_id' => null,
                'difficulty_by_part' => ['soprano' => 'unknown', 'alto' => 'unknown', 'tenor' => 'unknown', 'bass' => 'unknown'],
                'difficulty_source' => null,
                'song_description' => 'A lyrical, accessible piece for mixed choir.',
                'description_source' => 'publisher',
                'fit_rationale' => 'Fits the request.', 'youtube_url' => null, 'youtube_confidence' => null,
                'citation_urls' => [], 'tags' => [],
            ],
        ]), 200),
    ]);

    $result = runSearch('Something festive', RepertoireQuerySource::SongTitles);

    expect($result->error)->toBeNull()
        ->and($result->response['results'][0])->not->toHaveKey('song_description')
        ->and($result->response['results'][0])->not->toHaveKey('description_source');
});

test('resumes a paused web-search turn by sending the paused content back, then uses the final results', function () {
    $pausedContent = [
        ['type' => 'server_tool_use', 'id' => 'srvtoolu_01', 'name' => 'web_search', 'input' => ['query' => 'easy TTBB carols']],
    ];

    Http::fakeSequence('api.anthropic.com/*')
        ->push(['stop_reason' => 'pause_turn', 'content' => $pausedContent], 200)
        ->push(array_merge(fakeSubmitResultsResponse([
            [
                'song_title' => 'Some Piece', 'composer' => null, 'arranger' => null, 'voicing' => 'TTBB',
                'source' => 'web_knowledge', 'matched_song_title_id' => null,
                'difficulty_by_part' => ['soprano' => 'n/a', 'alto' => 'n/a', 'tenor' => 'easy', 'bass' => 'easy'],
                'difficulty_source' => 'ai',
                'fit_rationale' => 'Fits the request.', 'youtube_url' => null, 'youtube_confidence' => null,
            ],
        ]), ['stop_reason' => 'tool_use']), 200);

    $result = runSearch('Easy TTBB carols', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.30');

    expect($result->error)->toBeNull()
        ->and($result->response['results'])->toHaveCount(1);

    Http::assertSentCount(2);
    Http::assertSent(function (Request $request) use ($pausedContent): bool {
        $messages = $request['messages'];

        return count($messages) === 2
            && $messages[1]['role'] === 'assistant'
            && $messages[1]['content'] === $pausedContent;
    });
});

test('records an error instead of looping forever when the API keeps pausing', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response(['stop_reason' => 'pause_turn', 'content' => []], 200),
    ]);

    $result = runSearch('Easy TTBB carols', RepertoireQuerySource::Welcome, ipAddress: '203.0.113.31');

    expect($result->error)->not->toBeNull()
        ->and($result->response)->toBeNull();

    Http::assertSentCount(4);
});

test('forces difficulty_source to null when all four parts are unknown or n/a', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeSubmitResultsResponse([
            [
                'song_title' => 'Some Piece', 'composer' => null, 'arranger' => null, 'voicing' => 'SATB',
                'source' => 'web_knowledge', 'matched_song_title_id' => null,
                'difficulty_by_part' => ['soprano' => 'unknown', 'alto' => 'n/a', 'tenor' => 'unknown', 'bass' => 'n/a'],
                'difficulty_source' => 'ai',
                'song_description' => null, 'description_source' => null,
                'fit_rationale' => 'Fits the request.', 'youtube_url' => null, 'youtube_confidence' => null,
                'citation_urls' => [], 'tags' => [],
            ],
        ]), 200),
    ]);

    $result = runSearch('Something festive', RepertoireQuerySource::SongTitles);

    expect($result->response['results'][0]['difficulty_source'])->toBeNull();
});
