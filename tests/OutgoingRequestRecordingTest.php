<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    $this->enableBeacon();
});

it('never writes the body of a response that failed without laravel', function (): void {
    Route::get('/orders', function (): void {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(401, body: '{"access_token":"marker"}')]))]);

        try {
            $client->get('https://example.com/');
        } catch (ClientException $exception) {
            expect($exception->getMessage())->toContain('marker');
            Log::error($exception->getMessage(), [
                'exception' => $exception,
                'text' => $exception->getMessage(),
                'json' => json_encode([$exception->getMessage()]),
                'trace' => (string) $exception,
            ]);

            throw $exception;
        }
    });

    $this->get('/orders')->assertStatus(500);

    $message = 'Client error: `GET https://example.com/[redacted] resulted in a `401 Unauthorized` response:';

    expect(array_column(recordsOf($this->directory, 'exception'), 'message'))->toBe([$message])
        ->and(array_column(recordsOf($this->directory, 'log'), 'message'))->toBe([$message, $message])
        ->and(recordsOf($this->directory, 'log')[0]['context']['exception']['message'])->toBe($message)
        ->and(spoolBytes($this->directory))->not->toContain('marker');
});

it('never writes the body of a failed response', function (int|false $truncateAt): void {
    Http::fake(['*' => Http::response(['access_token' => 'marker'], 401, ['X-Header' => 'marker'])]);
    RequestException::$truncateAt = $truncateAt;
    Route::get('/orders', function (): void {
        try {
            Http::get('https://example.com/')->throw();
        } catch (RequestException $exception) {
            Log::error('Failed', ['exception' => $exception, 'text' => $exception->getMessage(), 'trace' => (string) $exception]);
            Log::error("Import: {$exception->getMessage()}");
            report(new RuntimeException("Import: {$exception->getMessage()}", previous: $exception));

            throw $exception;
        }
    });

    try {
        $this->get('/orders')->assertStatus(500);
    } finally {
        RequestException::truncate();
    }

    expect(array_column(recordsOf($this->directory, 'exception'), 'message'))
        ->toBe(['Import: HTTP request returned status code 401:', 'HTTP request returned status code 401:'])
        ->and(array_column(recordsOf($this->directory, 'log'), 'message'))->toBe([
            'Failed',
            'Import: HTTP request returned status code 401:',
            'Import: HTTP request returned status code 401:',
            'HTTP request returned status code 401:',
        ])
        ->and(recordsOf($this->directory, 'log')[0]['context']['exception']['message'])->toBe('HTTP request returned status code 401:')
        ->and(spoolBytes($this->directory))->not->toContain('marker');
})->with(['truncated' => 120, 'whole' => false]);

it('records the host and status of an outgoing request', function (): void {
    Http::fake(['stock.example.com:8443/*' => function (): PromiseInterface {
        usleep(20_000);

        return Http::response('out of stock', 404);
    }]);
    Route::get('/stock', fn () => Http::get('https://stock.example.com:8443/items/7')->body());

    $before = (int) (microtime(true) * 1_000_000);
    $this->get('/stock')->assertOk()->assertSee('out of stock');
    $after = (int) (microtime(true) * 1_000_000);

    $calls = recordsOf($this->directory, 'outgoing_request');

    expect($calls)->toHaveCount(1)
        ->and($calls[0])->toMatchArray(['host' => 'stock.example.com', 'status' => 404])
        ->and(array_map(gettype(...), $calls[0]))->toBe(specifiedTypes('outgoing_request'))
        ->and($calls[0]['duration'])->toBeGreaterThanOrEqual(20_000)
        ->and($calls[0]['timestamp'])->toBeGreaterThanOrEqual($before - 1000)
        ->and($calls[0]['timestamp'] + $calls[0]['duration'])->toBeLessThanOrEqual($after);
});

