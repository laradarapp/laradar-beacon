<?php

declare(strict_types=1);

/*
 * An application of its own that runs one command line, as the `artisan` file of an application does. That file is all
 * that requires this one, so that commands started by the scheduler get here as well.
 *
 * It is configured through environment variables.
 */

use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Console\Command;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;
use Laradar\Beacon\BeaconServiceProvider;
use NunoMaduro\Collision\Adapters\Laravel\CollisionServiceProvider;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\ErrorHandler\Error\FatalError;

require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/functions.php';

final class ConsoleJob implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly string $does) {}

    public function handle(): void
    {
        DB::select('select 1');

        if ($this->does === 'signs in' || $this->does === 'sleeps') {
            Auth::setUser((new User)->forceFill(['id' => 1207, 'name' => 'Zoë', 'email' => 'zoe@example.com']));
        }

        match ($this->does) {
            'sleeps' => sleep(10),
            'sleeps within' => dispatch_sync(new self('sleeps')),
            'exhausts' => exhaust(),
            'refuses' => throw new DomainException('Out of stock'),
            'exhausts within' => dispatch_sync(new self('exhausts')),
            default => Log::info($this->does),
        };
    }
}

final class SyncStock extends Command
{
    protected $signature = 'stock:sync';

    protected $description = 'Prose about marker';

    public function handle(): void {}
}

function exhaust(): void
{
    ini_set('memory_limit', (string) (memory_get_usage(true) + 8 * 1024 ** 2));
    str_repeat('x', 1024 ** 3);
}

$app = Application::configure(dirname($_SERVER['SCRIPT_FILENAME']))
    ->withProviders(getenv('COLLISION') ? [BeaconServiceProvider::class, CollisionServiceProvider::class] : [BeaconServiceProvider::class])
    ->withCommands([SyncStock::class])
    ->withMiddleware()
    ->withExceptions(function (Exceptions $exceptions): void {
        // As a reporting service might do. It replaces what error_get_last() returns.
        $exceptions->report(function (FatalError $error): void {
            if (getenv('WARN_WHEN_REPORTING')) {
                @file_get_contents('/missing');
            }
        });
    })
    ->create();

$app->booted(function (): void {
    Worker::$killOnTimeout = ! getenv('THROW_ON_TIMEOUT');

    if (getenv('LOG_FAILURES')) {
        Queue::failing(fn (JobFailed $event) => Log::error("Job failed: {$event->exception->getMessage()}"));
    }

    Artisan::command('jobs:queue {does*} {--connection=database}', function (array $does, string $connection): void {
        foreach ($does as $one) {
            Queue::connection($connection)->push(new ConsoleJob($one));
        }
    });

    // Its display name is the whole command line.
    Artisan::command('jobs:queue-command', function (): void {
        Artisan::queue('orders:sleep marker --token=marker');
    });

    Artisan::command('orders:sleep {customer} {--token=}', fn () => sleep(10));

    Artisan::command('orders:export {customer?} {--token=}', function (): void {
        DB::select('select 1');
        Log::info('Exported');
    });

    Artisan::command('orders:fail {customer?} {--token=}', fn (): int => 3);

    Artisan::command('orders:watch {seconds}', function (string $seconds): void {
        for ($end = microtime(true) + (float) $seconds; microtime(true) < $end; usleep(100_000)) {
            DB::select('select 1');
        }
    });

    Artisan::command('orders:pay', fn () => require getenv('PAY_WITH'));

    Artisan::command('orders:refuse', fn () => throw new DomainException('Out of stock'));

    Artisan::command('orders:exhaust', function (): void {
        DB::select('select 1');
        exhaust();
    });

    if (getenv('SCHEDULE') === 'every kind') {
        Schedule::command('orders:export marker --token=marker')->everyMinute();
        Schedule::exec('TOKEN=marker '.ConsoleApplication::formatCommandString('orders:fail marker --token=marker'))->everyMinute();
        Schedule::command(SyncStock::class)->everyMinute();
        Schedule::command('orders:skipped')->everyMinute()->when(false);
        $overlapping = Schedule::command('orders:overlapping')->everyMinute()->withoutOverlapping();
        $overlapping->mutex->create($overlapping);
        $overlapping = Schedule::command('orders:overlapping-behind')->everyMinute()->withoutOverlapping()->runInBackground();
        $overlapping->mutex->create($overlapping);
        Schedule::call(function (): void {
            Auth::setUser((new User)->forceFill(['id' => 1207, 'name' => 'Zoë', 'email' => 'zoe@example.com']));
            throw new DomainException('Out of stock');
        })->everyMinute()->name('stock:check');
        Schedule::call(fn () => DB::select("select 'inside'"))->everyMinute();
        Schedule::job(new ConsoleJob('second'))->everyMinute()->name('marker');
    } elseif (getenv('SCHEDULE') === 'behind') {
        Schedule::command('orders:watch 1')->everyMinute()->runInBackground()->before(fn () => DB::select("select 'before'"));
        Schedule::command('orders:fail')->everyMinute()->runInBackground();
        Schedule::command('orders:export')->everyMinute()->runInBackground();
        Schedule::command('orders:export')->everyMinute()->runInBackground();
    } elseif (getenv('SCHEDULE') === 'throws afterwards') {
        Schedule::command('orders:export marker')->everyMinute()->runInBackground()->then(fn () => throw new DomainException('Out of stock'));
    } elseif (getenv('SCHEDULE') === 'refuses') {
        Schedule::call(fn () => throw new DomainException('Out of stock'))->everyMinute();
    } elseif (getenv('SCHEDULE') === 'fatal') {
        Schedule::call(exhaust(...))->everyMinute()->name('stock:check');
    }
});

exit($app->handleCommand(new ArgvInput));
