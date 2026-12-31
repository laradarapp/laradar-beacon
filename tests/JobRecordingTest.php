<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Jobs\Job as QueueJob;
use Illuminate\Queue\Jobs\RedisJob;
use Illuminate\Queue\Jobs\SqsJob;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\RedisQueue;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laradar\Beacon\FaultLog;
use Laradar\Beacon\Tests\Fakes;
use Laradar\Beacon\Text;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function Illuminate\Support\defer;

beforeEach(function (): void {
    useDatabaseQueue();
    $this->enableBeacon();
});

afterEach(fn () => Text::forgetJob());

it('records each attempt once, with its outcome', function (Closure $handle, string $outcome, bool $throws, int $attemptsBefore = 0): void {
    dispatch(new RecordedJob($handle, tries: 2));
    DB::table('jobs')->update(['attempts' => $attemptsBefore]);

    runNextJob();

    $attempts = recordsOf($this->directory, 'job_attempt');
    $exceptions = recordsOf($this->directory, 'exception');

    expect(array_column($attempts, 'outcome'))->toBe([$outcome])
        ->and(array_column($exceptions, 'handled'))->toBe($throws ? [false] : [])
        // Laravel reports the exception after the attempt, and it is part of it all the same.
        ->and(array_unique(array_column(records($this->directory), 'execution_id')))->toHaveCount(1)
        ->and(array_column(recordsOf($this->directory, 'log'), 'execution_type'))->toBe($throws ? ['job'] : []);
})->with([
    'processed' => [fn () => null, 'processed', false],
    'released by itself' => [fn (RecordedJob $job) => $job->release(60), 'released', false],
    'released after an exception' => [fn () => throw new DomainException('Out of stock'), 'released', true],
    'failed at the last attempt' => [fn () => throw new DomainException('Out of stock'), 'failed', true, 1],
    'failed by itself' => [fn (RecordedJob $job) => $job->fail('Out of stock'), 'failed', false],
    'over its attempts' => [fn () => null, 'failed', true, 2],
    'released by itself, then an exception' => [fn (RecordedJob $job) => $job->release(60) ?? throw new DomainException('Out of stock'), 'released', true],
    'deleted by itself, then an exception' => [fn (RecordedJob $job) => $job->job->delete() ?? throw new DomainException('Out of stock'), 'failed', true],
]);

it('records the fields and types of the format', function (): void {
    Route::get('/order', function (): string {
        dispatch(new RecordedJob(fn () => Fakes::$elapsed += 3_000_000_000));

        return 'ordered';
    });

    $this->get('/order')->assertOk();
    runNextJob();

    $queued = recordsOf($this->directory, 'queued_job')[0];
    $attempt = recordsOf($this->directory, 'job_attempt')[0];
    $request = recordsOf($this->directory, 'request')[0];

    expect(array_map(gettype(...), $queued))->toBe(specifiedTypes('queued_job'))
        ->and(array_map(gettype(...), $attempt))->toBe(specifiedTypes('job_attempt'))
        ->and($queued)->toMatchArray(['class' => 'RecordedJob', 'queue' => 'default'])
        ->and($queued['job_id'])->toBeUuid()
        ->and(array_intersect_key($attempt, array_flip(['job_id', 'class', 'queue'])))
        ->toBe(array_intersect_key($queued, array_flip(['job_id', 'class', 'queue'])))
        ->and($attempt['duration'])->toBeGreaterThanOrEqual(3_000_000)->toBeLessThan(4_000_000)
        ->and($attempt['timestamp'] + $attempt['duration'])->toBeGreaterThanOrEqual($queued['timestamp'])
        // One trace, two executions.
        ->and($queued['execution_id'])->toBe($request['execution_id'])->not->toBe($attempt['execution_id'])
        ->and(array_unique([$queued['trace_id'], $request['trace_id'], $attempt['trace_id']]))->toHaveCount(1);
});

it('records the number of each attempt', function (): void {
    dispatch(new RecordedJob(fn (RecordedJob $job) => $job->release(), tries: 3));
    runNextJob();
    runNextJob();
    dispatch_sync(new RecordedJob(fn () => null));

    expect(array_column(recordsOf($this->directory, 'job_attempt'), 'attempt'))->toBe([1, 2, 1]);
});

