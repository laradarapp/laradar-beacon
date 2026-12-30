<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    useDatabase();
    $this->enableBeacon();
});

it('records a log line and the request that wrote it', function (): void {
    Route::get('/items/{item}', function (): string {
        Log::warning('Payment for Zoë delayed', ['customer' => 'Zoë', 'payment' => ['card_number' => 'marker', 'amount' => 129.5]]);
        Log::info('Stock checked');

        return 'item';
    });

    $this->get('/items/7')->assertOk();

    $logs = recordsOf($this->directory, 'log');

    expect($logs)->toHaveCount(2)
        ->and($logs[0])->toMatchArray([
            'level' => 'warning',
            'message' => 'Payment for Zoë delayed',
            'context' => ['customer' => 'Zoë', 'payment' => ['card_number' => '[redacted]', 'amount' => 129.5]],
            'execution_type' => 'request',
            'execution_name' => 'GET /items/{item}',
        ])
        ->and($logs[1]['context'])->toBe([])
        ->and(array_keys($logs[0]))->toBe(array_keys(specifiedTypes('log')))
        ->and(spoolBytes($this->directory))
        ->toContain('"message":"Stock checked","context":{},')
        ->not->toContain('marker');
});

it('records from the configured level on', function (mixed $minimum, array $recorded): void {
    $this->restartBeacon(['log_level' => $minimum]);
    Route::get('/hello', function (): string {
        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
            Log::log($level, 'A line.');
        }

        return 'hello';
    });

    $this->get('/hello')->assertOk();

    expect(array_column(recordsOf($this->directory, 'log'), 'level'))->toBe($recorded);
})->with([
    ['Error', ['error', 'critical', 'alert', 'emergency']],
    ['emergency', ['emergency']],
    ['unknown', ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency']],
    [null, ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency']],
]);

it('knows a level in capitals', function (): void {
    $this->restartBeacon(['log_level' => 'error']);
    Route::get('/hello', function (): string {
        event(new MessageLogged('WARNING', 'Below.'));
        event(new MessageLogged('ERROR', 'At the level.'));

        return 'hello';
    });

    $this->get('/hello')->assertOk();

    expect(array_column(recordsOf($this->directory, 'log'), 'level'))->toBe(['ERROR']);
});

it('has no name for a request without a route yet', function (): void {
    $this->app->make(Kernel::class)->pushMiddleware(LoggingMiddleware::class);
    Route::get('/hello', fn () => 'hello');

    $this->get('/hello')->assertOk();

    expect(array_column(recordsOf($this->directory, 'log'), 'execution_name'))->toBe(['']);
});

it('always writes the context as an object', function (array $context, string $json): void {
    Route::get('/hello', fn () => Log::info('A line.', $context) ?? 'hello');

    $this->get('/hello')->assertOk();

    expect(recordsOf($this->directory, 'log'))->toHaveCount(1)
        ->and(spoolBytes($this->directory))->toContain("\"context\":{$json},\"execution_type\"");
})->with([
    'empty' => [[], '{}'],
    'a list' => [['a', 'b'], '{"0":"a","1":"b"}'],
    'not a number' => [['ratio' => NAN, 'limits' => [INF, -INF]], '{"ratio":"NAN","limits":["INF","-INF"]}'],
    'invalid bytes' => [["k\xB1" => "v\xB1"], '{"k?":"v?"}'],
    'as large as it may be' => [['text' => str_repeat('x', 65_536 - 11)], '{"text":"'.str_repeat('x', 65_536 - 11).'"}'],
    'too large' => [['text' => str_repeat('x', 65_536 - 10)], '{"_laradar":"context too large","bytes":65537}'],
]);

it('takes a context of any size without harm to the request', function (): void {
    $output = endFatally($this->directory, '/large-context', memoryLimit: '80M');
    rename("{$this->directory}/application/storage/laradar", "{$this->directory}/spool");

    expect($output)->toBe('imported')
        ->and(array_column(records($this->directory), 'type'))->toBe(['log', 'request'])
        ->and(records($this->directory)[0]['context'])->toMatchArray(['_laradar' => 'context too large'])
        ->and(records($this->directory)[0]['context']['bytes'])->toBeGreaterThan(65_536);
});

it('does not count the value of a secret key', function (mixed $secret): void {
    Route::get('/hello', fn () => Log::info('A line.', ['password' => $secret, 'nested' => ['password' => $secret]]) ?? 'hello');

    $this->get('/hello')->assertOk();

    expect(recordsOf($this->directory, 'log')[0]['context'])->toBe(['password' => '[redacted]', 'nested' => ['password' => '[redacted]']]);
})->with([
    'text' => [str_repeat('x', 70_000)],
    'an array' => [array_fill(0, 40_000, 'x')],
]);

it('records a context as it was when the line was logged', function (): void {
    Route::get('/hello', function (): string {
        $status = 'new';
        $items = ['a'];
        Log::info('Order', ['status' => &$status, 'items' => &$items, 'token' => &$status]);
        $status = 'paid';
        $items[] = 'b';

        return 'hello';
    });

    $this->get('/hello')->assertOk();

    expect(recordsOf($this->directory, 'log')[0]['context'])->toBe(['status' => 'new', 'items' => ['a'], 'token' => '[redacted]']);
});

it('spends little on a large context', function (Closure $context): void {
    $context = $context();
    $added = [];
    Route::get('/hello', function () use ($context, &$added): string {
        memory_reset_peak_usage();
        $memory = memory_get_usage();
        $startedAt = hrtime(true);
        event(new MessageLogged('info', 'Imported', $context));
        $added = [(hrtime(true) - $startedAt) / 1e6, (memory_get_peak_usage() - $memory) / 1024 ** 2];

        return 'hello';
    });

    $this->get('/hello')->assertOk();

    expect(recordsOf($this->directory, 'log')[0]['context'])->toMatchArray(['_laradar' => 'context too large'])
        ->and($added[0])->toBeLessThan(100)
        ->and($added[1])->toBeLessThan(5);
})->with([
    'many rows' => [fn (): array => ['rows' => array_map(fn (int $id): array => ['id' => $id, 'name' => 'x'], range(1, 200_000))]],
    'long text' => [fn (): array => ['text' => str_repeat('x', 10 * 1024 ** 2)]],
    'a long key' => [fn (): array => [str_repeat('https://example.com/x ', 500_000) => 1]],
    'many control characters' => [fn (): array => ['text' => str_repeat("\x01", 65_000)]],
    'many exceptions' => [fn (): array => array_map(fn (): Throwable => new DomainException(str_repeat('x', 5000)), range(1, 1000))],
]);

it('cuts a very long message', function (): void {
    Route::get('/hello', fn () => Log::info(str_repeat('é', 5000)) ?? 'hello');

    $this->get('/hello')->assertOk();

    expect(recordsOf($this->directory, 'log')[0]['message'])->toBe(str_repeat('é', 4096));
});

it('does not record what the package logs itself', function (): void {
    mkdir("{$this->directory}/spool");
    touch("{$this->directory}/spool/batches");
    Route::get('/hello', fn () => 'hello');

    $this->get('/hello')->assertOk();

    expect($this->logLines())->toHaveCount(1)
        ->and(recordsOf($this->directory, 'log'))->toBe([]);
});

it('never writes a bound value of a query error', function (): void {
    Route::get('/orders', function (): string {
        $failures = [
            fn () => DB::select('select * from missing where a = ?', ['marker']),
            fn () => DB::select('select ? as "a", ? as "b"', [['marker'], "marker) \n marker"]),
        ];

        foreach ($failures as $failure) {
            try {
                $failure();
            } catch (Throwable $exception) {
                report($exception);
                Log::error("Import: {$exception->getMessage()}");
                Log::error('Import failed', ['error' => $exception->getMessage(), 'nested' => ['cause' => $exception]]);
                Log::error($exception->getMessage(), ['wrapped' => new RuntimeException($exception->getMessage(), previous: $exception)]);
                Log::error((string) $exception);
            }
        }

        Log::error("SQLSTATE[23505]: Unique violation: 7 ERROR\nDETAIL:  Key (email)=(marker) already exists.");

        return 'orders';
    });

    $this->get('/orders')->assertOk();

    $logs = recordsOf($this->directory, 'log');

    expect($logs)->toHaveCount(11)
        ->and(array_column(array_slice($logs, 0, 4), 'message'))->toBe([
            'SQLSTATE[HY000] select * from missing where a = ?',
            'Import: SQLSTATE[HY000]',
            'SQLSTATE[HY000] select * from missing where a = ?',
            'SQLSTATE[HY000] select * from missing where a = ?',
        ])
        ->and($logs[2]['context']['nested']['cause']['message'])->toBe('SQLSTATE[HY000] select * from missing where a = ?')
        ->and(spoolBytes($this->directory))->not->toContain('marker');
});

it('never writes a value from the text of a driver', function (): void {
    Route::get('/orders', function (): string {
        foreach (["ERROR: duplicate key value\nDETAIL: Key (email)=(marker) already exists.", "Duplicate entry 'marker' for key 'email'"] as $text) {
            Log::error($text, ['error' => $text, 'json' => json_encode([$text])]);
            report(new DomainException($text));
        }

        return 'orders';
    });

    $this->get('/orders')->assertOk();

    expect(recordsOf($this->directory, 'log'))->toHaveCount(4)
        ->and(recordsOf($this->directory, 'exception'))->toHaveCount(2)
        ->and(spoolBytes($this->directory))->not->toContain('marker');
});

it('finds a query error beside many rows, and never writes its values', function (Closure $context, string $message): void {
    Route::get('/orders', function () use ($context): string {
        try {
            DB::select('select * from missing where a = ?', ['marker']);
        } catch (Throwable $exception) {
            Log::error($exception->getMessage(), $context($exception));
        }

        return 'orders';
    });

    $this->get('/orders')->assertOk();

    expect(recordsOf($this->directory, 'log')[0]['message'])->toBe($message)
        ->and(spoolBytes($this->directory))->not->toContain('marker');
})->with([
    'after them' => [
        fn (Throwable $error): array => ['rows' => array_fill(0, 20_000, ['id' => 7]), 'exception' => $error],
        'SQLSTATE[HY000] select * from missing where a = ?',
    ],
    'below them' => [
        fn (Throwable $error): array => ['rows' => [...array_fill(0, 20_000, ['id' => 7]), ['exception' => $error]]],
        'SQLSTATE[HY000]',
    ],
]);

it('never writes the path of the application', function (): void {
    $base = $this->useApplicationFiles([
        'app/Orders.php' => 'return fn () => throw new DomainException("Failed in ".__FILE__);',
        'resources/views/order.blade.php' => '?>{{ $order }}',
    ]);
    config(['view.paths' => ["{$base}/resources/views"], 'view.compiled' => $base]);
    Route::get('/orders', function () use ($base): string {
        foreach ([require "{$base}/app/Orders.php", fn () => view('order')->render()] as $failure) {
            try {
                $failure();
            } catch (Throwable $exception) {
                report($exception);
                Log::error($exception->getTraceAsString(), ['trace' => $exception->getTraceAsString(), "{$base}/key" => $base]);
                Log::error('As JSON: '.json_encode(['file' => $exception->getFile(), 'trace' => (string) $exception]));
            }
        }

        return 'orders';
    });

    $this->get('/orders')->assertOk();

    expect(array_column(recordsOf($this->directory, 'exception'), 'message'))->toBe([
        'Failed in app/Orders.php',
        'Undefined variable $order (View: resources/views/order.blade.php)',
    ])
        ->and(recordsOf($this->directory, 'log'))->toHaveCount(6)
        ->and(spoolBytes($this->directory))->not->toContain(basename($this->directory));
});

it('keeps a route that starts like the path of the application', function (): void {
    $spool = $this->directory;
    Route::get('/app/users/{user}', function (): string {
        $this->app->setBasePath('/app');
        Log::info('Failed in /app/Orders.php');

        return 'user';
    });

    $this->get('/app/users/7')->assertOk();

    expect(recordsOf($spool, 'request')[0]['path'])->toBe('/app/users/{user}')
        ->and(recordsOf($spool, 'log')[0])->toMatchArray([
            'message' => 'Failed in Orders.php',
            'execution_name' => 'GET /app/users/{user}',
        ]);
});

it('gives each request its own name', function (): void {
    Route::get('/first', fn () => Log::info('One.') ?? Log::info('Two.') ?? 'first');
    Route::get('/second', fn () => Log::info('Three.') ?? 'second');

    $this->get('/first')->assertOk();
    $this->get('/second')->assertOk();

    expect(array_column(recordsOf($this->directory, 'log'), 'execution_name'))->toBe(['GET /first', 'GET /first', 'GET /second']);
});

it('never writes the url of a failed call', function (): void {
    Http::fake(['*' => Http::failedConnection()]);
    Route::get('/orders', function (): string {
        try {
            Http::get('https://marker:marker@example.com/marker?token=marker');
        } catch (ConnectionException $exception) {
            report($exception);
            Log::error("Call: {$exception->getMessage()}", ['exception' => $exception, 'text' => $exception->getMessage(), 'json' => json_encode(['message' => $exception->getMessage()])]);
        }

        return 'orders';
    });

    $this->get('/orders')->assertOk();

    expect(recordsOf($this->directory, 'log'))->toHaveCount(2)
        ->and(spoolBytes($this->directory))->not->toContain('marker');
});

final class LoggingMiddleware
{
    public function handle(mixed $request, Closure $next): mixed
    {
        Log::info('Before any route.');

        return $next($request);
    }
}
