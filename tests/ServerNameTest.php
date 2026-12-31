<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule;
use Laradar\Beacon\FaultLog;
use Laradar\Beacon\Tests\Fakes;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class ReportingJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        report(new DomainException('Out of stock'));
    }
}

it('records the name that the application gives the server, or that of the host', function (mixed $setting, string $expected): void {
    Fakes::$hostName = fn (): string => 'web-7.internal';
    $this->restartBeacon(['server_name' => $setting]);
    Route::get('/hello', fn () => 'hello');

    $this->get('/hello')->assertOk();

    expect(recordsOf($this->directory, 'request')[0]['server'])->toBe($expected);
})->with([
    'a name' => ['web 1', 'web 1'],
    'a number' => [7, '7'],
    'too long' => [str_repeat('a', 254).'é', str_repeat('a', 254)],
    'not set' => [null, 'web-7.internal'],
    'empty' => ['', 'web-7.internal'],
    'only spaces' => [' ', 'web-7.internal'],
    'a mistake' => [['web 1'], 'web-7.internal'],
]);

it('records the server of every kind of execution, and of nothing else', function (): void {
    $this->restartBeacon(['server_name' => 'web 1']);
    useDatabaseQueue();
    $kernel = useConsoleKernel();
    config(['cache.default' => 'array']);
    Route::get('/hello', fn () => Queue::connection('sync')->push(new ReportingJob) ? '' : 'hello');
    Artisan::command('orders:export', fn () => null);
    Schedule::call(fn () => null)->everyMinute()->name('prune');

    $this->get('/hello')->assertOk();
    $kernel->handle(new StringInput('orders:export'), new BufferedOutput);
    $kernel->handle(new StringInput('schedule:run'), new BufferedOutput);

    $servers = [];

    foreach (records($this->directory) as $record) {
        $servers[$record['type']] = $record['server'] ?? null;
    }

    ksort($servers);

    expect($servers)->toBe([
        'command' => 'web 1', 'exception' => null, 'job_attempt' => 'web 1', 'log' => null, 'request' => 'web 1', 'scheduled_task' => 'web 1',
    ]);
});

it('asks for the name of the host once, and leaves it out when there is none', function (Closure $hostName, int $faults): void {
    $asked = 0;
    Fakes::$hostName = function () use ($hostName, &$asked): string|false {
        $asked++;

        return $hostName();
    };
    $this->enableBeacon();
    Route::get('/hello', fn () => 'hello');

    $this->get('/hello')->assertOk();
    $this->get('/hello')->assertOk();

    expect(recordsOf($this->directory, 'request'))->toHaveCount(2)
        ->each->not->toHaveKey('server')
        ->and($asked)->toBe(1)
        ->and(preg_grep('/'.preg_quote(FaultLog::PREFIX, '/').'/', $this->logLines()))->toHaveCount($faults);
})->with([
    'unknown' => [fn (): bool => false, 0],
    'a fault' => [fn () => throw new LogicException('No name.'), 1],
]);

it('works where the host has disabled asking for its name', function (): void {
    $base = consoleApplication($this->directory);
    $process = console($base, ['stock:sync']);
    array_splice($process->command, 1, 0, ['-d', 'disable_functions=gethostname']);
    $process->run()->throw();

    expect(recordsOf($this->directory, 'command'))->toHaveCount(1)->each->not->toHaveKey('server');
});
