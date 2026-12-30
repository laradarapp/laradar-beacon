<?php

declare(strict_types=1);

/*
 * An application of its own that handles one request, which a fatal error ends or might end:
 *
 *     php fatal.php <base path> <uri>
 *
 * It is configured through environment variables.
 */

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Laradar\Beacon\BeaconServiceProvider;
use Laravel\SerializableClosure\SerializableClosure;

require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/functions.php';

[, $base, $uri] = $argv;

if (getenv('WITHOUT_RESERVE')) {
    // As if Laravel had renamed the property, which it does not document.
    $source = file_get_contents(__DIR__.'/../vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/HandleExceptions.php');
    eval('?>'.str_replace('$reservedMemory', '$renamed', $source));
}

Application::configure($base)
    ->withProviders([BeaconServiceProvider::class])
    ->withRouting(using: function () use ($base): void {
        if (getenv('SIGNED_IN') === 'resolved') {
            Auth::setUser((new class extends User
            {
                public function getEndlessAttribute(): never
                {
                    ini_set('memory_limit', (string) (memory_get_usage(true) + 8 * 1024 ** 2));
                    str_repeat('x', 1024 ** 3);
                }

                public function getNicknameAttribute(): string
                {
                    return DB::scalar("select 'Zoë'");
                }
            })->forceFill(['id' => 1207, 'name' => 'Zoë', 'email' => 'zoe@example.com']));
        } elseif (getenv('SIGNED_IN') === 'session') {
            // As after the login of an earlier request: only the id is known, and the user takes a query.
            Session::put(Auth::guard()->getName(), 1207);
        }

        Route::get('/declared-twice/{item}', function () use ($base): void {
            DB::select('select 1');
            require "{$base}/declared-twice.php";
        });

        Route::get('/many-queries/{item}', function (): void {
            for ($query = 0; $query < 400; $query++) {
                DB::select("select {$query}");
            }

            ini_set('memory_limit', (string) (memory_get_usage(true) + 8 * 1024 ** 2));
            str_repeat('x', 1024 ** 3);
        });

        Route::get('/small-pieces/{item}', function (string $item): void {
            DB::select('select 1');
            ini_set('memory_limit', (string) (memory_get_usage(true) + 4 * 1024 ** 2));

            for ($text = ['x']; true; $text[] = str_repeat('x', (int) $item)) {
                // Until there is no room for one more piece. What is left between them has about that size.
            }
        });

        Route::get('/hello', fn () => 'hello');

        // As after `route:cache`.
        Route::get('/deprecated', unserialize(serialize(SerializableClosure::unsigned(function (): string {
            $unused = 'marker';
            trigger_error('Old.', E_USER_DEPRECATED);

            return 'deprecated';
        })))->getClosure());

        Route::get('/large-context', function (): string {
            $rows = [];

            for ($id = 0; $id < 130_000; $id++) {
                $rows[] = ['id' => $id];
            }

            // The event is all that the package sees. Writing the line is up to the application.
            event(new MessageLogged('info', 'Imported', ['rows' => $rows]));

            return 'imported';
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

            if (getenv('BREAK_CLOCK')) {
                Carbon::setTestNow(fn () => throw new LogicException('The clock is broken.'));
            }
        });
    })
    ->create()
    ->handleRequest(Request::create($uri));
