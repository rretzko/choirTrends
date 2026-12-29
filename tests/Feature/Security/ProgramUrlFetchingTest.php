<?php

declare(strict_types=1);

use App\Jobs\ProcessProgram;
use App\Models\User;
use App\Services\ClaudeAnalysisService;
use App\Services\ProgramContentExtractor;
use App\Services\PublicUrlFetcher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

use function Pest\Laravel\mock;

/**
 * Host names resolve to fixed addresses so the tests never use real DNS.
 *
 * @param  array<string, list<string>>  $hosts
 */
function fakeDns(array $hosts): void
{
    mock(PublicUrlFetcher::class)
        ->makePartial()
        ->shouldReceive('resolveHost')
        ->andReturnUsing(fn (string $host): array => $hosts[$host] ?? []);
}

test('internal and non-web addresses are refused before any request is sent', function (string $url) {
    Http::fake();
    fakeDns([
        'localhost' => ['127.0.0.1'],
        'internal.example' => ['10.0.0.5'],
        'sneaky.example' => ['203.0.113.10', '192.168.1.1'],
        'cgnat.example' => ['100.64.1.1'],
    ]);

    expect(fn () => app(PublicUrlFetcher::class)->get($url))->toThrow(RuntimeException::class);

    Http::assertNothingSent();
})->with([
    'loopback name' => 'http://localhost/',
    'loopback ip' => 'http://127.0.0.1/',
    'lambda runtime api' => 'http://127.0.0.1:9001/2018-06-01/runtime/invocation/next',
    'cloud metadata' => 'http://169.254.169.254/latest/meta-data/',
    'private network ip' => 'http://10.1.2.3/',
    'private network name' => 'http://internal.example/',
    'one private address among several' => 'http://sneaky.example/',
    'carrier-grade nat' => 'http://cgnat.example/',
    'unspecified address' => 'http://0.0.0.0/',
    'ipv6 loopback' => 'http://[::1]/',
    'unknown host' => 'http://does-not-resolve.example/',
    'non-standard port' => 'http://203.0.113.10:8080/',
    'https on port 80' => 'https://203.0.113.10:80/',
    'file scheme' => 'file:///etc/passwd',
    'ftp scheme' => 'ftp://203.0.113.10/program.txt',
    'gopher scheme' => 'gopher://203.0.113.10/',
    'credentials in address' => 'http://user:pass@203.0.113.10/',
]);

test('a public web page is fetched and pinned to the checked address', function () {
    fakeDns(['school.example' => ['203.0.113.10']]);
    Http::fake(['school.example/*' => Http::response('<p>Spring Concert</p>')]);

    $response = app(PublicUrlFetcher::class)->get('https://school.example/concert');

    expect($response->body())->toBe('<p>Spring Concert</p>');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://school.example/concert');
});

test('redirects to public pages are followed', function () {
    fakeDns(['school.example' => ['203.0.113.10'], 'cdn.example' => ['203.0.113.20']]);
    Http::fake([
        'school.example/old' => Http::response('', 301, ['Location' => '/new']),
        'school.example/new' => Http::response('', 302, ['Location' => 'https://cdn.example/program']),
        'cdn.example/program' => Http::response('Program text'),
    ]);

    expect(app(PublicUrlFetcher::class)->get('https://school.example/old')->body())->toBe('Program text');
});

test('a redirect to an internal address is refused', function (string $location) {
    fakeDns(['school.example' => ['203.0.113.10'], 'internal.example' => ['10.0.0.5']]);
    Http::fake(['school.example/*' => Http::response('', 302, ['Location' => $location])]);

    expect(fn () => app(PublicUrlFetcher::class)->get('https://school.example/go'))->toThrow(RuntimeException::class);

    Http::assertSentCount(1);
})->with([
    'metadata' => 'http://169.254.169.254/latest/meta-data/',
    'private host' => 'http://internal.example/',
    'file' => 'file:///etc/passwd',
]);

test('endless redirects stop', function () {
    fakeDns(['school.example' => ['203.0.113.10']]);
    Http::fake(['school.example/*' => Http::response('', 302, ['Location' => '/loop'])]);

    expect(fn () => app(PublicUrlFetcher::class)->get('https://school.example/loop'))
        ->toThrow(RuntimeException::class, 'Too many redirects.');
});

test('the extractor skips refused addresses and does not pass their errors on', function () {
    fakeDns(['school.example' => ['203.0.113.10']]);
    Http::fake(['school.example/*' => Http::response('<h1>Winter Concert</h1>')]);

    $content = app(ProgramContentExtractor::class)->extract(
        null,
        "http://169.254.169.254/latest/meta-data/\nhttps://school.example/program",
    );

    expect($content)
        ->toContain('Winter Concert')
        ->not->toContain('169.254.169.254')
        ->not->toContain('Failed to fetch');
});

test('the extractor fails when every address is refused', function () {
    Http::fake();
    fakeDns([]);

    expect(fn () => app(ProgramContentExtractor::class)->extract(null, "http://127.0.0.1:9001/\nhttp://10.0.0.1/"))
        ->toThrow(Exception::class, 'Failed to fetch content from any of the provided URLs');

    Http::assertNothingSent();
});

test('the raw text of a fetched page is not kept for the status endpoint', function () {
    Mail::fake();
    fakeDns(['school.example' => ['203.0.113.10']]);
    Http::fake(['school.example/*' => Http::response('Secret page text')]);

    mock(ClaudeAnalysisService::class)
        ->shouldReceive('analyzeProgram')
        ->andReturn(['event_name' => 'Spring Concert']);

    $user = User::factory()->create();

    app()->call([new ProcessProgram($user->id, '', 'https://school.example/program'), 'handle']);

    $this->actingAs($user)
        ->getJson(route('addProgram.status'))
        ->assertOk()
        ->assertJsonPath('status', 'completed')
        ->assertJsonPath('data.event_name', 'Spring Concert')
        ->assertJsonMissingPath('content')
        ->assertDontSee('Secret page text');
});
