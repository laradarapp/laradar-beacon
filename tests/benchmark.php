<?php

declare(strict_types=1);

/*
 * Measures what recording adds to a request, against the budget in tests/benchmark.md:
 *
 *     php benchmark.php
 *     php benchmark.php p99
 *
 * The second gives the 99th percentile of the time after the response instead, over 2,000 requests of 100 records.
 *
 * It exits with 1 when something is over budget. Each figure is the median of five runs. In a run, one process
 * with the package off and one with it on handle the same requests, and the figure is the difference.
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Laradar\Beacon\BeaconServiceProvider;

require __DIR__.'/../vendor/autoload.php';

const RUNS = 5;
const WARM_UPS = 20;
const REQUESTS = 60;

/** For the 99th percentile, and what it may be in ms. */
const P99_REQUESTS = 2000;
const P99_BUDGET = 2.0;

/** The rows in the context of the only log line of the shape that is about them. */
const CONTEXT_ROWS = 200_000;

/** Each shape: the events of a request, whose own record comes on top, and the length of their SQL. */
const SHAPES = [
    '100 records' => [99, 0],
    '500 records' => [499, 0],
    'just under 1 MB' => [376, 2400],
    'large context' => [0, 0],
    'write of 500 records' => [500, 0],
    'write of 1 MB' => [420, 2400],
];

/** Shape, figure, unit and budget. */
const BUDGETS = [
    ['100 records', 'capture', 'ms', 0.25],
    ['500 records', 'capture', 'ms', 1.0],
    ['write of 500 records', 'write', 'ms', 1.0],
    ['write of 1 MB', 'write', 'ms', 5.0],
    ['100 records', 'after', 'ms', 0.5],
    ['just under 1 MB', 'after', 'ms', 5.0],
    ['large context', 'capture', 'ms', 5.0],
    ['500 records', 'memory', 'MB', 1.0],
    ['just under 1 MB', 'memory', 'MB', 4.0],
    ['large context', 'memory', 'MB', 1.0],
];

const NAMES = [
    'capture' => 'in the request, without writes',
    'write' => 'each write during the request',
    'after' => 'after the response',
    'memory' => 'extra peak memory',
];

/**
 * @param  list<float|int>  $values
 */
function median(array $values): float
{
    sort($values);
    $middle = intdiv(count($values), 2);

    return count($values) % 2 === 1 ? (float) $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
}

/**
 * @param  list<float|int>  $values
 */
function percentile99(array $values): float
{
    sort($values);

    return (float) $values[(int) ceil(count($values) * 0.99) - 1];
}

/**
 * Handle the requests of one shape in this process, and give the medians of their figures.
 *
 * @return array<string, float>
 */
function measureShape(string $base, string $shape, int $requests): array
{
    [$events, $sqlBytes] = SHAPES[$shape];
    $findsWrite = str_starts_with($shape, 'write');
    $ready = "{$base}/storage/laradar/ready";
    $write = null;

    // Made once, and not in the request. Only the event is raised, because writing the line takes Laravel far longer.
    $imported = $shape !== 'large context' ? null : new MessageLogged('info', 'Imported', [
        'rows' => array_map(fn (int $id): array => ['id' => $id, 'name' => 'x', 'price' => 9.5], range(1, CONTEXT_ROWS)),
    ]);

    $app = Application::configure($base)
        ->withProviders([BeaconServiceProvider::class])
        ->withRouting(using: function () use ($events, $sqlBytes, $findsWrite, $ready, $imported, &$write): void {
            Route::get('/items/{item}', function () use ($events, $sqlBytes, $findsWrite, $ready, $imported, &$write): string {
                if ($imported !== null) {
                    event($imported);
                }

                $sql = $sqlBytes === 0
                    ? 'select ? as "id", ? as "name", ? as "price" where 1 in (?, ?, ?)'
                    : 'select ? as "id", ? as "name", ? as "price" where 1 in (?, ?, ?) /* '.str_repeat('x', $sqlBytes).' */';
                $times = [];

                for ($event = 0; $event < $events; $event++) {
                    $startedAt = $findsWrite ? hrtime(true) : 0;

                    // Six queries, three cache events and one log line in ten. Only queries when they fill a megabyte.
                    match ($sqlBytes === 0 ? $event % 10 : 0) {
                        1, 4, 7 => Cache::get("items:{$event}"),
                        9 => Log::info('Item shown', ['item' => $event, 'user' => ['id' => 7, 'token' => 'secret']]),
                        default => DB::select($sql, [$event, 'name', 9.5, 1, 2, 3]),
                    };

                    if ($findsWrite) {
                        $times[] = hrtime(true) - $startedAt;

                        if ($write === null && glob("{$ready}/*") !== []) {
                            $write = array_pop($times);
                        }
                    }
                }

                if ($write !== null) {
                    $write -= median($times);
                }

                return 'item';
            });
        })
        ->withMiddleware()
        ->withExceptions()
        ->create();

    $kernel = $app->make(Kernel::class);
    $figures = [];

    for ($number = 0; $number < WARM_UPS + $requests; $number++) {
        array_map(unlink(...), glob("{$ready}/*"));
        $request = Request::create('/items/7');
        $write = null;

        gc_collect_cycles();
        memory_reset_peak_usage();
        $memory = memory_get_usage();
        $startedAt = hrtime(true);
        $response = $kernel->handle($request);
        $respondedAt = hrtime(true);
        $kernel->terminate($request, $response);
        $endedAt = hrtime(true);

        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('The request failed: '.$response->getContent());
        }

        if ($number >= WARM_UPS) {
            $figures['capture'][] = ($respondedAt - $startedAt) / 1e6;
            $figures['after'][] = ($endedAt - $respondedAt) / 1e6;
            $figures['memory'][] = (memory_get_peak_usage() - $memory) / 1024 ** 2;
            $figures['write'][] = ($write ?? 0) / 1e6;
            $figures['chunks'][] = count(glob("{$ready}/*"));
            $figures['bytes'][] = array_sum(array_map(filesize(...), glob("{$ready}/*")));
        }
    }

    return [...array_map(median(...), $figures), 'p99' => percentile99($figures['after'])];
}

