<?php

declare(strict_types=1);

use Illuminate\Queue\TimeoutExceededException;
use Symfony\Component\Process\Exception\ProcessSignaledException;

beforeEach(function (): void {
    $this->base = consoleApplication($this->directory);
});

it('records a job that times out once', function (string $does, int $tries, bool $throws, string $outcome): void {
    console($this->base, ['jobs:queue', $does])->run();

    $worker = console($this->base, work($tries), $throws ? ['THROW_ON_TIMEOUT' => '1'] : []);
    $signal = rescue(fn (): bool => $worker->run()->successful(), fn (ProcessSignaledException $killed): int => $killed->getSignal(), report: false);

    $attempts = recordsOf($this->directory, 'job_attempt');
    $attempt = end($attempts);
    $exceptions = recordsOf($this->directory, 'exception');

    expect($signal)->toBe($throws ? true : SIGKILL)
        ->and(array_column($attempts, 'outcome'))->toBe($does === 'sleeps within' ? ['failed', $outcome] : [$outcome])
        ->and($attempt['queue'])->toBe('default')
        ->and($attempt['duration'])->toBeGreaterThanOrEqual(900_000)->toBeLessThan(9_000_000)
        ->and(array_unique(array_column($attempts, 'execution_id')))->toHaveCount(1)
        // The user as after a fatal error, and nothing that the job did is lost.
        ->and(recordsOf($this->directory, 'user')[0])->toMatchArray(['id' => '1207', 'execution_id' => $attempt['execution_id']])
        ->and(array_column(recordsOf($this->directory, 'query'), 'sql'))->toContain('select 1')
        ->and(array_column($exceptions, 'class'))->toBe($throws ? [TimeoutExceededException::class] : []);

    foreach ($exceptions as $exception) {
        expect($exception)->toMatchArray(['message' => 'ConsoleJob has timed out.', 'handled' => false, 'execution_id' => $attempt['execution_id']]);
    }
})->with([
    'killed' => ['sleeps', 2, false, 'released'],
    'killed at its last attempt' => ['sleeps', 1, false, 'failed'],
    'killed while it runs another' => ['sleeps within', 2, false, 'released'],
    'thrown at its last attempt' => ['sleeps', 1, true, 'failed'],
    'thrown while it runs another' => ['sleeps within', 1, true, 'failed'],
]);

it('records a job once when its timeout is thrown and it will run again', function (): void {
    console($this->base, ['jobs:queue', 'sleeps'])->run();

    // Released without a delay, so one more attempt follows at once.
    console($this->base, work(2), ['THROW_ON_TIMEOUT' => '1'])->run();

    $attempts = recordsOf($this->directory, 'job_attempt');

    expect(array_column($attempts, 'outcome'))->toBe(['released', 'failed'])
        ->and($attempts[0]['execution_id'])->not->toBe($attempts[1]['execution_id'])
        ->and(array_column(recordsOf($this->directory, 'exception'), 'execution_id'))->toBe(array_column($attempts, 'execution_id'));
});

it('records nothing of the command line of a queued command that times out', function (): void {
    console($this->base, ['jobs:queue-command'])->run();

    console($this->base, work(1), ['THROW_ON_TIMEOUT' => '1'])->run();

    expect(recordsOf($this->directory, 'job_attempt')[0])->toMatchArray(['class' => 'orders:sleep', 'outcome' => 'failed'])
        ->and(recordsOf($this->directory, 'exception')[0]['message'])->toBe('orders:sleep has timed out.')
        ->and(recordsOf($this->directory, 'log')[0]['message'])->toBe('orders:sleep has timed out.')
        ->and(spoolBytes($this->directory))->not->toContain('marker')
        ->and(file_get_contents("{$this->base}/storage/logs/laravel.log"))->toContain('marker');
});

it('records an attempt that a fatal error ends', function (string $does, array $outcomes): void {
    console($this->base, ['jobs:queue', $does])->run();

    console($this->base, work(1))->run();

    $attempts = recordsOf($this->directory, 'job_attempt');

    expect(array_column($attempts, 'outcome'))->toBe($outcomes)
        ->and(recordsOf($this->directory, 'exception')[0])->toMatchArray(['handled' => false, 'execution_id' => $attempts[0]['execution_id']])
        ->and(array_unique(array_column($attempts, 'execution_id')))->toHaveCount(1);
})->with([
    'in a worker' => ['exhausts', ['released']],
    'in a job within' => ['exhausts within', ['failed', 'released']],
]);

it('writes every job of a worker that goes on waiting', function (): void {
    console($this->base, ['jobs:queue', 'signs in', 'second', 'third', 'fourth', 'fifth'])->run();
    $worker = console($this->base, ['queue:work', '--sleep=1'])->start();

    for ($waited = 0; $waited < 300 && count(recordsOf($this->directory, 'job_attempt')) < 5; $waited++) {
        usleep(100_000);
    }

    $isRunning = $worker->running();
    $worker->signal(SIGTERM);
    $worker->wait();

    $attempts = recordsOf($this->directory, 'job_attempt');

    expect($isRunning)->toBeTrue()
        ->and(array_column($attempts, 'outcome'))->toBe(array_fill(0, 5, 'processed'))
        ->and(array_unique(array_column($attempts, 'execution_id')))->toHaveCount(5)
        ->and(array_column(recordsOf($this->directory, 'user'), 'execution_id'))->toBe([$attempts[0]['execution_id']])
        // The command that queued them started the trace, and the worker is no execution of its own.
        ->and(array_unique(array_column(records($this->directory), 'trace_id')))->toHaveCount(1)
        ->and(array_column(recordsOf($this->directory, 'command'), 'name'))->toBe(['jobs:queue']);
});

it('records a job on the background connection in the process that runs it', function (): void {
    console($this->base, ['jobs:queue', 'second', '--connection=background'])->run();

    for ($waited = 0; $waited < 300 && count(recordsOf($this->directory, 'command')) < 2; $waited++) {
        usleep(100_000);
    }

    $attempt = recordsOf($this->directory, 'job_attempt')[0];
    $commands = array_column(recordsOf($this->directory, 'command'), 'execution_id', 'name');

    expect($attempt)->toMatchArray(['class' => 'ConsoleJob', 'queue' => 'sync', 'outcome' => 'processed'])
        ->and($commands['invoke-serialized-closure'])->toBe($attempt['execution_id'])
        ->and(array_unique(array_column(records($this->directory), 'trace_id')))->toHaveCount(1);
});

/**
 * The command line of a worker that gives a job one second.
 *
 * @return list<string>
 */
function work(int $tries): array
{
    return ['queue:work', '--stop-when-empty', '--sleep=0', '--timeout=1', "--tries={$tries}"];
}
