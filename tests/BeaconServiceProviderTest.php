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

it('has two settings, off by default and in the storage directory', function (): void {
    expect(require __DIR__.'/../config/laradar-beacon.php')->toBe([
        'enabled' => false,
        'spool' => storage_path('laradar'),
    ]);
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
