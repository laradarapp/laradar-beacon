<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Laradar\Beacon\FaultLog;
use Laradar\Beacon\RecordEncoder;
use Laradar\Beacon\Recorder;
use Laradar\Beacon\Redactor;
use Laradar\Beacon\RequestRecorder;
use Laradar\Beacon\Tests\Fakes;
use Laradar\Beacon\Tests\ShortWriteStream;
use Laradar\Beacon\UserRecorder;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Logger;
use Monolog\LogRecord;

beforeEach(function (): void {
    $this->enableBeacon();
});

it('records exactly one request', function (string $method, string $uri, int $status, string $path): void {
    Route::get('/items/{item}', fn () => 'item');
    Route::post('/items', fn (Request $request) => $request->validate(['name' => 'required']));
    Route::get('/broken', fn () => throw new LogicException('broken'));
    Route::redirect('/old', '/items/1');

    $this->json($method, $uri)->assertStatus($status);

    $records = recordsOf($this->directory, 'request');

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray([
            'v' => 1,
            'type' => 'request',
            'method' => $method,
            'domain' => '',
            'path' => $path,
            'status' => $status,
        ]);
})->with([
    'success' => ['GET', '/items/7', 200, '/items/{item}'],
    'validation failure' => ['POST', '/items', 422, '/items'],
    'exception' => ['GET', '/broken', 500, '/broken'],
    'redirect' => ['GET', '/old', 302, '/old'],
    'no matching route' => ['GET', '/nowhere', 404, ''],
]);

it('records the fields and types of the format', function (): void {
    Route::domain('{account}.example.com')->get('/', fn () => 'home');

    $this->get('http://acme.example.com/')->assertOk();

    $expected = json_decode(chunkLine(0), true);
    $record = records($this->directory)[0];

    // The samples of the first beacon have no server.
    expect(array_map(gettype(...), $record))->toBe([...array_map(gettype(...), $expected), 'server' => 'string'])
        ->and($record['domain'])->toBe('{account}.example.com')
        ->and($record['path'])->toBe('/')
        ->and($record['trace_id'])->toBeUuid()
        ->and($record['execution_id'])->toBeUuid()->not->toBe($record['trace_id']);
});

it('writes every type exactly as the format specifies', function (): void {
    foreach (explode("\n", rtrim(formatFixture('chunk-all-types.ndjson').formatFixture('chunk-requests.ndjson'), "\n")) as $line) {
        $record = (array) json_decode($line);

        expect(Recorder::line(
            $record['type'],
            $record['timestamp'],
            $record['trace_id'],
            $record['execution_id'],
            array_slice($record, 5),
        ))->toBe("{$line}\n");
    }
});

it('gives all records of a request the same ids', function (): void {
    $recorder = separateRecorder($this->app, $this->directory);
    Route::get('/hello', function () use ($recorder): string {
        $recorder->add('cache_event', 1, ['event' => 'hit', 'key' => 'first']);
        $recorder->add('cache_event', 2, ['event' => 'miss', 'key' => 'second']);

        return 'hello';
    });

    $this->get('/hello')->assertOk();
    $this->get('/hello')->assertOk();

    $records = records("{$this->directory}/separate");

    expect(glob("{$this->directory}/separate/spool/ready/*"))->toHaveCount(2)
        ->and(array_column($records, 'type'))->toBe(['cache_event', 'cache_event', 'request', 'cache_event', 'cache_event', 'request'])
        ->and(array_count_values(array_column($records, 'trace_id')))->toHaveCount(2)->each->toBe(3)
        ->and(array_count_values(array_column($records, 'execution_id')))->toHaveCount(2)->each->toBe(3);
});

it('records nothing outside a request', function (): void {
    $recorder = separateRecorder($this->app, $this->directory);
    Route::get('/hello', fn () => 'hello');

    $recorder->add('cache_event', 1, ['event' => 'hit', 'key' => 'before']);
    $this->get('/hello')->assertOk();
    $recorder->add('cache_event', 1, ['event' => 'hit', 'key' => 'after']);
    $this->get('/hello')->assertOk();

    expect(array_column(records("{$this->directory}/separate"), 'type'))->toBe(['request', 'request']);
});

