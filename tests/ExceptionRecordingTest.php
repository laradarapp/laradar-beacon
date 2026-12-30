<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use Illuminate\View\ViewException;
use Laravel\SerializableClosure\SerializableClosure;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process as SymfonyProcess;

beforeEach(function (): void {
    useDatabase();
    $this->enableBeacon();
});

it('records an exception that nothing caught', function (): void {
    $base = $this->useApplicationFiles(['app/Orders.php' => "\nreturn fn () => throw new DomainException('Out of stock');"]);
    Route::get('/orders', require "{$base}/app/Orders.php");

    $this->get('/orders')->assertStatus(500);

    $exceptions = recordsOf($this->directory, 'exception');
    $types = specifiedTypes('exception');
    unset($types['user']);

    expect($exceptions)->toHaveCount(1)
        ->and($exceptions[0])->toMatchArray([
            'class' => 'DomainException',
            'message' => 'Out of stock',
            'file' => 'app/Orders.php',
            'line' => 3,
            'handled' => false,
        ])
        ->and(array_map(gettype(...), $exceptions[0]))->toBe($types)
        ->and(array_column(records($this->directory), 'type'))->toBe(['exception', 'log', 'request']);
});

it('knows whether the application handled it', function (Closure $handle, bool $handled): void {
    Route::get('/orders', $handle);

    $this->get('/orders');

    expect(array_column(recordsOf($this->directory, 'exception'), 'handled'))->toBe([$handled]);
})->with([
    'thrown' => [fn () => throw new LogicException, false],
    'report()' => [function (): string {
        report(new LogicException);

        return 'orders';
    }, true],
    'rescue()' => [fn () => rescue(fn () => throw new LogicException, 'orders'), true],
    'report_if()' => [function (): string {
        report_if(true, new LogicException);

        return 'orders';
    }, true],
    'the exception handler' => [function (): string {
        app(ExceptionHandler::class)->report(new LogicException);

        return 'orders';
    }, true],
]);

it('records an exception in global middleware as unhandled', function (): void {
    $this->app->make(Kernel::class)->pushMiddleware(ThrowingMiddleware::class);
    Route::get('/orders', fn () => 'orders');

    $this->get('/orders')->assertStatus(500);

    expect(array_column(recordsOf($this->directory, 'exception'), 'handled'))->toBe([false]);
});

it('records nothing that the application does not report', function (): void {
    Route::get('/orders', fn () => abort(404));
    Route::get('/silent', fn () => throw new DomainException);
    $this->app->make(ExceptionHandler::class)->ignore(DomainException::class);

    $this->get('/orders')->assertNotFound();
    $this->get('/silent')->assertStatus(500);

    expect(recordsOf($this->directory, 'exception'))->toBe([]);
});

it('leaves the log line of the application alone', function (): void {
    Route::get('/orders', fn () => throw new DomainException('Out of stock'));

    $this->get('/orders')->assertStatus(500);

    expect($this->logLines()[0])->toContain('ERROR: Out of stock {"exception":"[object] (DomainException');
});

it('records the signed-in user', function (): void {
    Route::get('/orders', function (): void {
        Auth::setUser((new User)->forceFill(['id' => 1207]));

        throw new DomainException;
    });

    $this->get('/orders')->assertStatus(500);

    expect(recordsOf($this->directory, 'exception')[0]['user'])->toBe('1207')
        ->and(array_map(gettype(...), recordsOf($this->directory, 'exception')[0]))->toBe(specifiedTypes('exception'));
});

it('tells failing queries on different lines apart', function (): void {
    $base = $this->useApplicationFiles(['app/Orders.php' => <<<'PHP'
        use Illuminate\Support\Facades\DB;

        return function () {
            rescue(fn () => DB::select('select * from missing where a = ?', ['marker']));
            rescue(fn () => DB::select('select * from missing where a = ?', ['marker']));
        };
        PHP]);
    Route::get('/orders', require "{$base}/app/Orders.php");

    $this->get('/orders')->assertOk();

    expect(array_map(
        fn (array $record): array => [$record['message'], $record['file'], $record['line']],
        recordsOf($this->directory, 'exception'),
    ))->toBe([
        ['SQLSTATE[HY000] select * from missing where a = ?', 'app/Orders.php', 5],
        ['SQLSTATE[HY000] select * from missing where a = ?', 'app/Orders.php', 6],
    ]);
});