it('knows the number of an attempt from what a queue handed out', function (Job $job): void {
    event(new JobProcessing('other', $job));
    event(new JobProcessed('other', $job));
    event(new JobAttempted('other', $job));

    expect(array_column(recordsOf($this->directory, 'job_attempt'), 'attempt'))->toBe([3]);
})->with([
    // Any call of either client fails the test.
    'Redis, which counts the attempts before this one' => [function (): Job {
        $body = '{"uuid":"1","job":"App\\\\Jobs\\\\Other","attempts":2}';

        return new RedisJob(app(), Mockery::mock(RedisQueue::class), $body, $body, 'redis', 'default');
    }],
    // The class of this client is not installed.
    'SQS, which counts this one too' => [fn (): Job => new SqsJob(app(), Mockery::mock('Aws\Sqs\SqsClient'), [
        'MessageId' => '1',
        'Body' => '{"uuid":"1","job":"App\\\\Jobs\\\\Other"}',
        'Attributes' => ['ApproximateReceiveCount' => '3'],
    ], 'sqs', 'default')],
]);

it('records an attempt without its number when that cannot be known', function (Job $job, int $faults): void {
    event(new JobProcessing('other', $job));
    event(new JobProcessed('other', $job));
    event(new JobAttempted('other', $job));

    $attempts = recordsOf($this->directory, 'job_attempt');

    expect($attempts)->toHaveCount(1)
        ->and($attempts[0])->not->toHaveKey('attempt')
        ->toMatchArray(['class' => 'App\\Jobs\\Other', 'outcome' => 'processed', 'execution_name' => 'App\\Jobs\\Other'])
        ->and(preg_grep('/'.preg_quote(FaultLog::PREFIX, '/').'/', $this->logLines()))->toHaveCount($faults);
})->with([
    'a queue that would have to be asked' => [fn (): Job => new class extends QueueJob implements Job
    {
        public function __construct()
        {
            $this->container = app();
            $this->connectionName = 'sync';
            $this->queue = 'default';
        }

        public function getJobId(): string
        {
            return '1';
        }

        public function getRawBody(): string
        {
            return '{"uuid":"1","job":"App\\\\Jobs\\\\Other"}';
        }

        public function attempts(): never
        {
            throw new LogicException('Never ask.');
        }
    }, 0],
    'a known one that fails' => [fn (): Job => new class(app(), '{"uuid":"1","job":"App\\\\Jobs\\\\Other"}', 'sync', 'sync') extends SyncJob
    {
        public function attempts(): never
        {
            throw new LogicException('Not this time.');
        }
    }, 1],
]);

it('writes the records of a job before the worker goes on', function (): void {
    dispatch(new RecordedJob(fn () => DB::select("select 'inside'")));
    Event::listen(JobAttempted::class, function (): void {
        $this->written = count(glob("{$this->directory}/spool/ready/*"));
    });

    runNextJob();
    // As a worker does while it waits.
    DB::select("select 'outside'");
    Log::info('Outside');
    report(new DomainException('Outside'));

    expect($this->written)->toBe(1)
        ->and(array_column(recordsOf($this->directory, 'query'), 'sql'))->toContain("select 'inside'")->not->toContain("select 'outside'")
        ->and(array_column(records($this->directory), 'type'))->not->toContain('log')->not->toContain('exception');
});

it('keeps the log line of a job although reporting it ran another', function (): void {
    dispatch(new RecordedJob(fn () => throw new DomainException('Out of stock'), tries: 1));
    app(ExceptionHandler::class)->reportable(function (DomainException $exception): void {
        dispatch_sync(new RecordedJob(fn () => DB::select("select 'reporting'")));
    });

    runNextJob();

    $attempts = recordsOf($this->directory, 'job_attempt');

    expect($attempts)->toHaveCount(1)
        ->and(array_column(recordsOf($this->directory, 'log'), 'execution_id'))->toBe([$attempts[0]['execution_id']])
        ->and(spoolBytes($this->directory))->not->toContain("select 'reporting'");
});

