<?php

declare(strict_types=1);

/*
 * An application of its own that handles one request, which a fatal error ends:
 *
 *     php fatal.php <base path> <uri>
 *
 * It is configured through environment variables.
 */

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laradar\Beacon\BeaconServiceProvider;

require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/functions.php';

[, $base, $uri] = $argv;

Application::configure($base)
    ->withProviders([BeaconServiceProvider::class])
    ->withRouting(using: function () use ($base): void {
        Route::get('/declared-twice/{item}', function () use ($base): void {
            DB::select('select 1');
            require "{$base}/declared-twice.php";
        });

        Route::get('/out-of-memory/{item}', function (string $item): void {
            DB::select('select 1');
            ini_set('memory_limit', (string) (memory_get_usage(true) + 8 * 1024 ** 2));

            for ($text = ['x']; $item === 'little-by-little'; $text[] = str_repeat('x', 50)) {
                // Until there is no room for even 50 bytes.
            }

            str_repeat('x', 1024 ** 3);
        });
    })
    ->withMiddleware()
    ->withExceptions(function (Exceptions $exceptions): void {
        // As a reporting service might do. It replaces what error_get_last() returns.
        $exceptions->report(function (Throwable $exception): void {
            @file_get_contents('/missing');
        });
    })
    ->create()
    ->handleRequest(Request::create($uri));