it('takes no record after those of the request were written', function (): void {
    $recorder = separateRecorder($this->app, $this->directory);
    $this->app->make(Kernel::class)->whenRequestLifecycleIsLongerThan(-INF, function () use ($recorder): void {
        $recorder->add('cache_event', 1, ['event' => 'hit', 'key' => 'late']);
    });
    Route::get('/hello', fn () => 'hello');

    $this->get('/hello')->assertOk();
    $this->get('/hello')->assertOk();

    $records = records("{$this->directory}/separate");

    expect(array_column($records, 'type'))->toBe(['request', 'request'])
        ->and(array_unique(array_column($records, 'execution_id')))->toHaveCount(2);
});

it('writes nothing in a process that handles nothing', function (): void {
    useDatabase();

    DB::select('select 1');
    Log::info('A line.');
    report(new LogicException('Out of stock'));

    expect("{$this->directory}/spool")->not->toBeDirectory();
});

it('drops a record that cannot be encoded and writes the others', function (): void {
    $recorder = separateRecorder($this->app, $this->directory);
    Route::get('/hello', function () use ($recorder): string {
        $recorder->add('cache_event', 1, ['event' => 'hit', 'key' => 'good']);
        rescue(fn () => $recorder->add('cache_event', 2, ['event' => 'hit', 'key' => "bad\xB1"]), report: false);

        return 'hello';
    });

    $this->get('/hello')->assertOk();

    expect(array_column(records("{$this->directory}/separate"), 'type'))->toBe(['cache_event', 'request']);
});

it('writes a very large request in parts', function (): void {
    useDatabase();
    Route::get('/report', function (): string {
        for ($query = 1; $query <= 5000; $query++) {
            DB::select("select {$query}");
        }

        return 'report';
    });

    $this->get('/report')->assertOk();

    $chunks = glob("{$this->directory}/spool/ready/*");
    $records = records($this->directory);

    expect($chunks)->toHaveCount(11)
        ->and(array_map(fn (string $chunk): int => count(file($chunk)), $chunks))->toBe([...array_fill(0, 10, 500), 1])
        ->and(array_column($records, 'sql'))->toBe(array_map(fn (int $query): string => "select {$query}", range(1, 5000)))
        ->and($records[5000]['type'])->toBe('request')
        ->and(array_unique(array_column($records, 'execution_id')))->toHaveCount(1);
});

it('keeps chunks to a megabyte and one record', function (): void {
    useDatabase();
    Route::get('/report', function (): string {
        for ($query = 1; $query <= 100; $query++) {
            DB::select("select {$query} as '".str_repeat('x', 30_000)."'");
        }

        return 'report';
    });

    $this->get('/report')->assertOk();

    $sizes = array_map(filesize(...), glob("{$this->directory}/spool/ready/*"));
    $last = array_pop($sizes);

    expect($sizes)->toHaveCount(2)
        ->each->toBeGreaterThanOrEqual(1024 ** 2)->toBeLessThan(1024 ** 2 + 31_000)
        ->and($last)->toBeLessThan(1024 ** 2)
        ->and(records($this->directory))->toHaveCount(101);
});

it('keeps chunks to a megabyte when their text grows as it is encoded', function (): void {
    useDatabase();
    Route::get('/report', function (): string {
        for ($query = 1; $query <= 400; $query++) {
            event(new QueryExecuted(str_repeat("\x01", 1000).$query, [], 1.0, DB::connection()));
        }

        return 'report';
    });

    $this->get('/report')->assertOk();

    $sizes = array_map(filesize(...), glob("{$this->directory}/spool/ready/*"));

    expect($sizes)->toHaveCount(3)
        ->each->toBeLessThan(1024 ** 2 + 7000)
        ->and(array_column(recordsOf($this->directory, 'query'), 'sql'))
        ->toBe(array_map(fn (int $query): string => str_repeat("\x01", 1000).$query, range(1, 400)));
});

