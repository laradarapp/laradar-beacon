<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule;
use Laradar\Beacon\FaultLog;
use Laradar\Beacon\Recorder;
use Laradar\Beacon\Redactor;
use Laradar\Beacon\Tests\Fakes;
use Laradar\Beacon\Text;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class SampledJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        DB::select('select 1');
    }
}

final class BusyJob
{
    public function handle(): void
    {
        doEverything();

        throw new DomainException('Out of stock');
    }
}

final class SampledNotification extends BaseNotification
{
    public function via(): string
    {
        return 'mail';
    }

    public function toMail(): MailMessage
    {
        return (new MailMessage)->line('A message.');
    }
}

/** A query, a log line, an exception, a sync job, a queued job and a command. */
function doEverything(): void
{
    DB::select('select 1');
    Log::info('A line.');
    report(new DomainException('Out of stock'));
    SampledJob::dispatchSync();
    Queue::connection('sync')->push(new SampledJob);
    Queue::connection('database')->push(new SampledJob);
    Artisan::call('orders:inner');
}

/**
 * Run one execution of a type that does everything and fails.
 */
function runSampled(string $type): void
{
    $kernel = useConsoleKernel();
    Artisan::command('orders:inner', fn () => DB::select('select 1'));

    if ($type === 'requests') {
        Route::get('/orders', function (): void {
            doEverything();

            throw new DomainException('Out of stock');
        });
        test()->get('/orders')->assertStatus(500);
    } elseif ($type === 'jobs') {
        Queue::push(new BusyJob);
        app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0, maxTries: 1));
    } elseif ($type === 'commands') {
        Artisan::command('orders:export', function (): void {
            doEverything();

            throw new DomainException('Out of stock');
        });
        $kernel->handle(new StringInput('orders:export'), new BufferedOutput);
    } else {
        Schedule::call(function (): void {
            doEverything();

            throw new DomainException('Out of stock');
        })->everyMinute();
        $kernel->handle(new StringInput('schedule:run'), new BufferedOutput);
    }
}

it('writes nothing at all of what is sampled out', function (string $type): void {
    $this->restartBeacon(["sample_{$type}" => 0]);
    config(['cache.default' => 'array']);
    useDatabaseQueue();

    runSampled($type);

    expect("{$this->directory}/spool")->not->toBeDirectory()
        ->and(implode('', $this->logLines()))->toContain('Out of stock')->not->toContain(FaultLog::PREFIX)
        // What it queued was still queued.
        ->and(DB::table('jobs')->count())->toBe(1);
})->with(['requests', 'jobs', 'commands', 'scheduled_tasks']);

it('records those types when only the others are sampled out', function (string $type): void {
    $rates = array_fill_keys(['sample_requests', 'sample_jobs', 'sample_commands', 'sample_scheduled_tasks'], '0');
    $this->restartBeacon([...$rates, "sample_{$type}" => '1']);
    config(['cache.default' => 'array']);
    useDatabaseQueue();

    runSampled($type);

    expect(array_unique(array_column(records($this->directory), 'execution_id')))->toHaveCount(1)
        ->and(recordsOf($this->directory, 'exception'))->toHaveCount(2)
        // The stack of an exception has the name of this test in it.
        ->and(json_encode(array_map(fn (array $record): array => Arr::except($record, 'frames'), records($this->directory))))
        ->not->toContain('sample');
})->with(['requests', 'jobs', 'commands', 'scheduled_tasks']);

it('does not start anew when reporting a sampled-out job runs another', function (): void {
    $this->restartBeacon(['sample_commands' => 0]);
    useDatabase();
    $kernel = useConsoleKernel();
    Artisan::command('orders:export', fn () => throw new DomainException('Out of stock'));
    app(Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(function (DomainException $exception): void {
        SampledJob::dispatchSync();
    });

    $kernel->handle(new StringInput('orders:export'), new BufferedOutput);

    expect("{$this->directory}/spool")->not->toBeDirectory();
});

it('works nothing out for what is sampled out', function (string $type): void {
    $this->restartBeacon(["sample_{$type}" => 0]);
    config(['cache.default' => 'array', 'mail.default' => 'array']);
    useDatabaseQueue();
    Http::fake(['*' => 'ok']);
    $asked = 0;

    // Every record has the time, and the clock is only asked for that.
    $work = function () use (&$asked): void {
        Fakes::$clock = function () use (&$asked): void {
            $asked++;
        };
        doEverything();
        Cache::get('products');
        Http::get('https://example.com/');
        Notification::route('mail', 'zoe@example.com')->notifyNow(new SampledNotification);
        Fakes::$clock = null;
    };

    if ($type === 'requests') {
        useConsoleKernel();
        Artisan::command('orders:inner', fn () => null);
        Route::get('/orders', $work);
        $this->get('/orders')->assertOk();
    } else {
        $kernel = useConsoleKernel();
        Artisan::command('orders:inner', fn () => null);
        Artisan::command('orders:export', $work);
        $kernel->handle(new StringInput('orders:export'), new BufferedOutput);
    }

    expect($asked)->toBe(0)
        // The line, the exception, and nothing about a fault of ours. The rest is a trace.
        ->and(preg_grep('/^\[\d{4}-/', $this->logLines()))->toHaveCount(2)
        ->and("{$this->directory}/spool")->not->toBeDirectory();
})->with(['requests', 'commands']);

it('does not name a job that is sampled out', function (int $rate, string $text): void {
    $this->restartBeacon(['sample_jobs' => $rate]);
    useDatabaseQueue();
    Queue::push(new SampledJob);
    DB::table('jobs')->update(['payload' => str_replace('"displayName":"SampledJob"', '"displayName":"import"', DB::table('jobs')->value('payload'))]);
    $duringTheJob = null;
    Event::listen(JobProcessing::class, function () use (&$duringTheJob): void {
        $duringTheJob = Text::clean('import has timed out.');
    });

    app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0));

    // Once its names are worked out, no text has the other one.
    expect($duringTheJob)->toBe($text);
})->with([[0, 'import has timed out.'], [1, 'SampledJob has timed out.']]);

