<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    useDatabase();
    $this->enableBeacon();
});

it('records each query of a request', function (): void {
    Route::get('/orders', function (): string {
        DB::select('select ? as "a"', [1]);
        DB::connection('memory')->select('select 2');

        return 'orders';
    });
    DB::select('select 0');

    $before = (int) (microtime(true) * 1_000_000);
    $this->get('/orders')->assertOk();
    $after = (int) (microtime(true) * 1_000_000);

    $queries = recordsOf($this->directory, 'query');

    expect(array_column($queries, 'sql'))->toBe(['select ? as "a"', 'select 2'])
        ->and(array_unique(array_column($queries, 'connection')))->toBe(['memory'])
        ->and(array_map(gettype(...), $queries[0]))->toBe(specifiedTypes('query'))
        ->and($queries[0]['timestamp'])->toBeGreaterThan($before - 1000)->toBeLessThanOrEqual($after)
        ->and(records($this->directory))->toHaveCount(3);
});

it('records the start and the duration of a query', function (): void {
    DB::connection()->getPdo()->sqliteCreateFunction('pause', fn () => usleep(20_000));
    Route::get('/slow', fn () => DB::select('select pause()'));

    $before = (int) (microtime(true) * 1_000_000);
    $this->get('/slow')->assertOk();
    $after = (int) (microtime(true) * 1_000_000);

    $query = recordsOf($this->directory, 'query')[0];

    expect($query['duration'])->toBeGreaterThanOrEqual(20_000)
        ->and($query['timestamp'])->toBeGreaterThanOrEqual($before)
        ->and($query['timestamp'] + $query['duration'])->toBeLessThanOrEqual($after);
});

it('never writes a bound value', function (): void {
    Route::get('/orders', function (): string {
        DB::select('select ? as "a", ? as "b"', ['marker', 'marker']);
        rescue(fn () => DB::select('select * from "missing" where "a" = ?', ['marker']), report: false);

        return 'orders';
    });

    $this->get('/orders')->assertOk();

    expect(recordsOf($this->directory, 'query'))->toHaveCount(1)
        ->and(spoolBytes($this->directory))->not->toContain('marker');
});

it('cuts very long sql', function (): void {
    Route::get('/orders', fn () => DB::select('select 1 as "'.str_repeat('é', 20_000).'"') ? 'orders' : '');

    $this->get('/orders')->assertOk();

    expect(strlen(recordsOf($this->directory, 'query')[0]['sql']))->toBeGreaterThan(32_760)->toBeLessThanOrEqual(32_768);
});

it('keeps sql that contains the path of the application', function (): void {
    $spool = $this->directory;
    Route::get('/products', function (): string {
        $this->app->setBasePath('/app');
        DB::select("select '/app/products'");

        try {
            DB::select("select missing from '/app/products'");
        } catch (QueryException $error) {
            report($error);
        }

        return 'products';
    });

    $this->get('/products')->assertOk();

    expect(recordsOf($spool, 'query')[0]['sql'])->toBe("select '/app/products'")
        ->and(recordsOf($spool, 'exception')[0]['message'])->toEndWith("select missing from '/app/products'");
});