it('keeps chunks to a megabyte and one record whatever they hold', function (Closure $report): void {
    useDatabase();
    Route::get('/report', function () use ($report): string {
        $report();

        return 'report';
    });

    $this->get('/report')->assertOk();

    // Without its last record, no chunk has reached the limit.
    $withoutLast = array_map(function (string $path): int {
        $lines = file($path);

        return filesize($path) - strlen((string) end($lines));
    }, glob("{$this->directory}/spool/ready/*"));

    expect($withoutLast)->not->toBeEmpty()
        ->each->toBeLessThan(1024 ** 2)
        ->and(records($this->directory))->toHaveCount(500);
})->with([
    'queries that grow, then large ones' => [function (): void {
        raiseQueries(168, str_repeat("\x01", 1000));
        raiseQueries(331, str_repeat('?', 32_768));
    }],
    'small log lines, then large queries' => [function (): void {
        for ($line = 1; $line <= 440; $line++) {
            event(new MessageLogged('info', 'x', ['a' => str_repeat('y', 490)]));
        }

        raiseQueries(59, str_repeat('?', 32_768));
    }],
    'both in turn' => [function (): void {
        for ($turn = 1; $turn <= 49; $turn++) {
            raiseQueries(9, str_repeat("\x01", 1000));
            raiseQueries(1, str_repeat('?', 32_768));
        }

        raiseQueries(9, 'select 1');
    }],
    'large ones, then queries that grow' => [function (): void {
        raiseQueries(31, str_repeat('?', 32_768));
        raiseQueries(468, str_repeat("\x01", 1000));
    }],
]);

it('gives a process that a command forks the ids of the command', function (): void {
    $recorder = separateRecorder($this->app, $this->directory);
    $recorder->start('command', 'import', null);
    $process = pcntl_fork();

    if ($process === 0) {
        file_put_contents("{$this->directory}/ids", "{$recorder->traceId()} {$recorder->executionId()}");
        // An ordinary end would run what the tests do at theirs.
        posix_kill(getmypid(), SIGKILL);
    }

    pcntl_waitpid($process, $status);

    expect(file_get_contents("{$this->directory}/ids"))->toBe("{$recorder->traceId()} {$recorder->executionId()}");
})->skip(! function_exists('pcntl_fork'), 'Needs the extension pcntl.');

it('writes the others when one that waits cannot be encoded', function (): void {
    $recorder = separateRecorder($this->app, $this->directory);
    $encoder = new class implements RecordEncoder
    {
        public function line(array $record, string $traceId, string $executionId, string $caller): string
        {
            return $record[1] === 'bad'
                ? throw new LogicException('Not this one.')
                : Recorder::line('cache_event', 1, $traceId, $executionId, ['event' => 'hit', 'key' => $record[1]]);
        }
    };
    Route::get('/hello', function () use ($recorder, $encoder): string {
        $recorder->isRunning();

        foreach (['first', 'bad', 'last'] as $key) {
            $recorder->keep([$encoder, $key], 5);
        }

        return 'hello';
    });

    $this->get('/hello')->assertOk();

    expect(array_column(recordsOf("{$this->directory}/separate", 'cache_event'), 'key'))->toBe(['first', 'last'])
        ->and(recordsOf("{$this->directory}/separate", 'request'))->toHaveCount(1);
});

it('takes little memory for a very large request', function (): void {
    $recorder = separateRecorder($this->app, $this->directory);
    $peak = null;
    Route::get('/report', function () use ($recorder, &$peak): string {
        memory_reset_peak_usage();
        $before = memory_get_usage();

        for ($record = 1; $record <= 5000; $record++) {
            $recorder->add('query', $record, ['duration' => 1, 'sql' => str_repeat('x', 5000), 'connection' => 'pgsql']);
        }

        $peak = memory_get_peak_usage() - $before;

        return 'report';
    });

    $this->get('/report')->assertOk();

    expect($peak)->toBeGreaterThan(0)->toBeLessThan(4 * 1024 ** 2);
});

it('counts the spool only after the response of a very large request', function (): void {
    useDatabase();
    $counted = 0;
    $countedDuringRequest = null;
    Fakes::$listing = function () use (&$counted): void {
        $counted++;
    };
    Route::get('/report', function () use (&$counted, &$countedDuringRequest): string {
        for ($query = 1; $query <= 1200; $query++) {
            DB::select('select 1');
        }

        $countedDuringRequest = $counted;

        return 'report';
    });

    $this->get('/report')->assertOk();

    expect($countedDuringRequest)->toBe(0)
        ->and($counted)->toBeGreaterThan(0)
        ->and(glob("{$this->directory}/spool/ready/*"))->toHaveCount(3);
});