it('does not read the user of what is sampled out', function (): void {
    $this->restartBeacon(['sample_requests' => 0]);
    $isRead = false;
    Route::get('/hello', function () use (&$isRead): string {
        Auth::setUser(new class(['id' => 1207], $isRead) extends GenericUser
        {
            public function __construct(array $attributes, private bool &$isRead)
            {
                parent::__construct($attributes);
            }

            public function getAuthIdentifier(): int
            {
                $this->isRead = true;

                return 1207;
            }
        });

        return 'hello';
    });

    $this->get('/hello')->assertOk();

    expect($isRead)->toBeFalse();
});

it('passes on the trace of a request that is sampled out', function (): void {
    $this->restartBeacon(['sample_requests' => 0]);
    useDatabaseQueue();
    Route::get('/orders', function (): void {
        Queue::push(new SampledJob);
        Queue::push(new SampledJob);
    });

    $this->get('/orders')->assertOk();
    $sent = tracedId(DB::table('jobs')->value('payload'));
    app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0));
    app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0));

    expect(array_column(recordsOf($this->directory, 'job_attempt'), 'trace_id'))->toBe([$sent, $sent])
        ->and($sent)->toBeUuid();
});

it('writes nothing of what is sampled out and ends fatally', function (): void {
    $base = consoleApplication($this->directory);

    console($base, ['orders:exhaust'], ['LARADAR_SAMPLE_COMMANDS' => '0'])->run();
    console($base, ['jobs:queue', 'exhausts'], ['LARADAR_SAMPLE_COMMANDS' => '0'])->run();
    console($base, ['queue:work', '--stop-when-empty', '--tries=1'], ['LARADAR_SAMPLE_JOBS' => '0'])->run();

    expect("{$this->directory}/spool")->not->toBeDirectory()
        ->and(substr_count(file_get_contents("{$base}/storage/logs/laravel.log"), 'Allowed memory size'))->toBeGreaterThanOrEqual(2);
});

it('writes nothing of a request that is sampled out and ends fatally', function (): void {
    endFatally($this->directory, '/declared-twice/7', environment: ['LARADAR_SAMPLE_REQUESTS' => '0']);

    expect("{$this->directory}/application/storage/laradar")->not->toBeDirectory()
        ->and(file_get_contents("{$this->directory}/application/storage/logs/laravel.log"))->toContain('Cannot redeclare');
});

it('writes nothing of a job that is sampled out and times out', function (string $throws): void {
    $base = consoleApplication($this->directory);
    console($base, ['jobs:queue', 'sleeps'], ['LARADAR_SAMPLE_COMMANDS' => '0'])->run();

    $worker = console($base, ['queue:work', '--stop-when-empty', '--timeout=1', '--tries=1'], ['LARADAR_SAMPLE_JOBS' => '0', 'THROW_ON_TIMEOUT' => $throws]);
    rescue(fn () => $worker->run(), report: false);

    expect("{$this->directory}/spool")->not->toBeDirectory();
})->with(['killed' => '', 'thrown' => '1']);

it('writes nothing at the end of a background task that was sampled out', function (): void {
    console(consoleApplication($this->directory), ['schedule:run'], ['SCHEDULE' => 'behind', 'LARADAR_SAMPLE_SCHEDULED_TASKS' => '0'])->run();

    // Commands decide for themselves. Each task announces its end right after its command.
    awaitRecords($this->directory, 'command', 4);
    sleep(2);

    expect(recordsOf($this->directory, 'command'))->toHaveCount(4)
        ->and(recordsOf($this->directory, 'scheduled_task'))->toBe([]);
});

it('keeps to the decision that was made when a background task was started', function (): void {
    $this->restartBeacon([]);
    $task = Schedule::command('orders:export')->everyMinute()->runInBackground();
    $task->exitCode = 0;
    Context::addHidden('laradar_task', '');

    event(new ScheduledBackgroundTaskFinished($task));

    expect("{$this->directory}/spool")->not->toBeDirectory();
});

it('records a share of the executions', function (): void {
    $faults = new FaultLog("{$this->directory}/spool");
    $recorder = new Recorder(spoolWriter("{$this->directory}/spool"), $faults, new Redactor, ['request' => 0.5]);
    mt_srand(7);
    $next = mt_rand();
    mt_srand(7);
    $recorded = 0;

    for ($started = 0; $started < 1000; $started++) {
        $recorder->start('request', '', null);
        $recorded += (int) $recorder->isRecording();
    }

    expect($recorded)->toBeGreaterThan(400)->toBeLessThan(600)
        // The numbers of an application that seeds its own stay the same.
        ->and(mt_rand())->toBe($next);
});

it('records everything when the share is not one', function (mixed $rate): void {
    $this->restartBeacon(['sample_requests' => $rate]);
    Route::get('/hello', fn () => 'hello');

    for ($request = 0; $request < 5; $request++) {
        $this->get('/hello')->assertOk();
    }

    expect(records($this->directory))->toHaveCount(5);
})->with(['2', '-1', 'abc', '', null, true, 1]);