it('records an attempt once when its alarm goes off at its very end', function (): void {
    // Laravel runs deferred callbacks after the outcome is known, and before the attempt is recorded.
    dispatch(new RecordedJob(function (RecordedJob $job): void {
        $timedOut = new JobTimedOut('database', $job->job);
        defer(fn () => event($timedOut));
        // As during a rest between two jobs.
        $this->late = $timedOut;
    }));

    runNextJob();
    $written = recordsOf($this->directory, 'job_attempt');
    event($this->late);

    expect(array_column($written, 'outcome'))->toBe(['processed'])
        ->and(recordsOf($this->directory, 'job_attempt'))->toBe($written);
});

it('records an attempt whose alarm goes off while the package reads the user', function (): void {
    dispatch(new RecordedJob(function (RecordedJob $job): void {
        Auth::setUser(new class($job->job) extends GenericUser
        {
            public function __construct(private ?object $job)
            {
                parent::__construct([]);
            }

            public function getAuthIdentifier(): int
            {
                [$job, $this->job] = [$this->job, null];
                $job && event(new JobTimedOut('database', $job));

                return 1207;
            }
        });

        report(new DomainException('Out of stock'));
    }));

    runNextJob();

    expect(array_column(recordsOf($this->directory, 'job_attempt'), 'outcome'))->toBe(['released'])
        ->and(recordsOf($this->directory, 'user')[0]['id'])->toBe('1207');
});

it('keeps to the first outcome that is announced', function (): void {
    dispatch(new RecordedJob(fn (RecordedJob $job) => $job->release()));
    // Laravel then fails the job, although it released itself.
    Event::listen(JobProcessed::class, fn () => throw new DomainException('Out of stock'));
    $hasFailed = false;
    Event::listen(JobFailed::class, function () use (&$hasFailed): void {
        $hasFailed = true;
    });

    runNextJob(maxTries: 1);

    expect(array_column(recordsOf($this->directory, 'job_attempt'), 'outcome'))->toBe(['released'])
        ->and($hasFailed)->toBeTrue();
});

it('takes nothing for a failed job once the worker has moved on', function (): void {
    dispatch(new RecordedJob(fn () => throw new DomainException('Out of stock'), tries: 1));
    runNextJob();
    // There is no other job, but the worker looked for one.
    runNextJob();

    Log::info('Outside');
    report(new DomainException('Outside'));

    expect(array_column(recordsOf($this->directory, 'exception'), 'message'))->toBe(['Out of stock'])
        ->and(array_column(recordsOf($this->directory, 'log'), 'message'))->toBe(['Out of stock']);
});

it('shares nothing between the jobs of one worker', function (): void {
    foreach (['alice', 'bob'] as $name) {
        dispatch(new RecordedJob(function () use ($name): void {
            Auth::setUser((new User)->forceFill(['id' => $name, 'name' => $name]));
            Log::info($name);

            throw new DomainException($name);
        }));
    }
    dispatch(new RecordedJob(fn () => Log::info('guest')));
    dispatch(new RecordedJob(fn () => throw new DomainException('guest')));

    foreach (range(1, 4) as $ignored) {
        runNextJob();
    }

    $executions = [];

    foreach (records($this->directory) as $record) {
        $executions[$record['execution_id']][] = $record;
    }

    [$alice, $bob, $quiet, $guest] = array_values($executions);
    $types = fn (array $records): array => array_values(array_diff(array_column($records, 'type'), ['query']));

    expect($executions)->toHaveCount(4)
        ->and(array_unique(array_column(records($this->directory), 'trace_id')))->toHaveCount(4)
        ->and($types($alice))->toBe(['log', 'job_attempt', 'user', 'exception', 'log'])
        ->and(json_encode($alice))->toContain('alice')->not->toContain('bob')
        ->and($types($bob))->toBe(['log', 'job_attempt', 'user', 'exception', 'log'])
        ->and(json_encode($bob))->toContain('bob')->not->toContain('alice')
        ->and($types($quiet))->toBe(['log', 'job_attempt'])
        ->and($types($guest))->toBe(['job_attempt', 'exception', 'log'])
        ->and(json_encode($guest))->not->toContain('bob');
});

