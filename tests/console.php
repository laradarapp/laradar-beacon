<?php

declare(strict_types=1);

/*
 * An application of its own that runs one command line, as the `artisan` file of an application does. That file is all
 * that requires this one, so that commands started by the scheduler get here as well.
 *
 * It is configured through environment variables.
 */

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laradar\Beacon\BeaconServiceProvider;
use Symfony\Component\Console\Input\ArgvInput;

require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/functions.php';

$app = Application::configure(dirname($_SERVER['SCRIPT_FILENAME']))
    ->withProviders([BeaconServiceProvider::class])
    ->withMiddleware()
    ->withExceptions()
    ->create();

$app->booted(function (): void {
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
        ini_set('memory_limit', (string) (memory_get_usage(true) + 8 * 1024 ** 2));
        str_repeat('x', 1024 ** 3);
    });
});

exit($app->handleCommand(new ArgvInput));