it('tells failing queries in different views apart', function (): void {
    $query = '?>{{ DB::select("select * from missing") }}';
    $base = $this->useApplicationFiles([
        'views/orders.blade.php' => $query,
        'views/users.blade.php' => "?>\n\n{$query}",
        'views/page.blade.php' => "?>@include('users')",
    ]);
    config(['view.paths' => ["{$base}/views"], 'view.compiled' => "{$base}/views"]);
    Route::get('/{view}', fn (string $view) => view($view));

    foreach (['orders', 'users', 'page'] as $view) {
        $this->get("/{$view}")->assertStatus(500);
    }

    [$orders, $users, $page] = array_map(
        fn (array $record): array => [$record['class'], $record['file'], $record['line']],
        recordsOf($this->directory, 'exception'),
    );

    expect($orders[0])->toBe(ViewException::class)
        ->and($orders[1])->toMatch('~^views/\w+\.php$~')
        ->and($users[1])->toMatch('~^views/\w+\.php$~')->not->toBe($orders[1])
        ->and($page)->toBe($users);
});

it('does not take its own code for that of the application', function (): void {
    Http::preventStrayRequests();
    $base = $this->useApplicationFiles(['app/Orders.php' => "\nreturn fn () => Illuminate\\Support\\Facades\\Http::get('https://example.com/');"]);
    Route::get('/orders', require "{$base}/app/Orders.php");

    $this->get('/orders')->assertStatus(500);

    expect(recordsOf($this->directory, 'exception')[0])->toMatchArray(['file' => 'app/Orders.php', 'line' => 3]);
});

it('never writes an absolute path', function (): void {
    $base = $this->useApplicationFiles(['app/Orders.php' => <<<'PHP'
        return function () {
            report(new class('anonymous') extends DomainException {});
            (require __DIR__.'/../../outside.php')();
        };
        PHP]);
    file_put_contents("{$this->directory}/outside.php", '<?php return fn () => throw new LogicException;');
    Route::get('/orders', require "{$base}/app/Orders.php");

    $this->get('/orders')->assertStatus(500);

    expect(array_map(
        fn (array $record): array => [$record['class'], $record['file']],
        recordsOf($this->directory, 'exception'),
    ))->toBe([['DomainException@anonymous', 'app/Orders.php'], ['LogicException', 'outside.php']])
        ->and(spoolBytes($this->directory))->not->toContain($this->directory)->not->toContain(dirname(__DIR__));
});

it('never writes the path that was asked for', function (): void {
    $this->app->make(ExceptionHandler::class)->stopIgnoring(HttpException::class);
    Route::post('/reset/{token}', fn () => 'reset');
    Route::post('/{page}', fn () => 'page')->where('page', 'marker');

    $this->get('/nope/marker')->assertNotFound();
    $this->get('/marker-too')->assertNotFound();
    $this->get('/reset/marker')->assertStatus(405);
    $this->get('/marker')->assertStatus(405);

    expect(array_column(recordsOf($this->directory, 'exception'), 'message'))->toBe([
        'The route [redacted] could not be found.',
        'The route [redacted] could not be found.',
        'The GET method is not supported for route [redacted]. Supported methods: POST.',
        'The GET method is not supported for route [redacted]. Supported methods: POST.',
    ])
        ->and(array_column(recordsOf($this->directory, 'log'), 'message'))->toHaveCount(4)
        ->and(spoolBytes($this->directory))->not->toContain('marker');
});

it('never writes the source code of a cached route', function (): void {
    $cached = fn (Closure $action): Closure => unserialize(serialize(SerializableClosure::unsigned($action)))->getClosure();
    $base = $this->useApplicationFiles(['app/Orders.php' => "\nreturn fn () => throw new DomainException('Out of stock');"]);
    Route::get('/thrown', $cached(function (): void {
        $unused = 'marker';

        throw new DomainException;
    }));
    Route::get('/query', $cached(fn () => DB::select("select 'x' from missing") ?: 'marker'));
    Route::get('/called', $cached(fn () => (require "{$base}/app/Orders.php")() ?: 'marker'));

    foreach (['/thrown', '/query', '/called'] as $uri) {
        $this->get($uri)->assertStatus(500);
    }

    // The next frame outside vendor/ is this test, where an application has its entry script.
    expect(array_column(recordsOf($this->directory, 'exception'), 'file'))
        ->toBe(['ExceptionRecordingTest.php', 'ExceptionRecordingTest.php', 'app/Orders.php'])
        ->and(spoolBytes($this->directory))->not->toContain('marker');
});