it('writes what waits once it is five seconds old', function (float $seconds, int $chunks): void {
    useDatabase();
    $ready = "{$this->directory}/spool/ready/*";
    $written = null;
    $counted = 0;
    Fakes::$listing = function () use (&$counted): void {
        $counted++;
    };
    Route::get('/stream', function () use ($ready, $seconds, &$written, &$counted): string {
        DB::select('select 1');
        Fakes::$elapsed += 3_000_000_000;
        DB::select('select 2');
        Fakes::$elapsed += (int) (($seconds - 3) * 1e9);
        DB::select('select 3');
        DB::select('select 4');
        $written = [count(glob($ready)), $counted];

        return 'stream';
    });

    $this->get('/stream')->assertOk();

    // Never counted before the response.
    expect($written)->toBe([$chunks, 0])
        ->and(glob($ready))->toHaveCount($chunks + 1)
        ->and(array_column(recordsOf($this->directory, 'query'), 'sql'))->toBe(['select 1', 'select 2', 'select 3', 'select 4'])
        ->and(array_unique(array_column(records($this->directory), 'execution_id')))->toHaveCount(1);
})->with(['after 5.1 seconds' => [5.1, 1], 'after 4.9 seconds' => [4.9, 0]]);

it('loses only the parts that cannot be written, and answers normally', function (): void {
    useDatabase();
    $spool = "{$this->directory}/spool";
    Route::get('/report', function () use ($spool): string {
        for ($query = 1; $query <= 1600; $query++) {
            DB::select("select {$query}");

            if ($query === 600) {
                rmdir("{$spool}/tmp");
                touch("{$spool}/tmp");
            } elseif ($query === 1100) {
                unlink("{$spool}/tmp");
            }
        }

        return 'report';
    });

    $this->get('/report')->assertOk()->assertSee('report');

    expect(array_column(records($this->directory), 'sql'))->toBe(array_map(
        fn (int $query): string => "select {$query}",
        [...range(1, 500), ...range(1001, 1600)],
    ))
        ->and(recordsOf($this->directory, 'request'))->toHaveCount(1)
        ->and($this->logLines())->toHaveCount(1);
});

it('measures from the start until the response is ready', function (): void {
    Carbon::setTestNow(Carbon::createFromTimestampUTC('1798539300.123456'));
    Route::get('/slow', function (): string {
        Carbon::setTestNow(Carbon::now()->addMicroseconds(48213));

        return 'slow';
    });
    $this->app->terminating(fn () => Carbon::setTestNow(Carbon::now()->addSeconds(5)));

    $this->get('/slow')->assertOk();

    expect(records($this->directory)[0])->toMatchArray(['timestamp' => 1798539300123456, 'duration' => 48213]);
});

it('still records when the system clock is set back', function (): void {
    Carbon::setTestNow('2026-12-29 12:00:00');
    Route::get('/hello', function (): string {
        Carbon::setTestNow('2026-12-29 11:00:00');

        return 'hello';
    });

    $this->get('/hello')->assertOk();

    expect(records($this->directory)[0]['duration'])->toBe(0);
});

it('records each of several requests handled by one process', function (): void {
    Route::get('/first', fn () => 'first');
    Route::get('/second', fn () => 'second');

    $this->get('/first')->assertOk();
    $this->get('/second')->assertOk();

    $records = records($this->directory);

    expect(array_column($records, 'path'))->toEqualCanonicalizing(['/first', '/second'])
        ->and(array_unique(array_column($records, 'trace_id')))->toHaveCount(2);
});

it('never writes a value sent by the client', function (string $method, string $override, string $recorded): void {
    Route::post('/reset/{token}', fn () => 'reset');

    $this->withHeaders([
        'X-Secret' => 'marker-header',
        'Authorization' => 'Bearer marker-bearer',
        'Cookie' => 'session=marker-cookie',
        'User-Agent' => 'marker-agent',
        'Host' => 'marker-host.test',
        'X-HTTP-Method-Override' => $override,
    ])->call($method, '/reset/marker-parameter?query=marker-query', [
        '_method' => $override,
        'password' => 'marker-body',
    ]);

    expect(records($this->directory))->toHaveCount(1)
        ->and(records($this->directory)[0]['method'])->toBe($recorded)
        ->and(stripos(spoolBytes($this->directory), 'marker'))->toBeFalse();
})->with([
    'letters as method' => ['POST', 'MARKERMETHOD', 'POST'],
    'not a method' => ['POST', 'marker-method', 'POST'],
    'options' => ['OPTIONS', '', 'OPTIONS'],
    'post overridden to options' => ['POST', 'OPTIONS', 'OPTIONS'],
]);

