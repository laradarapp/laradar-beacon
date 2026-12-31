<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Laradar\Beacon\Tests\Fakes;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function (): void {
    useDatabase();
    $this->enableBeacon();
    $this->kernel = useConsoleKernel();
});

it('records a command by its name, outcome and duration', function (int $exitCode, string $outcome): void {
    Artisan::command('orders:export {customer} {--token=}', function () use ($exitCode): int {
        Fakes::$elapsed += 48_213_000_000;
        DB::select('select 1');

        return $exitCode;
    });

    expect($this->kernel->handle(new StringInput('orders:export marker --token=marker'), new BufferedOutput))->toBe($exitCode);

    $records = records($this->directory);

    expect(array_column($records, 'type'))->toBe(['query', 'command'])
        ->and($records[1])->toMatchArray(['name' => 'orders:export', 'outcome' => $outcome])
        ->and($records[1]['duration'])->toBeGreaterThanOrEqual(48_213_000)->toBeLessThan(49_213_000)
        ->and(array_map(gettype(...), $records[1]))->toBe(specifiedTypes('command'))
        ->and(abs($records[1]['timestamp'] + $records[1]['duration'] - microtime(true) * 1e6))->toBeLessThan(5e6)
        ->and(array_unique(array_column($records, 'execution_id')))->toHaveCount(1)
        ->and(spoolBytes($this->directory))->not->toContain('marker');
})->with([[0, 'successful'], [3, 'failed']]);

it('records commands that a command calls as part of it', function (): void {
    Artisan::command('orders:count', fn () => DB::select("select 'inner'"));
    Artisan::command('orders:export', function (): void {
        Artisan::call('orders:count');
        DB::select("select 'outer'");
    });

    $this->kernel->handle(new StringInput('orders:export'), new BufferedOutput);

    $records = records($this->directory);

    expect(array_column($records, 'type'))->toBe(['query', 'query', 'command'])
        ->and($records[2]['name'])->toBe('orders:export')
        ->and(array_unique(array_column($records, 'execution_id')))->toHaveCount(1);
});

it('records commands that a request calls as part of it', function (): void {
    Artisan::command('orders:count', function (): void {
        DB::select("select 'inner'");
    });
    // Nothing is recorded before the call, so it is what starts the request.
    Route::get('/export', fn (): string => 'exit code '.Artisan::call('orders:count'));

    $this->get('/export')->assertOk()->assertSee('exit code 0');

    $records = records($this->directory);

    expect(array_column($records, 'type'))->toBe(['query', 'request'])
        ->and(array_unique(array_column($records, 'execution_id')))->toHaveCount(1);
});

it('records what a command throws, once it is over', function (): void {
    Artisan::command('orders:export', function (): void {
        DB::select('select 1');
        throw new DomainException('Out of stock');
    });
    $this->kernel->handle(new StringInput('orders:export'), new BufferedOutput);
    // Neither belongs to the command.
    DB::select('select 2');

    $records = records($this->directory);

    expect(array_column($records, 'type'))->toBe(['query', 'command', 'exception', 'log'])
        ->and($records[1]['outcome'])->toBe('failed')
        ->and($records[2])->toMatchArray(['class' => DomainException::class, 'message' => 'Out of stock', 'handled' => false])
        ->and($records[3])->toMatchArray(['message' => 'Out of stock', 'execution_type' => 'command', 'execution_name' => 'orders:export'])
        ->and(array_unique(array_column($records, 'execution_id')))->toHaveCount(1);
});

it('shares nothing between the commands of one process', function (): void {
    Artisan::command('orders:broken', fn () => throw new DomainException('Out of stock'));
    Artisan::command('orders:export', fn () => Log::info('Exported'));

    $this->kernel->handle(new StringInput('orders:broken'), new BufferedOutput);
    $this->kernel->handle(new StringInput('orders:export'), new BufferedOutput);
    Log::info('Nothing runs');

    $commands = recordsOf($this->directory, 'command');
    $logs = recordsOf($this->directory, 'log');

    expect(array_column($commands, 'name'))->toBe(['orders:broken', 'orders:export'])
        ->and($commands[0]['execution_id'])->not->toBe($commands[1]['execution_id'])
        ->and($commands[0]['trace_id'])->not->toBe($commands[1]['trace_id'])
        ->and(array_column($logs, 'execution_name'))->toBe(['orders:broken', 'orders:export'])
        ->and($logs[1]['execution_id'])->toBe($commands[1]['execution_id']);
});

