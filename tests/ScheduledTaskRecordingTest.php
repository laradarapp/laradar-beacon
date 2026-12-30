<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Laradar\Beacon\CommandName;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

it('records every run of a task once', function (): void {
    $base = consoleApplication($this->directory);

    console($base, ['schedule:run'], ['SCHEDULE' => 'every kind'])->run();

    $tasks = recordsOf($this->directory, 'scheduled_task');
    $byName = array_column($tasks, null, 'name');
    $ofTask = fn (string $name, string $type): array => array_values(array_filter(
        recordsOf($this->directory, $type),
        fn (array $record): bool => $record['execution_id'] === $byName[$name]['execution_id'],
    ));

    expect(array_map(fn (array $task): array => [$task['name'], $task['outcome'], isset($task['duration'])], $tasks))->toEqualCanonicalizing([
        ['orders:export', 'processed', true],
        ['orders:fail', 'failed', true],
        // By its name, not by its description.
        ['stock:sync', 'processed', true],
        ['orders:skipped', 'skipped', false],
        ['orders:overlapping', 'skipped', false],
        ['orders:overlapping-behind', 'skipped', false],
        ['stock:check', 'failed', true],
        ['Callback', 'processed', true],
        // By its class, not by the name that the application gave it.
        ['ConsoleJob', 'processed', true],
    ])
        ->and(array_unique(array_column($tasks, 'execution_id')))->toHaveCount(9)
        ->and(array_unique(array_column($tasks, 'trace_id')))->toHaveCount(9)
        ->and(array_unique(array_column($tasks, 'expression')))->toBe(['* * * * *'])
        ->and(array_map(gettype(...), $byName['orders:export']))->toBe(specifiedTypes('scheduled_task'));

    // What a task does belongs to it, and what it leaves behind to nobody.
    expect(array_column($ofTask('Callback', 'query'), 'sql'))->toContain("select 'inside'")
        ->and($ofTask('stock:check', 'user')[0]['id'])->toBe('1207')
        ->and(recordsOf($this->directory, 'user'))->toHaveCount(1)
        ->and($ofTask('ConsoleJob', 'queued_job'))->toHaveCount(1);

    // The scheduler reports a failure after the task is over.
    expect($ofTask('stock:check', 'exception')[0])->toMatchArray(['message' => 'Out of stock', 'handled' => false])
        ->and($ofTask('stock:check', 'log')[0])->toMatchArray(['execution_type' => 'scheduled_task', 'execution_name' => 'stock:check'])
        ->and($ofTask('orders:fail', 'exception')[0])->toMatchArray(['message' => 'Scheduled command [orders:fail] failed with exit code [3].', 'handled' => false])
        ->and($ofTask('orders:fail', 'log')[0]['message'])->toBe('Scheduled command [orders:fail] failed with exit code [3].');

    // A scheduled command is a command as well, in the trace of its task.
    $commands = array_column(recordsOf($this->directory, 'command'), null, 'name');

    expect(array_keys($commands))->toEqualCanonicalizing(['orders:export', 'orders:fail', 'stock:sync']);

    foreach ($commands as $name => $command) {
        expect($command['trace_id'])->toBe($byName[$name]['trace_id'])
            ->and($command['execution_id'])->not->toBe($byName[$name]['execution_id']);
    }

    expect(spoolBytes($this->directory))->not->toContain('marker')
        ->and(file_get_contents("{$base}/storage/logs/laravel.log"))->toContain('TOKEN=marker');
});

it('records a task in the background when it is over, without a duration', function (): void {
    $base = consoleApplication($this->directory);

    console($base, ['schedule:run'], ['SCHEDULE' => 'behind'])->run();

    // Two of the four are the same, and Laravel announces both of them in each of their processes.
    $tasks = awaitRecords($this->directory, 'scheduled_task', 4);
    usleep(500_000);
    $byName = array_column($tasks, null, 'name');
    $before = recordsOf($this->directory, 'query');
    $commands = recordsOf($this->directory, 'command');

    expect(recordsOf($this->directory, 'scheduled_task'))->toHaveCount(4)
        ->and(array_map(fn (array $task): array => [$task['name'], $task['outcome']], $tasks))->toEqualCanonicalizing([
            ['orders:watch', 'processed'],
            ['orders:fail', 'failed'],
            ['orders:export', 'processed'],
            ['orders:export', 'processed'],
        ])
        ->and(array_filter($tasks, fn (array $task): bool => array_key_exists('duration', $task)))->toBe([])
        ->and(array_unique(array_column($tasks, 'execution_id')))->toHaveCount(4)
        // What was done to start it belongs to the same execution.
        ->and(array_values(array_filter($before, fn (array $query): bool => $query['sql'] === "select 'before'"))[0]['execution_id'])
        ->toBe($byName['orders:watch']['execution_id'])
        ->and(array_column($commands, 'trace_id'))->toEqualCanonicalizing(array_column($tasks, 'trace_id'));
});