it('records an automatic answer to options without a path', function (string $method, array $body, bool $cached): void {
    Route::get('/reset-password/{token}', fn () => 'reset');
    Route::options('/other/{item}', fn () => 'other');

    if ($cached) {
        cacheRoutes();
    }

    $this->call($method, '/reset-password/SECRET-TOKEN', $body)->assertOk()->assertHeader('Allow', 'GET,HEAD');

    expect(records($this->directory))->toHaveCount(1)
        ->and(records($this->directory)[0])->toMatchArray(['method' => 'OPTIONS', 'domain' => '', 'path' => ''])
        ->and(spoolBytes($this->directory))->not->toContain('SECRET-TOKEN');
})->with([
    'options' => ['OPTIONS', []],
    'post overridden in the body' => ['POST', ['_method' => 'OPTIONS']],
])->with(['routes' => false, 'cached routes' => true]);

it('records the pattern of an options route the application registered', function (string $uri, string $domain, string $path, bool $cached): void {
    Route::options('/only/{item}', fn () => 'only');
    Route::any('/any/{item}', fn () => 'any');
    Route::domain('{account}.example.com')->options('/only/{item}', fn () => 'domain');

    if ($cached) {
        cacheRoutes();
    }

    $this->call('OPTIONS', $uri)->assertOk();

    expect(records($this->directory))->toHaveCount(1)
        ->and(records($this->directory)[0])->toMatchArray(['method' => 'OPTIONS', 'domain' => $domain, 'path' => $path]);
})->with([
    'options' => ['/only/7', '', '/only/{item}'],
    'any' => ['/any/7', '', '/any/{item}'],
    'options on a domain' => ['http://acme.example.com/only/7', '{account}.example.com', '/only/{item}'],
])->with(['routes' => false, 'cached routes' => true]);

it('leaves the response alone when the spool is a file', function (): void {
    touch("{$this->directory}/spool");
    Route::get('/hello', fn () => 'hello');

    $this->get('/hello')->assertOk()->assertSee('hello');
});

it('leaves the response alone when writing a chunk throws', function (): void {
    mkdir("{$this->directory}/spool");
    touch("{$this->directory}/spool/ready");
    Route::get('/hello', fn () => 'hello');

    $this->get('/hello')->assertOk()->assertSee('hello');

    expect(glob("{$this->directory}/spool/tmp/*"))->toBe([]);
});

it('measures the spool only after the response', function (bool $measuredBefore): void {
    $usage = "{$this->directory}/spool/usage";

    if ($measuredBefore) {
        spoolWriter("{$this->directory}/spool")->measure();
        ageUsage("{$this->directory}/spool");
    }

    $checkedAt = $measuredBefore ? filemtime($usage) : false;
    Route::get('/hello', fn () => 'hello');
    $kernel = $this->app->make(Kernel::class);
    $request = Request::create('/hello');

    $response = $kernel->handle($request);
    clearstatcache();

    expect($response->getContent())->toBe('hello')
        ->and(@filemtime($usage))->toBe($checkedAt);

    $kernel->terminate($request, $response);
    clearstatcache();

    expect(filemtime($usage))->toBeGreaterThan(time() - 30)
        ->and(records($this->directory))->toHaveCount(1);
})->with(['first request' => false, 'later request' => true]);

it('records nothing at a limit, and answers normally', function (string $setting): void {
    $this->restartBeacon([$setting => 0]);
    Route::get('/hello', fn () => 'hello');

    $this->get('/hello')->assertOk()->assertSee('hello');

    expect(glob("{$this->directory}/spool/ready/*"))->toBe([])
        ->and("{$this->directory}/spool/usage")->toBeFile();
})->with(['max_files', 'max_bytes']);

it('still records when the spool cannot be measured', function (): void {
    mkdir("{$this->directory}/spool");
    touch("{$this->directory}/spool/batches");
    Route::get('/hello', fn () => 'hello');

    $this->get('/hello')->assertOk();

    expect(records($this->directory))->toHaveCount(1)
        ->and($this->logLines())->toHaveCount(1)
        ->and($this->logLines()[0])->toContain("Could not read {$this->directory}/spool/batches");
});