it('never writes source code that a message quotes', function (): void {
    Route::get('/orders', unserialize(serialize(SerializableClosure::unsigned(function (): string {
        $unused = 'marker  marker';

        try {
            (function (int $id): void {})('x');
        } catch (TypeError $error) {
            report($error);
            Log::error($error->getMessage(), [
                'text' => "Failed: {$error->getMessage()}",
                'json' => json_encode([$error->getMessage()]),
                'trace' => $error->getTraceAsString(),
                'exception' => $error,
            ]);
            Log::error((string) $error);
        }

        return 'orders';
    })))->getClosure());

    $this->get('/orders')->assertOk();

    expect(recordsOf($this->directory, 'exception')[0]['message'])->toEndWith('laravel-serializable-closure:')
        ->and(recordsOf($this->directory, 'log'))->toHaveCount(3)
        ->and(recordsOf($this->directory, 'log')[1]['context']['trace'])->toEndWith('laravel-serializable-closure:')
        ->and(spoolBytes($this->directory))->not->toContain('marker')->not->toContain('unused');
});

it('never writes the source code of a deprecated line', function (): void {
    $output = endFatally($this->directory, '/deprecated', environment: ['LOG_DEPRECATIONS_CHANNEL' => 'single']);
    rename("{$this->directory}/application/storage/laradar", "{$this->directory}/spool");

    expect($output)->toBe('deprecated')
        ->and(array_column(recordsOf($this->directory, 'log'), 'message'))->toBe(['Old. in laravel-serializable-closure:'])
        ->and(spoolBytes($this->directory))->not->toContain('marker');
});

it('never writes a bound value or the url of a failed call', function (): void {
    Http::fake(['*' => Http::failedConnection()]);
    Route::get('/orders', function (): void {
        try {
            DB::select('select * from missing where a = ?', ['marker']);
        } catch (Throwable $exception) {
            report($exception);
            report(new DomainException("Import: {$exception->getMessage()}"));
            report(new DomainException('marker', previous: $exception));
        }

        try {
            DB::select('select ? as "a", ? as "b"', [['marker'], "marker) \n marker"]);
        } catch (Throwable $exception) {
            report($exception);
            report(new RuntimeException("Import: {$exception->getMessage()}"));
        }

        try {
            Http::get('https://marker:marker@example.com/marker?token=marker');
        } catch (ConnectionException $exception) {
            expect($exception->getMessage())->toContain('/marker?token=marker');
            report(new RuntimeException("Import: {$exception->getMessage()}"));

            throw $exception;
        }
    });

    $this->get('/orders')->assertStatus(500);

    expect(recordsOf($this->directory, 'exception'))->toHaveCount(7)
        ->and(spoolBytes($this->directory))->not->toContain('marker');
});

final class ThrowingMiddleware
{
    public function handle(): never
    {
        throw new LogicException('Before any route.');
    }
}

it('never writes the command line or the output of a process', function (Closure $run, string $message): void {
    Route::get('/orders', function () use ($run): void {
        try {
            $run();
        } catch (Throwable $exception) {
            expect($exception->getMessage())->toContain('MARK');
            Log::error($exception->getMessage(), [
                'exception' => $exception,
                'text' => $exception->getMessage(),
                'json' => json_encode(['message' => $exception->getMessage()]),
                'trace' => (string) $exception,
            ]);
            Log::error("It failed: {$exception->getMessage()}");

            throw $exception;
        }
    });

    $this->get('/orders')->assertStatus(500);

    $logs = recordsOf($this->directory, 'log');

    expect(array_column(recordsOf($this->directory, 'exception'), 'message'))->toBe([$message])
        ->and($logs)->toHaveCount(3)
        ->and($logs[0]['message'])->toBe($message)
        ->and($logs[0]['context']['exception']['message'])->toBe($message)
        ->and($logs[1]['message'])->toStartWith('It failed: '.strtok($message, '.'))
        ->and($logs[2]['message'])->toBe($message)
        ->and(spoolBytes($this->directory))->not->toContain('MARK');
})->with([
    'failed' => [fn () => Process::run('sh -c "echo MARKOUT; echo MARKERR >&2; exit 3" --password=MARKPROC')->throw(), 'The command "sh" failed. Exit Code: 3'],
    'failed as a list' => [fn () => Process::run(['false', '--password=MARKPROC'])->throw(), 'The command "false" failed. Exit Code: 1'],
    'out of time' => [fn () => Process::timeout(1)->run('TOKEN=MARKVAR sleep 5; echo MARKPROC'), 'The process "sleep" exceeded the timeout of 1 seconds.'],
    'failed in Symfony' => [fn () => (new SymfonyProcess(['false', '--password=MARKPROC']))->mustRun(), 'The command "false" failed. Exit Code: 1'],
    'out of time in Symfony' => [fn () => (new SymfonyProcess(['sh', '-c', 'sleep 5; echo MARKPROC'], timeout: 0.1))->run(), 'The process "sh" exceeded the timeout of 0.1 seconds.'],
]);