/**
 * Measure one shape in a new process, with OPcache as on a web server.
 *
 * @return array<string, float>
 */
function measureInProcess(string $shape, bool $enabled, int $requests = REQUESTS): array
{
    $files = new Filesystem;
    $base = sys_get_temp_dir().'/laradar-beacon-benchmark-'.bin2hex(random_bytes(8));

    foreach (['bootstrap/cache', 'storage/logs', 'storage/framework/views'] as $directory) {
        $files->ensureDirectoryExists("{$base}/{$directory}");
    }

    try {
        $process = proc_open(
            [PHP_BINARY, '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable', __FILE__, $base, $shape, (string) $requests],
            [1 => ['pipe', 'w']],
            $pipes,
            env_vars: [
                ...getenv(),
                'APP_ENV' => 'production',
                'APP_RUNNING_IN_CONSOLE' => 'false',
                'CACHE_STORE' => 'array',
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => ':memory:',
                'LOG_CHANNEL' => 'single',
                'LARADAR_ENABLED' => $enabled ? 'true' : 'false',
            ],
        );
        $output = stream_get_contents($pipes[1]);

        if (proc_close($process) !== 0) {
            throw new RuntimeException("The benchmark of {$shape} failed: {$output}");
        }

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    } finally {
        $files->deleteDirectory($base);
    }
}

if ($argc === 4) {
    echo json_encode(measureShape($argv[1], $argv[2], (int) $argv[3]), JSON_THROW_ON_ERROR);

    exit(0);
}

if (($argv[1] ?? '') === 'p99') {
    $added = [];

    for ($run = 0; $run < RUNS; $run++) {
        $off = measureInProcess('100 records', enabled: false, requests: P99_REQUESTS);
        $on = measureInProcess('100 records', enabled: true, requests: P99_REQUESTS);

        if ((int) $on['chunks'] !== 1) {
            throw new RuntimeException('Unexpected chunks: '.json_encode($on));
        }

        $added[] = $on['p99'] - $off['p99'];
    }

    printf(
        "PHP %s, 100 records, 99th percentile added after the response, median of %d runs: %.3f ms, budget %.0f ms (%s)\n",
        PHP_VERSION,
        RUNS,
        median($added),
        P99_BUDGET,
        implode(', ', array_map(fn (float $value): string => sprintf('%.3f', $value), $added)),
    );

    exit(median($added) > P99_BUDGET ? 1 : 0);
}

$differences = [];

for ($run = 0; $run < RUNS; $run++) {
    foreach (array_keys(SHAPES) as $shape) {
        $off = measureInProcess($shape, enabled: false);
        $on = measureInProcess($shape, enabled: true);
        $isWrite = str_starts_with($shape, 'write');

        // The figures mean something only if the package wrote what the shape says.
        if ($off['chunks'] !== 0 && $off['chunks'] !== 0.0
            || (int) $on['chunks'] !== ($isWrite ? 2 : 1)
            || $shape === 'large context' && $on['bytes'] > 2000
            || $shape === 'just under 1 MB' && ($on['bytes'] < 0.95 * 1024 ** 2 || $on['bytes'] >= 1024 ** 2)) {
            throw new RuntimeException("Unexpected chunks for {$shape}: ".json_encode([$off, $on]));
        }

        foreach (array_keys(NAMES) as $figure) {
            $differences[$shape][$figure][] = $on[$figure] - $off[$figure];
        }
    }
}

printf("PHP %s on %s, median of %d runs\n\n", PHP_VERSION, php_uname('s').' '.php_uname('m'), RUNS);
echo "| Shape | Figure | Budget | Measured | Runs |\n| --- | --- | --- | --- | --- |\n";

$isOver = false;

foreach (BUDGETS as [$shape, $figure, $unit, $budget]) {
    $runs = $differences[$shape][$figure];
    $measured = median($runs);
    $isOver = $isOver || $measured > $budget;

    printf(
        "| %s | %s | %.2f %s | %.3f %s%s | %s |\n",
        $shape,
        NAMES[$figure],
        $budget,
        $unit,
        $measured,
        $unit,
        $measured > $budget ? ' **over**' : '',
        implode(', ', array_map(fn (float $value): string => sprintf('%.3f', $value), $runs)),
    );
}

exit($isOver ? 1 : 0);