it('logs a broken spool once a minute, and answers normally', function (Closure $break, string $message): void {
    $break($this->directory);
    Route::get('/hello', fn () => 'hello');
    Fakes::$time = strtotime('2026-12-29 12:00:10');

    $this->get('/hello')->assertOk()->assertSee('hello');
    $this->get('/hello')->assertOk()->assertSee('hello');

    expect($this->logLines())->toHaveCount(1)
        ->and($this->logLines()[0])->toContain('WARNING: Laradar could not record: ', $message);

    Fakes::$time = strtotime('2026-12-29 12:01:10');
    $this->get('/hello')->assertOk()->assertSee('hello');

    expect($this->logLines())->toHaveCount(2)
        ->and(glob("{$this->directory}/spool/{tmp,ready}/*", GLOB_BRACE))->toBe([]);
})->with([
    'the spool is a file' => [
        fn (string $directory) => touch("{$directory}/spool"),
        'Could not create spool',
    ],
    'the limit is reached' => [
        fn () => test()->restartBeacon(['max_files' => 0]),
        'limit of 0 files (LARADAR_SPOOL_MAX_FILES)',
    ],
]);

it('logs a disk that fills up once a minute, and answers normally', function (): void {
    foreach (['', '/tmp', '/ready'] as $directory) {
        mkdir("{$this->directory}/spool{$directory}");
    }

    $spool = ShortWriteStream::SCHEME."://{$this->directory}/spool";
    stream_wrapper_register(ShortWriteStream::SCHEME, ShortWriteStream::class);
    $this->restartBeacon(['spool' => $spool]);
    Route::get('/hello', fn () => 'hello');
    Fakes::$time = strtotime('2026-12-29 12:00:10');

    try {
        $this->get('/hello')->assertOk()->assertSee('hello');
        $this->get('/hello')->assertOk()->assertSee('hello');
        $linesInOneMinute = $this->logLines();

        Fakes::$time = strtotime('2026-12-29 12:01:10');
        $this->get('/hello')->assertOk()->assertSee('hello');
    } finally {
        stream_wrapper_unregister(ShortWriteStream::SCHEME);
        array_map(rmdir(...), $this->faultMarkers($spool));
    }

    expect($linesInOneMinute)->toHaveCount(1)
        ->and($this->logLines())->toHaveCount(2)
        ->and(glob("{$this->directory}/spool/{tmp,ready}/*", GLOB_BRACE))->toBe([]);
});

it('leaves the response alone when the log is broken too', function (): void {
    touch("{$this->directory}/spool");
    Log::extend('broken', fn () => new Logger('broken', [new class extends AbstractProcessingHandler
    {
        protected function write(LogRecord $record): void
        {
            throw new LogicException('The log is broken.');
        }
    }]));
    config(['logging.default' => 'broken', 'logging.channels.broken' => ['driver' => 'broken']]);
    Route::get('/hello', fn () => 'hello');

    expect(fn () => Log::warning('A line.'))->toThrow(LogicException::class);

    $this->get('/hello')->assertOk()->assertSee('hello');

    expect($this->faultMarkers("{$this->directory}/spool"))->toHaveCount(1);
});

it('records a request that a fatal error ends while the package reads', function (): void {
    $recorder = separateRecorder($this->app, $this->directory);
    Route::get('/hello', function () use ($recorder): string {
        $recorder->fatalErrorReported();
        $recorder->quietly(fn () => $recorder->processEnded());

        return 'hello';
    });

    $this->get('/hello')->assertOk();

    expect(recordsOf("{$this->directory}/separate", 'request')[0]['status'])->toBe(500);
});

/**
 * Let the application's connection report the same query so many times.
 */
function raiseQueries(int $count, string $sql): void
{
    for ($query = 1; $query <= $count; $query++) {
        event(new QueryExecuted($sql, [], 1.0, DB::connection()));
    }
}

/**
 * A recorder for records of the test's own choice, beside the package's, with its spool under separate/.
 */
function separateRecorder(Application $app, string $directory): Recorder
{
    mkdir("{$directory}/separate");
    $kernel = $app->make(Kernel::class);
    $faults = new FaultLog("{$directory}/spool");
    $recorder = new Recorder(spoolWriter("{$directory}/separate/spool"), $faults, new Redactor);
    $requests = new RequestRecorder($kernel, $recorder, new UserRecorder($recorder, $faults, 'name', ''));

    $recorder->startRequestsWith($requests->start(...));
    Event::listen(RequestHandled::class, $requests->responseReady(...));
    $kernel->whenRequestLifecycleIsLongerThan(-INF, $requests->terminated(...));

    return $recorder;
}

/**
 * Swap the registered routes for the compiled collection that `route:cache` produces.
 */
function cacheRoutes(): void
{
    Route::setCompiledRoutes(Route::getRoutes()->compile());

    expect(Route::getRoutes())->toBeInstanceOf(CompiledRouteCollection::class);
}