it('records a background task as failed when a callback after it throws', function (): void {
    $base = consoleApplication($this->directory);

    console($base, ['schedule:run'], ['SCHEDULE' => 'throws afterwards'])->run();

    // The log line is the last record.
    $logs = fn (): array => array_values(array_filter(recordsOf($this->directory, 'log'), fn (array $log): bool => $log['level'] === 'error'));
    for ($waited = 0; $waited < 100 && $logs() === []; $waited++) {
        usleep(100_000);
    }

    $tasks = recordsOf($this->directory, 'scheduled_task');
    $exceptions = recordsOf($this->directory, 'exception');

    expect($tasks)->toHaveCount(1)
        ->and($tasks[0])->toMatchArray(['name' => 'orders:export', 'outcome' => 'failed'])->not->toHaveKey('duration')
        ->and($tasks[0]['trace_id'])->toBe(recordsOf($this->directory, 'command')[0]['trace_id'])
        ->and($exceptions)->toHaveCount(1)
        ->and($exceptions[0])->toMatchArray(['message' => 'Out of stock', 'handled' => false, 'execution_id' => $tasks[0]['execution_id']])
        ->and($logs()[0])->toMatchArray(['execution_type' => 'scheduled_task', 'execution_name' => 'orders:export'])
        ->and(spoolBytes($this->directory))->not->toContain('marker');
});

it('records the end of a background task whose variables were lost', function (): void {
    $base = consoleApplication($this->directory);
    $mutex = 'framework'.DIRECTORY_SEPARATOR.'schedule-'.sha1('* * * * *php artisan orders:fail');

    console($base, ['schedule:finish', $mutex, '3'], ['SCHEDULE' => 'behind'])->run();

    expect(records($this->directory))->toHaveCount(1)
        ->and(records($this->directory)[0])->toMatchArray(['type' => 'scheduled_task', 'name' => 'orders:fail', 'outcome' => 'failed'])
        ->and(records($this->directory)[0]['execution_id'])->toBeUuid();
});

it('records a task that a fatal error ends', function (): void {
    console(consoleApplication($this->directory), ['schedule:run'], ['SCHEDULE' => 'fatal'])->run();

    $records = array_values(array_filter(records($this->directory), fn (array $record): bool => $record['type'] !== 'cache_event'));

    expect(array_column($records, 'type'))->toBe(['exception', 'log', 'scheduled_task'])
        ->and($records[2])->toMatchArray(['name' => 'stock:check', 'outcome' => 'failed'])
        ->and(array_unique(array_column($records, 'execution_id')))->toHaveCount(1);
});

it('takes nothing for a failed task once its failure was logged', function (array $settings): void {
    $this->restartBeacon($settings);
    config(['cache.default' => 'array']);
    useDatabase();
    $kernel = useConsoleKernel();
    app(ExceptionHandler::class)->reportable(function (DomainException $exception): void {
        // Neither of these ends the report.
        Log::warning('About to tell somebody', ['exception' => $exception]);
        report(new LogicException('Nobody is there'));
    });
    Schedule::call(fn () => throw new DomainException('Out of stock'))->everyMinute()->name('first');
    Schedule::call(fn () => null)->everyMinute()->name('second')->when(function (): bool {
        Log::error('From the filter');
        report(new LogicException('From the filter'));

        return true;
    });

    $kernel->handle(new StringInput('schedule:run'), new BufferedOutput);

    $isLogged = ! isset($settings['ignore']);
    $first = recordsOf($this->directory, 'scheduled_task')[0];

    expect(array_column(recordsOf($this->directory, 'exception'), 'message'))->toBe(['Out of stock', 'Nobody is there'])
        ->and(array_column(recordsOf($this->directory, 'log'), 'message'))
        ->toBe($isLogged ? ['About to tell somebody', 'Nobody is there', 'Out of stock'] : [])
        ->and(array_unique(array_column([...recordsOf($this->directory, 'exception'), ...recordsOf($this->directory, 'log')], 'execution_id')))
        ->toBe([$first['execution_id']])
        ->and(recordsOf($this->directory, 'scheduled_task'))->toHaveCount(2);
})->with([
    'logged' => [[]],
    'without log lines' => [['ignore' => 'log']],
]);

it('takes nothing for a failed task when the application ends its report', function (Closure $filter): void {
    $this->restartBeacon([]);
    config(['cache.default' => 'array']);
    useDatabaseQueue();
    $kernel = useConsoleKernel();
    Artisan::command('orders:inner', fn () => Log::error('From the filter'));
    app(ExceptionHandler::class)->reportable(function (DomainException $exception): void {
        Log::warning('Told somebody');
    })->stop();
    Schedule::call(fn () => throw new DomainException('Out of stock'))->everyMinute()->name('first');
    Schedule::call(fn () => null)->everyMinute()->name('second')->when(function () use ($filter): bool {
        $filter();

        return true;
    });

    $kernel->handle(new StringInput('schedule:run'), new BufferedOutput);

    $first = recordsOf($this->directory, 'scheduled_task')[0];
    $ofFirst = array_filter(records($this->directory), fn (array $record): bool => $record['execution_id'] === $first['execution_id']);

    expect($first)->toMatchArray(['name' => 'first', 'outcome' => 'failed'])
        ->and(array_column($ofFirst, 'message'))->toBe(['Out of stock', 'Told somebody'])
        ->and(array_column(recordsOf($this->directory, 'scheduled_task'), 'name'))->toBe(['first', 'second'])
        ->and(implode('', $this->logLines()))->toContain('From the filter');
})->with([
    'a log line' => [fn () => Log::error('From the filter')],
    'an exception' => [fn () => report(new LogicException('From the filter'))],
    'a command' => [fn () => Artisan::call('orders:inner')],
]);

