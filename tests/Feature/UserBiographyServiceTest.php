<?php

declare(strict_types=1);

use App\Jobs\GenerateUserBiography;
use App\Models\Program;
use App\Models\School;
use App\Models\User;
use App\Models\UserBiography;
use App\Services\UserBiographyService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Cache::flush();
    config([
        'services.anthropic.api_key' => 'test-api-key',
        'services.anthropic.api_version' => '2023-06-01',
        'services.anthropic.biography_model' => 'claude-sonnet-5-5',
        'services.anthropic.biography_max_web_searches' => 3,
    ]);
});

/**
 * @param  list<string>  $paragraphs
 * @return array<string, mixed>
 */
function biographyToolResponse(array $paragraphs): array
{
    return [
        'stop_reason' => 'tool_use',
        'content' => [
            ['type' => 'text', 'text' => 'Here it is.'],
            ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'submit_biography', 'input' => ['paragraphs' => $paragraphs]],
        ],
    ];
}

test('writes escaped paragraphs from the director\'s schools and programs using web search', function () {
    $user = User::factory()->withoutTwoFactor()->create(['name' => 'Harriet Bellweather']);
    $school = School::factory()->create(['school_name' => 'Lakeside High School', 'geo_state' => 'NJ']);
    $user->schools()->attach($school);
    Program::factory()->for($user)->for($school)->create(['event_date' => '2024-12-10']);
    Program::factory()->for($user)->for($school)->create(['event_date' => '2026-05-20']);

    Http::fake(['api.anthropic.com/*' => Http::response(biographyToolResponse([
        'Harriet Bellweather directs the choirs at Lakeside.',
        'She loves <b>Brahms</b> & Byrd.',
    ]))]);

    $html = app(UserBiographyService::class)->generate($user);

    expect($html)->toBe('<p>Harriet Bellweather directs the choirs at Lakeside.</p><p>She loves &lt;b&gt;Brahms&lt;/b&gt; &amp; Byrd.</p>');

    Http::assertSent(function (Request $request): bool {
        $message = $request['messages'][0]['content'];

        return $request['model'] === 'claude-sonnet-5-5'
            && $request['tools'][0]['type'] === 'web_search_20250305'
            && $request['tools'][0]['max_uses'] === 3
            && $request['tools'][1]['name'] === 'submit_biography'
            && str_contains($message, 'Harriet Bellweather')
            && str_contains($message, 'Lakeside High School, High School, NJ (2 programs on ChoirTrends)')
            && str_contains($message, 'December 2024 to May 2026');
    });
});

test('a director with no schools or programs still gets a request', function () {
    $user = User::factory()->withoutTwoFactor()->create();
    Http::fake(['api.anthropic.com/*' => Http::response(biographyToolResponse(['A short biography.']))]);

    expect(app(UserBiographyService::class)->generate($user))->toBe('<p>A short biography.</p>');

    Http::assertSent(fn (Request $request): bool => str_contains($request['messages'][0]['content'], '- none listed'));
});

test('keeps at most four non-empty paragraphs', function () {
    $html = app(UserBiographyService::class)->toHtml(['One', '  ', 'Two', 'Three', 'Four', 'Five']);

    expect($html)->toBe('<p>One</p><p>Two</p><p>Three</p><p>Four</p>');
});

test('continues a paused web search turn', function () {
    $user = User::factory()->withoutTwoFactor()->create();

    Http::fakeSequence('api.anthropic.com/*')
        ->push(['stop_reason' => 'pause_turn', 'content' => [['type' => 'text', 'text' => 'searching']]])
        ->push(biographyToolResponse(['Done.']));

    expect(app(UserBiographyService::class)->generate($user))->toBe('<p>Done.</p>');

    Http::assertSentCount(2);
});

test('throws when the AI refuses or returns no biography', function (array $response) {
    $user = User::factory()->withoutTwoFactor()->create();
    Http::fake(['api.anthropic.com/*' => Http::response($response)]);

    app(UserBiographyService::class)->generate($user);
})->with([
    'refusal' => [['stop_reason' => 'refusal', 'content' => []]],
    'no tool call' => [['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Hi']]]],
    'empty paragraphs' => [biographyToolResponse(['', '  '])],
])->throws(RuntimeException::class);

test('throws without an API key', function () {
    config(['services.anthropic.api_key' => '']);
    Http::fake();

    app(UserBiographyService::class)->generate(User::factory()->withoutTwoFactor()->create());

    Http::assertNothingSent();
})->throws(RuntimeException::class, 'ANTHROPIC_API_KEY');

test('the job leaves the finished biography in the cache and saves nothing', function () {
    $user = User::factory()->withoutTwoFactor()->create();
    Http::fake(['api.anthropic.com/*' => Http::response(biographyToolResponse(['Cached words.']))]);
    $key = GenerateUserBiography::previewCacheKey($user->id);

    (new GenerateUserBiography($user->id, $key))->handle(app(UserBiographyService::class));

    expect(Cache::get($key))->toBe(['status' => 'completed', 'content' => '<p>Cached words.</p>', 'model' => 'claude-sonnet-5-5'])
        ->and(UserBiography::count())->toBe(0);
});

test('a failed job records the failure in the cache', function () {
    $key = GenerateUserBiography::ownerCacheKey(5);

    (new GenerateUserBiography(5, $key))->failed(new RuntimeException('boom'));

    expect(Cache::get($key))->toBe(['status' => 'failed', 'error' => 'boom']);
});

test('requesting twice under the same key queues only one job', function () {
    Queue::fake();

    GenerateUserBiography::request(5, GenerateUserBiography::ownerCacheKey(5));
    GenerateUserBiography::request(5, GenerateUserBiography::ownerCacheKey(5));

    Queue::assertPushed(GenerateUserBiography::class, 1);
    expect(Cache::get(GenerateUserBiography::ownerCacheKey(5)))->toBe(['status' => 'pending']);
});