it('continues the trace that its process was given', function (): void {
    Artisan::command('orders:export', fn () => 0);
    Context::addHidden('laradar_trace_id', '01a2c150-1c40-7a52-8f03-6b1e94d7c2a8');

    $this->kernel->handle(new StringInput('orders:export'), new BufferedOutput);

    expect(records($this->directory)[0]['trace_id'])->toBe('01a2c150-1c40-7a52-8f03-6b1e94d7c2a8');
});

it('does not record commands that only run other work', function (string $name): void {
    $this->kernel->registerCommand(new class($name) extends Command
    {
        public function __construct(string $name)
        {
            $this->signature = $name;

            parent::__construct();
        }

        public function handle(): void
        {
            DB::select('select 1');
        }
    });

    expect($this->kernel->handle(new StringInput($name), new BufferedOutput))->toBe(0)
        ->and("{$this->directory}/spool")->not->toBeDirectory();
})->with([
    'queue:work', 'queue:listen', 'schedule:run', 'schedule:work', 'schedule:finish',
    'horizon', 'horizon:work', 'horizon:supervisor', 'laradar:watch',
]);

it('still records everything else when commands are ignored', function (): void {
    $this->restartBeacon(['ignore' => 'command']);
    useDatabase();
    $kernel = useConsoleKernel();
    Artisan::command('orders:export', fn () => DB::select('select 1') ? 0 : 1);

    $kernel->handle(new StringInput('orders:export'), new BufferedOutput);
    $kernel->handle(new StringInput('orders:export'), new BufferedOutput);

    $records = records($this->directory);

    expect(array_column($records, 'type'))->toBe(['query', 'query'])
        ->and($records[0]['execution_id'])->not->toBe($records[1]['execution_id']);
});

it('records the user that a command signs in', function (): void {
    Artisan::command('orders:export', function (): void {
        Auth::setUser((new User)->forceFill(['id' => 1207, 'name' => 'Zoë', 'email' => 'zoe@example.com']));
    });

    $this->kernel->handle(new StringInput('orders:export'), new BufferedOutput);

    expect(array_column(records($this->directory), 'type'))->toBe(['command', 'user'])
        ->and(records($this->directory)[1])->toMatchArray(['id' => '1207', 'name' => 'Zoë', 'username' => 'zoe@example.com']);
});

it('keeps a request that a command handles within the command', function (): void {
    Route::get('/hello', fn (): string => 'hello');
    Artisan::command('pages:export', function (): void {
        app(HttpKernel::class)->handle(Request::create('/hello'));
        DB::select('select 1');
    });

    $this->kernel->handle(new StringInput('pages:export'), new BufferedOutput);
    $this->kernel->handle(new StringInput('pages:export'), new BufferedOutput);

    expect(array_column(records($this->directory), 'type'))->toBe(['query', 'command', 'query', 'command'])
        ->and(array_unique(array_column(records($this->directory), 'execution_id')))->toHaveCount(2);
});

it('records nothing that was typed', function (string $line, bool $isKnown): void {
    Artisan::command('orders:export {customer} {--token=}', function (): void {
        throw new DomainException('Out of stock', previous: rescue(fn () => Artisan::call('orders:marker'), fn (Throwable $error) => $error, report: false));
    });

    expect($this->kernel->handle(new StringInput($line), new BufferedOutput))->toBe(1);

    if ($isKnown) {
        expect(array_column(records($this->directory), 'type'))->toBe(['command', 'exception', 'log'])
            ->and(recordsOf($this->directory, 'exception')[0]['message'])->toBe('The command could not be run as it was called.')
            ->and(recordsOf($this->directory, 'log')[0]['message'])->toBe('The command could not be run as it was called.')
            ->and(spoolBytes($this->directory))->not->toContain('marker');
    } else {
        expect("{$this->directory}/spool")->not->toBeDirectory();
    }
})->with([
    'an argument and an option' => ['orders:export marker --token=marker', true],
    'too many arguments' => ['orders:export 7 marker', true],
    'an unknown option' => ['orders:export 7 --marker=marker', true],
    'an unknown command' => ['orders:marker marker', false],
]);

