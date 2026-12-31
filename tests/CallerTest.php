<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Mail\Message;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule;
use Laradar\Beacon\CacheRecorder;
use Laradar\Beacon\FaultLog;
use Laradar\Beacon\QueryRecorder;
use Laradar\Beacon\Recorder;
use Laradar\Beacon\Redactor;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** The types that say which execution made them, besides `log`. */
const CALLED_TYPES = ['query', 'outgoing_request', 'exception', 'cache_event', 'queued_job', 'job_attempt', 'mail', 'notification'];

final class InnerJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void {}
}

final class CallingJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        useEverything();
    }
}

final class ThrowingJob implements ShouldQueue
{
    use Queueable;

    public function handle(): never
    {
        throw new DomainException('Out of stock');
    }
}

final class CallingNotification extends BaseNotification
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

final class QueryingMiddleware
{
    public function handle(mixed $request, Closure $next): mixed
    {
        DB::select('select 1');
        report(new DomainException('Before any route.'));

        return $next($request);
    }
}

/** At least one record of each of those types, and a log line. */
function useEverything(): void
{
    DB::select('select 1');
    Http::get('https://example.com/');
    report(new DomainException('Out of stock'));
    Cache::get('products');
    Log::info('A line.');
    Queue::connection('database')->push(new InnerJob);
    InnerJob::dispatchSync();
    Mail::raw('A message.', fn (Message $message) => $message->to('zoe@example.com'));
    Notification::route('mail', 'zoe@example.com')->notifyNow(new CallingNotification);
}

/**
 * What each record of a type says of the execution that made it, once each.
 *
 * @return list<array{string|null, string|null}>
 */
function callersOf(string $directory, string $type): array
{
    return array_values(array_unique(array_map(
        fn (array $record): array => [$record['execution_type'] ?? null, $record['execution_name'] ?? null],
        recordsOf($directory, $type),
    ), SORT_REGULAR));
}

beforeEach(function (): void {
    useDatabaseQueue();
    $this->enableBeacon();
    config(['cache.default' => 'array', 'mail.default' => 'array']);
    Http::fake();
});

it('says in every record which execution made it, as the log lines do', function (string $type, string $name): void {
    $kernel = useConsoleKernel();

    match ($type) {
        'request' => Route::get('/orders/{order}', fn () => useEverything() ?? 'orders'),
        'job' => Queue::push(new CallingJob),
        'command' => Artisan::command('orders:export', fn () => useEverything()),
        'scheduled_task' => Schedule::call(fn () => useEverything())->everyMinute()->name($name),
    };
    match ($type) {
        'request' => $this->get('/orders/7')->assertOk(),
        'job' => app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0)),
        'command' => $kernel->handle(new StringInput('orders:export'), new BufferedOutput),
        'scheduled_task' => $kernel->handle(new StringInput('schedule:run'), new BufferedOutput),
    };

    expect(callersOf($this->directory, 'log'))->toBe([[$type, $name]]);

    foreach (CALLED_TYPES as $called) {
        expect(callersOf($this->directory, $called))->toBe([[$type, $name]], $called);

        foreach (recordsOf($this->directory, $called) as $record) {
            // After every other field.
            expect(array_slice(array_keys($record), -2))->toBe(['execution_type', 'execution_name'], $called);
        }
    }

    foreach (['request', 'command', 'scheduled_task', 'user'] as $other) {
        expect(array_merge([], ...array_map(array_keys(...), recordsOf($this->directory, $other))))->not->toContain('execution_type');
    }

    expect($this->logLines())->each->not->toContain(FaultLog::PREFIX);
})->with([
    ['request', 'GET /orders/{order}'],
    ['job', 'CallingJob'],
    ['command', 'orders:export'],
    // It must not break the line.
    ['scheduled_task', 'Größe "x" \\ / of the stock'],
]);

it('names the route for a query that came before it was known, but not for an exception', function (): void {
    $this->app->make(Kernel::class)->pushMiddleware(QueryingMiddleware::class);
    Route::get('/orders', fn () => 'orders');

    $this->get('/orders')->assertOk();
    $this->get('/unknown')->assertNotFound();

    expect(array_column(recordsOf($this->directory, 'query'), 'execution_name'))->toBe(['GET /orders', ''])
        ->and(callersOf($this->directory, 'exception'))->toBe([['request', '']]);
});

it('never gives a request the caller of an earlier one', function (): void {
    foreach (['orders', 'users'] as $path) {
        Route::get("/{$path}", fn () => DB::select('select 1') ? $path : '');
        $this->get("/{$path}")->assertOk();
    }

    expect(array_column(recordsOf($this->directory, 'query'), 'execution_name'))->toBe(['GET /orders', 'GET /users']);
});

it('names an execution in an exception that is reported after its end', function (): void {
    $kernel = useConsoleKernel();
    Queue::push(new ThrowingJob);
    app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0, maxTries: 1));
    Artisan::command('orders:export', fn () => throw new DomainException('Out of stock'));
    $kernel->handle(new StringInput('orders:export'), new BufferedOutput);

    expect(callersOf($this->directory, 'exception'))->toBe([['job', 'ThrowingJob'], ['command', 'orders:export']]);
});

it('records everything without a caller when the name cannot be found out', function (): void {
    $faults = new FaultLog("{$this->directory}/spool");
    $recorder = new Recorder(spoolWriter("{$this->directory}/separate"), $faults, new Redactor);
    $asked = 0;
    $recorder->start('command', function () use (&$asked): never {
        $asked++;

        throw new LogicException('No name.');
    }, null);

    foreach (range(1, 3) as $number) {
        (new QueryRecorder($recorder, $faults))->queryExecuted(new QueryExecuted("select {$number}", [], 1.0, DB::connection()));
        (new CacheRecorder($recorder, $faults))->cacheUsed(new CacheMissed('array', "key:{$number}"));
        $recorder->add('mail', $number, ['duration' => 1, 'class' => '']);
    }

    $recorder->finish();

    $lines = file(glob("{$this->directory}/separate/ready/*")[0]);
    $records = array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);

    expect(array_count_values(array_column($records, 'type')))->toEqual(['query' => 3, 'cache_event' => 3, 'mail' => 3])
        ->and(array_merge(...array_map(array_keys(...), $records)))->not->toContain('execution_type')
        // One fault, and not one for each record.
        ->and($asked)->toBe(1)
        ->and(preg_grep('/'.preg_quote(FaultLog::PREFIX, '/').'LogicException/', $this->logLines()))->toHaveCount(1);
});
