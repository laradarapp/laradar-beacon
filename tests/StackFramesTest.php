<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\View\ViewException;
use Laradar\Beacon\FaultLog;
use Laradar\Beacon\StackFrames;
use Laradar\Beacon\Tests\Fakes;

/** The frames of an exception, as they are recorded. */
function framesOf(Throwable $exception): array
{
    return json_decode(StackFrames::of($exception), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * An exception from this place with this trace, whatever PHP itself knows.
 *
 * @param  list<array<string, mixed>>  $trace
 */
function exceptionWith(string $file, int $line, array $trace, string $class = Exception::class): Throwable
{
    $exception = new $class;

    foreach (['file' => $file, 'line' => $line, 'trace' => $trace] as $property => $value) {
        (new ReflectionProperty(Exception::class, $property))->setValue($exception, $value);
    }

    return $exception;
}

it('puts each place with the function that contains it', function (): void {
    $base = $this->useApplicationFiles(['app/Orders.php' => <<<'PHP'
        final class FrameOrders
        {
            public function place(): void
            {
                array_map(function (int $id): void {
                    check_stock($id);
                }, [7]);
            }
        }

        function check_stock(int $id): void
        {
            throw new DomainException('Out of stock');
        }

        return fn () => (new FrameOrders)->place();
        PHP]);

    try {
        (require "{$base}/app/Orders.php")();
    } catch (DomainException $exception) {
        $frames = framesOf($exception);
    }

    expect(array_slice($frames, 0, 5))->toBe([
        ['file' => 'app/Orders.php', 'line' => 14, 'class' => '', 'function' => 'check_stock'],
        ['file' => 'app/Orders.php', 'line' => 7, 'class' => 'FrameOrders', 'function' => '{closure}'],
        // PHP itself called the closure.
        ['file' => '', 'line' => 0, 'class' => '', 'function' => 'array_map'],
        ['file' => 'app/Orders.php', 'line' => 6, 'class' => 'FrameOrders', 'function' => 'place'],
        ['file' => 'app/Orders.php', 'line' => 17, 'class' => $frames[4]['class'], 'function' => '{closure}'],
    ])
        ->and(end($frames))->toMatchArray(['class' => '', 'function' => '']);
});

it('never writes the arguments of a function', function (): void {
    $base = consoleApplication($this->directory);
    file_put_contents("{$base}/throw.php", <<<'PHP'
        <?php

        // The arguments are then in the trace.
        ini_set('zend.exception_ignore_args', '0');

        function pay(string $card, object $customer): void
        {
            $local = 'marker';

            throw new DomainException('Refused');
        }

        try {
            pay('marker', (object) ['name' => 'marker']);
        } catch (DomainException $exception) {
            echo json_encode($exception->getTrace()[0]['args'] ?? 'none'), "\n";

            throw $exception;
        }
        PHP);

    $process = console($base, ['orders:pay'], ['PAY_WITH' => "{$base}/throw.php"])->run();

    expect($process->output())->toContain('["marker",{"name":"marker"}]')
        ->and(recordsOf($this->directory, 'exception')[0]['frames'][0])->toBe(['file' => 'throw.php', 'line' => 10, 'class' => '', 'function' => 'pay'])
        ->and(spoolBytes($this->directory))->not->toContain('marker')->not->toContain($base);
});

it('keeps the first 50 frames', function (): void {
    $deep = function (int $depth) use (&$deep): never {
        $depth === 0 ? throw new DomainException : $deep($depth - 1);
    };

    try {
        $deep(60);
    } catch (DomainException $exception) {
        $frames = framesOf($exception);
    }

    expect($frames)->toHaveCount(50)
        ->and($frames[0]['line'])->toBe($exception->getLine());
});

it('leaves out the outer frames that would make it too long', function (): void {
    $long = ['file' => str_repeat('a', 2_000), 'line' => 1, 'class' => str_repeat('B', 2_000), 'function' => str_repeat('ü', 2_000)];
    $encoded = StackFrames::of(exceptionWith('a.php', 1, array_fill(0, 60, $long)));
    $frames = json_decode($encoded, true, flags: JSON_THROW_ON_ERROR);

    expect(strlen($encoded))->toBeLessThanOrEqual(65_536)
        ->and(strlen($encoded) + strlen(json_encode($frames[1], JSON_UNESCAPED_UNICODE)) + 1)->toBeGreaterThan(65_536)
        ->and($frames[1])->toBe([
            'file' => str_repeat('a', 1_024), 'line' => 1, 'class' => str_repeat('B', 512), 'function' => str_repeat('ü', 127),
        ]);
});

it('records no path outside the application, and what stands in its place', function (string $file, string $expected): void {
    $base = $this->useApplicationFiles([]);
    $file = str_replace('BASE', $base, $file);

    expect(framesOf(exceptionWith($file, 3, [['file' => $file, 'line' => 4, 'function' => 'a']])))->toBe([
        ['file' => $expected, 'line' => 3, 'class' => '', 'function' => 'a'],
        ['file' => $expected, 'line' => 4, 'class' => '', 'function' => ''],
    ]);
})->with([
    'inside' => ['BASE/app/Orders.php', 'app/Orders.php'],
    'a package' => ['BASE/vendor/a/b.php', 'vendor/a/b.php'],
    'outside' => ['/srv/secret/Orders.php', 'Orders.php'],
    'a cached route' => ["laravel-serializable-closure://function () {\n    'marker';\n}", 'closure'],
]);

it('gives the same path for an application behind a link', function (): void {
    $base = $this->useApplicationFiles(['app/Orders.php' => '']);
    symlink($base, "{$this->directory}/current");
    $exceptions = [exceptionWith("{$this->directory}/current/app/Orders.php", 2, []), exceptionWith(realpath($base).'/app/Orders.php', 2, [])];

    $this->app->setBasePath("{$this->directory}/current");

    foreach ($exceptions as $exception) {
        expect(framesOf($exception)[0]['file'])->toBe('app/Orders.php');
    }
});

it('names a closure and an anonymous class without their path', function (string $function): void {
    $trace = [['file' => 'a.php', 'line' => 1, 'class' => "DomainException@anonymous\0/srv/marker.php:3$0", 'function' => $function]];

    expect(framesOf(exceptionWith('a.php', 1, $trace))[0])
        ->toBe(['file' => 'a.php', 'line' => 1, 'class' => 'DomainException@anonymous', 'function' => '{closure}']);
})->with([
    'PHP 8.3' => '{closure}',
    'PHP 8.3 in a namespace' => 'App\Marker\{closure}',
    'PHP 8.4' => '{closure:/srv/marker/routes/web.php:12}',
    'PHP 8.4 in a method' => '{closure:App\Marker::handle():12}',
]);

it('takes the frames of what a view threw', function (): void {
    $cause = exceptionWith('cause.php', 5, []);

    expect(framesOf(new ViewException('In a view', previous: new ViewException('In another', previous: $cause))))
        ->toBe([['file' => 'cause.php', 'line' => 5, 'class' => '', 'function' => '']]);
});

it('does not say which function contains a warning', function (): void {
    $this->enableBeacon();
    Route::get('/orders', fn () => [][7]);

    $this->get('/orders')->assertStatus(500);

    [$exception] = recordsOf($this->directory, 'exception');

    expect($exception['class'])->toBe('ErrorException')
        ->and($exception['frames'][0])->toBe(['file' => 'StackFramesTest.php', 'line' => $exception['line'], 'class' => '', 'function' => ''])
        // Then comes the error handler.
        ->and($exception['frames'][1]['file'])->toContain('HandleExceptions.php');
});

it('does not say that a file with a syntax error is in the function that loaded it', function (): void {
    $base = $this->useApplicationFiles([
        'app/Broken.php' => '$broken = ;',
        'app/Load.php' => <<<'PHP'
            function load_broken(): void
            {
                require __DIR__.'/Broken.php';
            }

            return fn () => load_broken();
            PHP,
    ]);

    try {
        (require "{$base}/app/Load.php")();
    } catch (ParseError $exception) {
        $frames = framesOf($exception);
    }

    expect($exception->getTrace()[0]['function'])->toBe('load_broken')
        ->and($frames[0])->toBe(['file' => 'app/Broken.php', 'line' => $exception->getLine(), 'class' => '', 'function' => ''])
        ->and($frames[1])->toMatchArray(['file' => 'app/Load.php', 'function' => '{closure}']);
});

it('reads the trace of an exception only when it is recorded', function (): void {
    $read = 0;
    $reads = [];

    foreach ([['ignore' => 'exception'], ['sample_requests' => 0], []] as $settings) {
        $this->restartBeacon($settings);
        Fakes::$trace = function () use (&$read): void {
            $read++;
        };
        Route::get('/orders', fn () => report(new DomainException) ?? 'orders');
        $this->get('/orders')->assertOk();
        $reads[] = $read;
    }

    expect($reads)->toBe([0, 0, 1]);
});

it('records an exception without its frames when they cannot be read', function (): void {
    useDatabase();
    $this->enableBeacon();
    Fakes::$trace = fn () => throw new LogicException('No trace.');
    Route::get('/orders', fn () => DB::select('select * from missing'));

    $this->get('/orders')->assertStatus(500);

    $exceptions = recordsOf($this->directory, 'exception');

    expect($exceptions)->toHaveCount(1)
        ->and($exceptions[0])->not->toHaveKey('frames')
        ->toMatchArray(['message' => 'SQLSTATE[HY000] select * from missing', 'execution_type' => 'request', 'execution_name' => 'GET /orders'])
        ->and(preg_grep('/'.preg_quote(FaultLog::PREFIX, '/').'LogicException/', $this->logLines()))->toHaveCount(1);
});
