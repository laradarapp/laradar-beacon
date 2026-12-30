<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    $this->enableBeacon();
});

it('records what happens to each key', function (): void {
    Cache::extend('refusing', fn () => Cache::repository(new class extends ArrayStore
    {
        public function put($key, $value, $seconds): bool
        {
            return false;
        }

        public function forget($key): bool
        {
            return false;
        }
    }));
    config(['cache.stores.refusing' => ['driver' => 'refusing']]);
    Cache::put('before', 'marker', 60);
    Route::get('/products', function (): string {
        Cache::get('products:featured');
        Cache::put('products:featured', 'marker', 60);
        Cache::get('products:featured');
        Cache::forget('products:featured');
        Cache::store('refusing')->put('products:all', 'marker', 60);
        Cache::store('refusing')->forget('products:all');

        return 'products';
    });

    $this->get('/products')->assertOk();

    $events = recordsOf($this->directory, 'cache_event');

    expect(array_map(fn (array $record): array => [$record['event'], $record['key']], $events))->toBe([
        ['miss', 'products:featured'],
        ['write', 'products:featured'],
        ['hit', 'products:featured'],
        ['delete', 'products:featured'],
        ['write_failed', 'products:all'],
        ['delete_failed', 'products:all'],
    ])
        ->and(array_map(gettype(...), $events[0]))->toBe(specifiedTypes('cache_event'))
        ->and(spoolBytes($this->directory))->not->toContain('marker');
});

it('cuts a very long key', function (): void {
    Route::get('/products', fn () => Cache::get(str_repeat('é', 1000), 'none'));

    $this->get('/products')->assertOk();

    expect(recordsOf($this->directory, 'cache_event')[0]['key'])->toBe(str_repeat('é', 512));
});

it('never writes the id of a session that is kept in the cache', function (): void {
    config(['session.driver' => 'array-cache', 'session.store' => 'array']);
    $this->app->make('session')->extend('array-cache', fn ($app) => new CacheBasedSessionHandler(Cache::store('array'), 120));
    $ids = [];
    Route::get('/first', function () use (&$ids): string {
        $ids[] = session()->getId();
        session(['cart' => 1]);

        return 'first';
    })->middleware(StartSession::class);
    Route::get('/second', function () use (&$ids): int {
        $ids[] = session()->getId();
        $cart = session('cart');
        session()->regenerate(destroy: true);
        $ids[] = session()->getId();

        return $cart;
    })->middleware(StartSession::class);

    $this->get('/first')->assertOk();
    $this->withUnencryptedCookie(config('session.cookie'), $ids[0])->get('/second')->assertOk();

    expect(array_unique($ids))->toHaveCount(2)
        ->and(array_unique(array_column(recordsOf($this->directory, 'cache_event'), 'key')))->toBe(['[session]'])
        ->and(array_column(recordsOf($this->directory, 'cache_event'), 'event'))->toContain('miss', 'write', 'hit', 'delete')
        ->and(spoolBytes($this->directory))->not->toContain($ids[0])->not->toContain($ids[1]);
});

it('keeps a key that contains the path of the application', function (): void {
    $spool = $this->directory;
    Route::get('/products', function (): string {
        $this->app->setBasePath('/app');
        Cache::get('a/app/b');

        return 'products';
    });

    $this->get('/products')->assertOk();

    expect(recordsOf($spool, 'cache_event')[0]['key'])->toBe('a/app/b');
});