it('records a job that runs at once as part of the request', function (string $connection, bool $throws): void {
    Route::get('/order', function () use ($connection, $throws): string {
        rescue(fn () => Queue::connection($connection)->push(new RecordedJob(function () use ($throws): void {
            DB::select("select 'inside'");
            throw_if($throws, new DomainException('Out of stock'));
        })), report: false);

        return 'ordered';
    });

    $this->get('/order')->assertOk();

    $records = records($this->directory);

    expect(array_column($records, 'type'))->toBe(['query', 'job_attempt', 'request'])
        ->and($records[1])->toMatchArray(['class' => 'RecordedJob', 'queue' => 'sync', 'outcome' => $throws ? 'failed' : 'processed'])
        ->and(array_unique(array_column($records, 'execution_id')))->toHaveCount(1);
})->with([
    'sync' => ['sync', false],
    'sync, throwing' => ['sync', true],
    'deferred' => ['deferred', false],
]);

it('records a job within a job as part of it', function (): void {
    dispatch(new RecordedJob(fn () => dispatch_sync(new RecordedJob(fn () => DB::select("select 'inside'")))));

    runNextJob();

    $attempts = recordsOf($this->directory, 'job_attempt');

    expect(array_column($attempts, 'queue'))->toBe(['sync', 'default'])
        ->and(array_unique(array_column(records($this->directory), 'execution_id')))->toHaveCount(1);
});

it('keeps the trace id out of the log lines of a job', function (): void {
    Context::add('order', 7);
    Route::get('/order', function (): string {
        dispatch(new RecordedJob(fn () => Log::info('Inside')));

        return 'ordered';
    });

    $this->get('/order')->assertOk();
    runNextJob();

    $log = recordsOf($this->directory, 'log')[0];

    expect($log)->toMatchArray(['message' => 'Inside', 'execution_type' => 'job', 'execution_name' => 'RecordedJob'])
        ->and($log['trace_id'])->toBe(recordsOf($this->directory, 'request')[0]['trace_id'])
        ->and($this->logLines()[0])->toContain('Inside', '{"order":7}')->not->toContain($log['trace_id']);
});

it('passes over a trace id that is none', function (): void {
    dispatch(new RecordedJob(fn () => null));
    $payload = json_decode(DB::table('jobs')->value('payload'), true);
    $payload['illuminate:log:context'] = ['data' => [], 'hidden' => ['laradar_trace_id' => serialize('"}')]];
    DB::table('jobs')->update(['payload' => json_encode($payload)]);

    runNextJob();

    expect(recordsOf($this->directory, 'job_attempt')[0]['trace_id'])->toBeUuid();
});

it('still records everything else when attempts are ignored', function (): void {
    $this->restartBeacon(['ignore' => 'job_attempt, queued_job']);
    useDatabaseQueue();
    Route::get('/order', function (): string {
        dispatch(new RecordedJob(fn () => DB::select("select 'inside'")));

        return 'ordered';
    });

    $this->get('/order')->assertOk();
    runNextJob();

    $inside = array_values(array_filter(records($this->directory), fn (array $record): bool => ($record['sql'] ?? '') === "select 'inside'"));

    expect(array_diff(array_column(records($this->directory), 'type'), ['query', 'request']))->toBe([])
        ->and($inside)->toHaveCount(1)
        ->and($inside[0]['execution_id'])->not->toBe(recordsOf($this->directory, 'request')[0]['execution_id']);
});

it('records no text that the application calls a job by', function (Closure $queue): void {
    $queue();
    // Without a run of their own, which might record the marker by its own doing.
    DB::table('jobs')->update(['attempts' => 9]);

    runNextJob(maxTries: 1);

    $attempt = recordsOf($this->directory, 'job_attempt')[0];

    expect($attempt['outcome'])->toBe('failed')
        ->and(recordsOf($this->directory, 'exception')[0])->toMatchArray([
            'class' => MaxAttemptsExceededException::class,
            'message' => "{$attempt['class']} has been attempted too many times.",
        ])
        ->and(array_column(recordsOf($this->directory, 'log'), 'message'))->toContain("{$attempt['class']} has been attempted too many times.")
        ->and(spoolBytes($this->directory))->not->toContain('marker')
        // The application's own log has it, so there was something to keep out.
        ->and(implode('', $this->logLines()))->toContain('marker');
})->with([
    'a display name' => [fn () => dispatch(new NamedJob)],
    'the name of a closure' => [fn () => dispatch(fn () => null)->name('marker')],
    'the options of a command' => [fn () => Artisan::queue('orders:export marker --token=marker')],
]);