it('records nothing that was typed where the application copies the message', function (string $line, string $message): void {
    Artisan::command('orders:inner', fn () => null);
    Artisan::command('orders:show {order}', fn () => null);
    Artisan::command('orders:export', function () use ($line): void {
        try {
            Artisan::call($line);
        } catch (Throwable $error) {
            Log::error($error->getMessage(), ['json' => json_encode([$error->getMessage()])]);
        }
    });

    $this->kernel->handle(new StringInput('orders:export'), new BufferedOutput);

    expect(recordsOf($this->directory, 'log')[0]['message'])->toBe($message)
        ->and(spoolBytes($this->directory))->not->toContain('marker')
        ->and(implode('', $this->logLines()))->toContain($message);
})->with([
    'none expected' => ['orders:inner marker', 'No arguments expected for "orders:inner" command, got "'],
    'one too many' => ['orders:show 7 marker', 'Too many arguments to "orders:show" command, expected arguments "'],
]);

it('keeps to a failed command while its failure is reported', function (): void {
    Artisan::command('orders:notify', fn () => DB::select('select 1'));
    Artisan::command('orders:export', fn () => throw new DomainException('Out of stock'));
    app(ExceptionHandler::class)->reportable(function (DomainException $exception): void {
        Artisan::call('orders:notify');
    });

    $this->kernel->handle(new StringInput('orders:export'), new BufferedOutput);

    $records = records($this->directory);

    expect(array_column($records, 'type'))->toBe(['command', 'exception', 'log'])
        ->and(array_unique(array_column($records, 'execution_id')))->toHaveCount(1);
});

it('records the next command of a process after one that failed', function (): void {
    // Neither command reports anything, so nothing says that the first is really over.
    Artisan::command('orders:export', fn () => 1);
    Artisan::command('orders:import', fn () => 0);

    $this->kernel->handle(new StringInput('orders:export'), new BufferedOutput);
    $this->kernel->handle(new StringInput('orders:import'), new BufferedOutput);

    expect(array_column(recordsOf($this->directory, 'command'), 'outcome', 'name'))
        ->toBe(['orders:export' => 'failed', 'orders:import' => 'successful']);
});

it('writes records while a long command still runs', function (): void {
    $base = consoleApplication($this->directory);
    $process = console($base, ['orders:watch', '7'])->start();
    $ready = "{$this->directory}/spool/ready/*";

    for ($waited = 0; $waited < 300 && glob($ready) === []; $waited++) {
        usleep(100_000);
    }

    $whileRunning = [$process->running(), count(glob($ready)), array_unique(array_column(records($this->directory), 'type'))];

    expect($process->wait()->successful())->toBeTrue()
        ->and($whileRunning)->toBe([true, 1, ['query']])
        ->and(recordsOf($this->directory, 'command'))->toHaveCount(1)
        // A command may count the spool at any write.
        ->and("{$this->directory}/spool/usage")->toBeFile();
});

it('records a command that a fatal error ends', function (): void {
    $base = consoleApplication($this->directory);

    console($base, ['orders:exhaust'])->run();

    $records = records($this->directory);

    expect(array_column($records, 'type'))->toBe(['query', 'exception', 'log', 'command'])
        ->and($records[1])->toMatchArray(['handled' => false])
        ->and($records[3])->toMatchArray(['name' => 'orders:exhaust', 'outcome' => 'failed'])
        ->and(array_unique(array_column($records, 'execution_id')))->toHaveCount(1);
});

it('measures the spool while a long command runs', function (): void {
    $this->restartBeacon([]);
    useDatabase();
    $kernel = useConsoleKernel();
    $isMeasured = [];
    Artisan::command('orders:import', function () use (&$isMeasured): void {
        foreach ([499, 1] as $queries) {
            for ($query = 0; $query < $queries; $query++) {
                DB::select('select 1');
            }

            $isMeasured[] = file_exists(config('laradar-beacon.spool').'/usage');
        }
    });

    $kernel->handle(new StringInput('orders:import'), new BufferedOutput);

    // Nobody waits for a response, and it may run for days while the watcher is away.
    expect($isMeasured)->toBe([false, true]);
});