it('records every hop, attempt and pooled request', function (Closure $fake, Closure $call, array $expected): void {
    Http::fake($fake());
    Route::get('/call', fn () => $call());

    $this->get('/call')->assertOk();

    expect(array_map(
        fn (array $record): array => [$record['host'], $record['status']],
        recordsOf($this->directory, 'outgoing_request'),
    ))->toBe($expected);
})->with([
    'a redirect to another host' => [
        fn () => [
            'old.example.com/*' => Http::response('', 302, ['Location' => 'https://new.example.com/']),
            'new.example.com/*' => Http::response('new'),
        ],
        fn () => Http::get('https://old.example.com/')->body(),
        [['old.example.com', 302], ['new.example.com', 200]],
    ],
    'retries' => [
        fn () => ['*' => Http::sequence()->pushStatus(500)->pushStatus(503)->push('done')],
        fn () => Http::retry(3)->get('https://busy.example.com/')->body(),
        [['busy.example.com', 500], ['busy.example.com', 503], ['busy.example.com', 200]],
    ],
    'a pool' => [
        fn () => ['a.example.com/*' => Http::response('a'), 'b.example.com/*' => Http::response('b', 201)],
        fn () => count(Http::pool(fn (Pool $pool) => [$pool->get('https://a.example.com/'), $pool->get('https://b.example.com/')])),
        [['a.example.com', 200], ['b.example.com', 201]],
    ],
]);

it('records a call without a response', function (): void {
    Http::fake(['*' => Http::failedConnection()]);
    Route::get('/call', fn () => rescue(fn () => Http::get('https://down.example.com/'), 'down', report: false));

    $this->get('/call')->assertOk()->assertSee('down');

    expect(recordsOf($this->directory, 'outgoing_request')[0])->toMatchArray(['host' => 'down.example.com', 'status' => 0]);
});

it('records the status of a response that failed on its way', function (): void {
    $response = new Response(502);
    Http::fake(['*' => fn ($request) => Create::rejectionFor(class_exists(ResponseException::class)
        ? new ResponseException('broken', $request->toPsrRequest(), $response)
        : new GuzzleRequestException('broken', $request->toPsrRequest(), $response))]);
    Route::get('/call', fn () => rescue(fn () => Http::get('https://broken.example.com/'), 'down', report: false));

    $this->get('/call')->assertOk();

    expect(recordsOf($this->directory, 'outgoing_request')[0])->toMatchArray(['status' => 502]);
});

it('records a real connection that is refused', function (): void {
    Route::get('/call', fn () => rescue(fn () => Http::get('http://marker:marker@127.0.0.1:9/marker?marker'), 'down', report: false));

    $this->get('/call')->assertOk()->assertSee('down');

    expect(recordsOf($this->directory, 'outgoing_request')[0])->toMatchArray(['host' => '127.0.0.1', 'status' => 0])
        ->and(spoolBytes($this->directory))->not->toContain('marker');
});

it('never writes the rest of a url', function (): void {
    Http::fake();
    Route::get('/call', fn () => Http::withToken('marker')->post('https://marker:marker@example.com/marker?token=marker#marker', ['marker' => 'marker'])->body());

    $this->get('/call')->assertOk();

    expect(recordsOf($this->directory, 'outgoing_request'))->toHaveCount(1)
        ->and(spoolBytes($this->directory))->not->toContain('marker');
});

it('gives the application the same result as without the package', function (Closure $fake, Closure $call): void {
    $outcome = function () use ($fake, $call): array {
        Http::fake($fake());

        try {
            return [$call()->status(), $call()->body()];
        } catch (ConnectionException|RequestException $exception) {
            return [$exception::class, $exception->getMessage()];
        }
    };
    Route::get('/call', fn () => $outcome());

    $recorded = $this->get('/call')->json();
    $calls = count(recordsOf($this->directory, 'outgoing_request'));

    $this->refreshApplication();
    Route::get('/call', fn () => $outcome());

    expect($calls)->toBeGreaterThan(0)
        ->and($recorded)->toBe($this->get('/call')->json())
        ->and(recordsOf($this->directory, 'outgoing_request'))->toHaveCount($calls);
})->with([
    'success' => [fn () => ['*' => Http::response('fine')], fn () => Http::get('https://example.com/a')],
    'thrown status' => [fn () => ['*' => Http::response('broken', 500)], fn () => Http::throw()->get('https://example.com/a')],
    'failed connection' => [fn () => ['*' => Http::failedConnection()], fn () => Http::get('https://example.com/a')],
    'asynchronous' => [fn () => ['*' => Http::response('fine')], fn () => Http::async()->get('https://example.com/a')->wait()],
]);