it('records no such text where the application copies the message of a failure', function (Closure $queue): void {
    Queue::failing(function (JobFailed $event): void {
        $message = $event->exception->getMessage();
        Log::error("Job failed: {$message}", ['json' => json_encode([$message]), 'trace' => (string) $event->exception]);
    });
    app(ExceptionHandler::class)->reportable(fn (MaxAttemptsExceededException $exception) => Log::error("Reported: {$exception->getMessage()}") ?? null);
    $queue();
    DB::table('jobs')->update(['attempts' => 9]);

    runNextJob(maxTries: 1);

    $class = recordsOf($this->directory, 'job_attempt')[0]['class'];
    $messages = array_column(recordsOf($this->directory, 'log'), 'message');

    expect($messages)->toContain("Job failed: {$class} has been attempted too many times.", "Reported: {$class} has been attempted too many times.")
        ->and(spoolBytes($this->directory))->not->toContain('marker')
        ->and(implode('', $this->logLines()))->toContain('Job failed: ', 'Reported: ', 'marker');

    // The name belongs to that job alone.
    dispatch(new RecordedJob(fn () => Log::info('import "all" for 7/marker has timed out.')));
    runNextJob();

    expect(array_column(recordsOf($this->directory, 'log'), 'message'))->toContain('import "all" for 7/marker has timed out.');
})->with([
    'a display name' => [fn () => dispatch(new NamedJob)],
    'the name of a closure' => [fn () => dispatch(fn () => null)->name('marker')],
    'the options of a command' => [fn () => Artisan::queue('orders:export marker --token=marker')],
]);

it('records what a job itself logs about its failure', function (): void {
    dispatch(new NamedJob);
    DB::table('jobs')->update(['attempts' => 9]);

    runNextJob(maxTries: 1);

    // The first is what its failed() writes, and the other the report.
    expect(array_column(recordsOf($this->directory, 'log'), 'message'))->toBe([
        'In failed(): NamedJob has been attempted too many times.',
        'NamedJob has been attempted too many times.',
    ])
        ->and(spoolBytes($this->directory))->not->toContain('marker');
});

it('records a word as it is although a job is called by it', function (string $displayName): void {
    dispatch(new WordJob);
    DB::table('jobs')->update(['payload' => str_replace(
        '"displayName":"WordJob"',
        json_encode('displayName').':'.json_encode($displayName),
        DB::table('jobs')->value('payload'),
    )]);

    runNextJob();

    expect(recordsOf($this->directory, 'job_attempt')[0]['class'])->toBe('WordJob')
        ->and(array_column(recordsOf($this->directory, 'query'), 'sql'))->toContain('select 42 as orders')
        ->and(array_column(recordsOf($this->directory, 'cache_event'), 'key'))->toContain('orders:42', 'orders has timed out.')
        ->and(recordsOf($this->directory, 'log')[0])->toMatchArray(['message' => 'The orders of 42 were exported', 'context' => ['orders' => 'the 42 orders']])
        ->and(recordsOf($this->directory, 'exception')[0])->toMatchArray(['class' => 'ExportOfordersFailed', 'message' => 'No orders for 42']);
})->with(['orders', 'e', '42']);

it('records nothing of a display name that is longer than what is read of a text', function (): void {
    $displayName = str_repeat('marker ', 12_000);
    Text::renameJob(1, $displayName, 'SyncStock');

    expect(Text::clean("Job failed: {$displayName} has timed out. Sorry", 8192))->toBe('Job failed: SyncStock has timed out. Sorry')
        ->and(Text::clean((string) json_encode(["{$displayName} has been attempted too many times."])))
        ->toBe('["SyncStock has been attempted too many times."]');
});

it('names the right job when the display name of one ends with that of another', function (): void {
    Text::renameJob(1, 'orders', 'SyncStock');
    Text::renameJob(2, 'marker orders', 'ExportOrders');

    expect(Text::clean('marker orders has timed out. orders has timed out.'))->toBe('ExportOrders has timed out. SyncStock has timed out.');
});

