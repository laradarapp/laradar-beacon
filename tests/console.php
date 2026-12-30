<?php

declare(strict_types=1);

/*
 * An application of its own that runs one command line, as the `artisan` file of an application does. That file is all
 * that requires this one, so that commands started by the scheduler get here as well.
 *
 * It is configured through environment variables.
 */

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laradar\Beacon\BeaconServiceProvider;
use Symfony\Component\Console\Input\ArgvInput;

require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/functions.php';

$app = Application::configure(dirname($_SERVER['SCRIPT_FILENAME']))
    ->withProviders([BeaconServiceProvider::class])
    ->withMiddleware()
    ->withExceptions()
    ->create();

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
            'exhausts within' => dispatch_sync(new self('exhausts')),
            default => Log::info($this->does),
        };
    }
}

function exhaust(): void
{
    ini_set('memory_limit', (string) (memory_get_usage(true) + 8 * 1024 ** 2));
    str_repeat('x', 1024 ** 3);
}

$app->booted(function (): void {
    Worker::$killOnTimeout = ! getenv('THROW_ON_TIMEOUT');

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

    Artisan::command('orders:watch {seconds}', function (string $seconds): void {
        for ($end = microtime(true) + (float) $seconds; microtime(true) < $end; usleep(100_000)) {
            DB::select('select 1');
        }
    });

    Artisan::command('orders:exhaust', function (): void {
        DB::select('select 1');
        exhaust();
    });
});

exit($app->handleCommand(new ArgvInput));
