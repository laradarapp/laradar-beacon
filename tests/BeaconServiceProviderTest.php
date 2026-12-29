<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Laradar\Beacon\BeaconServiceProvider;
use Symfony\Component\Finder\Finder;

it('does nothing until it is enabled', function (): void {
    Route::get('/hello', fn () => 'hello');

    $this->get('/hello')->assertOk();

    expect(Event::hasListeners(RequestHandled::class))->toBeFalse()
        ->and("{$this->directory}/spool")->not->toBeDirectory();
});

it('is enabled by exactly true', function (mixed $value): void {
    config(['laradar-beacon.enabled' => $value]);
    $this->app->register(BeaconServiceProvider::class, force: true);

    expect(Event::hasListeners(RequestHandled::class))->toBeFalse();
})->with([null, false, 1, '1', 'yes']);

it('has four settings, off by default and in the storage directory', function (): void {
    expect(require __DIR__.'/../config/laradar-beacon.php')->toBe([
        'enabled' => false,
        'spool' => storage_path('laradar'),
        'max_files' => 250_000,
        'max_bytes' => 5_368_709_120,
    ]);
});

it('takes the spool limits from the environment', function (): void {
    putenv('LARADAR_SPOOL_MAX_FILES=5');
    putenv('LARADAR_SPOOL_MAX_BYTES=1000000');

    try {
        expect(require __DIR__.'/../config/laradar-beacon.php')
            ->toMatchArray(['max_files' => 5, 'max_bytes' => 1_000_000]);
    } finally {
        putenv('LARADAR_SPOOL_MAX_FILES');
        putenv('LARADAR_SPOOL_MAX_BYTES');
    }
});

it('falls back to the default for a limit that is not a plain number', function (string $value): void {
    putenv("LARADAR_SPOOL_MAX_FILES={$value}");
    putenv("LARADAR_SPOOL_MAX_BYTES={$value}");

    try {
        expect(require __DIR__.'/../config/laradar-beacon.php')
            ->toMatchArray(['max_files' => 250_000, 'max_bytes' => 5_368_709_120]);
    } finally {
        putenv('LARADAR_SPOOL_MAX_FILES');
        putenv('LARADAR_SPOOL_MAX_BYTES');
    }
})->with(['', '5GB', '-1', '1.5', '1e6', 'true', 'null', 'none']);

it('records with a configuration cached before the limits existed', function (): void {
    $this->app->instance('config_loaded_from_cache', true);
    config(['laradar-beacon' => ['enabled' => true, 'spool' => "{$this->directory}/spool"]]);
    $this->enableBeacon();
    Route::get('/hello', fn () => 'hello');

    $this->get('/hello')->assertOk();

    expect(config('laradar-beacon'))->not->toHaveKeys(['max_files', 'max_bytes'])
        ->and(glob("{$this->directory}/spool/ready/*"))->toHaveCount(1);
});

it('is enabled by LARADAR_ENABLED=true', function (): void {
    putenv('LARADAR_ENABLED=true');

    try {
        expect((require __DIR__.'/../config/laradar-beacon.php')['enabled'])->toBeTrue();
    } finally {
        putenv('LARADAR_ENABLED');
    }
});

it('reads the environment only in its config file', function (): void {
    $files = Finder::create()->files()->in(__DIR__.'/../src')->contains('/\b(env|getenv)\s*\(|\$_ENV|\$_SERVER|\bEnv::/');

    expect(iterator_to_array($files))->toBe([]);
});

it('leaves the application alone when it cannot be wired', function (): void {
    config(['laradar-beacon.spool' => ['not a path']]);
    $this->enableBeacon();
    Route::get('/hello', fn () => 'hello');

    $this->get('/hello')->assertOk()->assertSee('hello');
});
