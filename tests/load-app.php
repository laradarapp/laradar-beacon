<?php

declare(strict_types=1);

/*
 * The application that tests/load.sh puts under load. Its `index.php` is all that requires this one.
 *
 * It is configured through environment variables.
 */

namespace Laradar\Beacon {
    if (getenv('WITHOUT_WRITES')) {
        /** Declared before the real one is loaded, to find out what writing costs. */
        final class SpoolFile
        {
            public static function store(string $temporary, string $destination, string $content): bool
            {
                return true;
            }

            public static function create(string $temporary, string $content): bool
            {
                return true;
            }

            public static function move(string $temporary, string $destination): bool
            {
                return true;
            }
        }
    }
}

namespace {
    use Illuminate\Foundation\Application;
    use Illuminate\Http\Request;
    use Illuminate\Http\Response;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Log;
    use Illuminate\Support\Facades\Route;
    use Laradar\Beacon\BeaconServiceProvider;

    require __DIR__.'/../vendor/autoload.php';

    Application::configure(getenv('LOAD_BASE'))
        ->withProviders([BeaconServiceProvider::class])
        ->withRouting(using: function (): void {
            // With its length, so that connections can stay open.
            $answer = fn (string $text): Response => new Response($text, headers: ['Content-Length' => (string) strlen($text)]);

            Route::get('/nothing', fn (): Response => $answer('nothing'));

            // Six queries, three cache events and one log line in ten, as in tests/benchmark.php.
            Route::get('/events', function () use ($answer): Response {
                for ($event = 0; $event < 100; $event++) {
                    match ($event % 10) {
                        1, 4, 7 => Cache::get("items:{$event}"),
                        9 => Log::info('Item shown', ['item' => $event, 'user' => ['id' => 7, 'token' => 'secret']]),
                        default => DB::select('select ? as "id", ? as "name", ? as "price" where 1 in (?, ?, ?)', [$event, 'name', 9.5, 1, 2, 3]),
                    };
                }

                return $answer('events');
            });
        })
        ->withMiddleware()
        ->withExceptions()
        ->create()
        ->handleRequest(Request::capture());
}