it('keeps the text of a line that was logged before a job of that name', function (): void {
    Route::get('/hello', function (): string {
        // Everything that waits is written while the job runs, because the first line waits for so long.
        Event::listen(JobProcessing::class, function (): void {
            Fakes::$elapsed = 6_000_000_000;
            Log::info('Written.');
        });
        Log::info('import "all" for 7/marker has timed out.');
        dispatch_sync(new NamedJob);

        return 'hello';
    });

    $this->get('/hello')->assertOk();

    expect(array_column(recordsOf($this->directory, 'log'), 'message'))->toBe(['import "all" for 7/marker has timed out.', 'Written.'])
        ->and(glob("{$this->directory}/spool/ready/*"))->toHaveCount(2);
});

it('forgets the display name of a job within another when it is over', function (): void {
    dispatch(new RecordedJob(function (): void {
        dispatch_sync(new NamedJob);
        Log::info('import "all" for 7/marker has timed out.');
    }));

    runNextJob();

    expect(recordsOf($this->directory, 'log')[0]['message'])->toBe('import "all" for 7/marker has timed out.')
        ->and(Text::clean('import "all" for 7/marker has timed out.'))->toBe('import "all" for 7/marker has timed out.');
});

it('records only the attempts of a batch on a database queue', function (): void {
    // Laravel inserts such jobs together and announces none of them as queued.
    Schema::create('job_batches', function ($table): void {
        $table->string('id')->primary();
        $table->string('name');
        foreach (['total_jobs', 'pending_jobs', 'failed_jobs'] as $column) {
            $table->integer($column);
        }
        $table->longText('failed_job_ids');
        $table->mediumText('options')->nullable();
        foreach (['cancelled_at', 'created_at', 'finished_at'] as $column) {
            $table->integer($column)->nullable();
        }
    });
    config(['queue.batching.database' => 'memory']);
    Route::get('/order', function (): string {
        Bus::batch([new RecordedJob(fn () => null), new RecordedJob(fn () => null)])->dispatch();

        return 'ordered';
    });

    $this->get('/order')->assertOk();
    runNextJob();
    runNextJob();

    expect(recordsOf($this->directory, 'job_attempt'))->toHaveCount(2)
        ->and(recordsOf($this->directory, 'queued_job'))->toBe([]);
});

it('records a job in the background as part of the process that runs it', function (): void {
    $kernel = useConsoleKernel();
    Artisan::command('invoke:closure', fn () => Queue::connection('sync')->push(new RecordedJob(fn () => null)));

    $kernel->handle(new StringInput('invoke:closure'), new BufferedOutput);

    expect(array_column(records($this->directory), 'type'))->toBe(['job_attempt', 'command'])
        ->and(array_unique(array_column(records($this->directory), 'execution_id')))->toHaveCount(1);
});

/**
 * Do what a worker does with the next job.
 */
function runNextJob(int $maxTries = 3): void
{
    app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0, maxTries: $maxTries));
}

final class RecordedJob implements ShouldQueue
{
    use Batchable, Queueable;

    /** @var list<Closure> Kept here, because a closure of a test cannot be serialised */
    private static array $handlers = [];

    private readonly int $handler;

    public function __construct(Closure $handle, public ?int $tries = null)
    {
        $this->handler = array_push(self::$handlers, $handle) - 1;
    }

    public function handle(): void
    {
        self::$handlers[$this->handler]($this);
    }
}

final class NamedJob implements ShouldQueue
{
    use Queueable;

    public function displayName(): string
    {
        return 'import "all" for 7/marker';
    }

    public function handle(): void {}

    public function failed(Throwable $exception): void
    {
        Log::error("In failed(): {$exception->getMessage()}");
    }
}

final class WordJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        DB::select('select 42 as orders');
        Cache::get('orders:42');
        // Not free text, so not even where it reads like Laravel's message.
        Cache::get('orders has timed out.');
        Log::info('The orders of 42 were exported', ['orders' => 'the 42 orders']);
        report(new ExportOfordersFailed('No orders for 42'));
    }
}

final class ExportOfordersFailed extends Exception {}