it('takes nothing for a failed task once the scheduler is done', function (): void {
    $this->restartBeacon([]);
    config(['cache.default' => 'array']);
    $kernel = useConsoleKernel();
    app(ExceptionHandler::class)->reportable(fn (DomainException $exception): bool => false);
    Schedule::call(fn () => throw new DomainException('Out of stock'))->everyMinute();
    Schedule::call(fn () => null)->everyMinute()->when(fn () => throw new LogicException('From the filter'));

    // The kernel reports what the condition threw.
    $kernel->handle(new StringInput('schedule:run'), new BufferedOutput);

    expect(array_column(recordsOf($this->directory, 'exception'), 'message'))->toBe(['Out of stock'])
        ->and(recordsOf($this->directory, 'log'))->toBe([])
        ->and(implode('', $this->logLines()))->toContain('From the filter');
});

it('records tasks that another execution runs as part of it', function (): void {
    $this->restartBeacon([]);
    config(['cache.default' => 'array']);
    useDatabase();
    $kernel = useConsoleKernel();
    Schedule::call(fn () => DB::select('select 1'))->everyMinute();
    Artisan::command('orders:export', fn () => Artisan::call('schedule:run'));

    $kernel->handle(new StringInput('orders:export'), new BufferedOutput);

    $records = array_values(array_filter(records($this->directory), fn (array $record): bool => $record['type'] !== 'cache_event'));

    expect(array_column($records, 'type'))->toBe(['query', 'scheduled_task', 'command'])
        ->and(array_unique(array_column($records, 'execution_id')))->toHaveCount(1);
});

it('still records everything else when tasks are ignored', function (): void {
    $this->restartBeacon(['ignore' => 'scheduled_task, cache_event']);
    config(['cache.default' => 'array']);
    useDatabase();
    $kernel = useConsoleKernel();
    Schedule::call(fn () => DB::select('select 1'))->everyMinute();
    Schedule::call(fn () => DB::select('select 2'))->everyMinute();

    $kernel->handle(new StringInput('schedule:run'), new BufferedOutput);

    $records = records($this->directory);

    expect(array_column($records, 'sql'))->toBe(['select 1', 'select 2'])
        ->and($records[0]['execution_id'])->not->toBe($records[1]['execution_id']);
});

it('names a line for a shell by what it runs', function (string $line, string $name): void {
    expect(CommandName::inShell($line))->toBe($name);
})->with([
    'as Laravel builds it' => ["'/opt/homebrew/bin/php' 'artisan' orders:export 'marker' --token='marker'", 'orders:export'],
    'a path with a space' => ["'/Users/x/Application Support/php84' 'artisan' orders:export marker", 'orders:export'],
    'typed by hand' => ['php /var/www/artisan orders:export marker', 'orders:export'],
    'with settings of php' => ['php8.4 -d memory_limit=1G -q artisan orders:export marker', 'orders:export'],
    'by itself' => ['./artisan orders:export marker', 'orders:export'],
    'frankenphp' => ['frankenphp php-cli artisan orders:export marker', 'orders:export'],
    'slashes escaped for json' => ["'\\/usr\\/bin\\/php' 'artisan' orders:export marker", 'orders:export'],
    'an option first' => ['php artisan --token=marker', 'artisan'],
    'no plain name' => ['php artisan $(marker)', 'artisan'],
    'another script' => ['php /var/www/import.php marker', 'php'],
    'a program' => ['/usr/local/bin/backup.sh --token=marker', 'backup.sh'],
    'variables first' => ["TOKEN=marker KEY='mar ker' OTHER=\"marker\" /usr/bin/backup marker", 'backup'],
    'a variable with a substitution' => ['TOKEN=$(marker x) backup', 'Shell command'],
    'only a variable' => ['TOKEN=marker', 'Shell command'],
    'a variable before a semicolon' => ['T=aa/MARKSEMI; false', 'Shell command'],
    'a variable before an operator' => ['T=aa/MARKAND&&false', 'Shell command'],
    'a variable that is added to' => ['PATH+=/x/MARKPLUS false', 'Shell command'],
    'the last variable before a pipe' => ["T='a' U=b/MARK|c", 'Shell command'],
    'a quoted variable before a semicolon' => ['T="a b/MARK"; false', 'Shell command'],
    'an artisan that is only an argument' => ['echo artisan marker', 'echo'],
    'a group' => ['(marker; backup)', 'Shell command'],
    'a substitution' => ['`marker`', 'Shell command'],
    'a quote that never ends' => ["'marker", 'Shell command'],
    'nothing' => ['', 'Shell command'],
]);
