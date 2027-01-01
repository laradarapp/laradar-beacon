<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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

it('has nineteen settings, off by default and in the storage directory', function (): void {
    expect(require __DIR__.'/../config/laradar-beacon.php')->toBe([
        'enabled' => false,
        'url' => null,
        'token' => null,
        'proxy' => null,
        'ca_file' => null,
        'watcher_binary' => null,
        'spool' => storage_path('laradar'),
        'max_files' => 250_000,
        'max_bytes' => 5_368_709_120,
        'log_level' => 'debug',
        'ignore' => '',
        'sample_requests' => 1,
        'sample_jobs' => 1,
        'sample_commands' => 1,
        'sample_scheduled_tasks' => 1,
        'server_name' => null,
        'redact' => '',
        'user_name_attribute' => 'name',
        'user_username_attribute' => '',
    ]);
});

it('takes what is recorded from the environment', function (string $variable, string $setting): void {
    putenv("{$variable}=a value");

    try {
        expect((require __DIR__.'/../config/laradar-beacon.php')[$setting])->toBe('a value');
    } finally {
        putenv($variable);
    }
})->with([
    ['LARADAR_URL', 'url'],
    ['LARADAR_TOKEN', 'token'],
    ['LARADAR_WATCHER_BINARY', 'watcher_binary'],
    ['LARADAR_LOG_LEVEL', 'log_level'],
    ['LARADAR_IGNORE', 'ignore'],
    ['LARADAR_SAMPLE_REQUESTS', 'sample_requests'],
    ['LARADAR_SAMPLE_JOBS', 'sample_jobs'],
    ['LARADAR_SAMPLE_COMMANDS', 'sample_commands'],
    ['LARADAR_SAMPLE_SCHEDULED_TASKS', 'sample_scheduled_tasks'],
    ['LARADAR_SERVER_NAME', 'server_name'],
    ['LARADAR_REDACT', 'redact'],
    ['LARADAR_USER_NAME_ATTRIBUTE', 'user_name_attribute'],
    ['LARADAR_USER_USERNAME_ATTRIBUTE', 'user_username_attribute'],
]);

it('writes nothing for a request when requests are ignored', function (string $ignore, int $chunks): void {
    config(['laradar-beacon.ignore' => $ignore]);
    $this->enableBeacon();
    Route::get('/hello', fn () => 'hello');

    $this->get('/hello')->assertOk()->assertSee('hello');

    expect(glob("{$this->directory}/spool/ready/*"))->toHaveCount($chunks)
        ->and($this->logLines())->toBe([]);
})->with([
    'alone' => ['request', 0],
    'in a list' => [' unknown, Request,,', 0],
    'an unknown type' => ['requests', 1],
]);

it('takes a list as text or as an array', function (mixed $ignore, mixed $redact): void {
    config(['laradar-beacon.ignore' => $ignore, 'laradar-beacon.redact' => $redact]);
    $this->enableBeacon();
    Route::get('/hello', fn () => Log::info('A line.', ['IBAN' => 'marker', 'pin_code' => 'marker']) ?? 'hello');

    $this->get('/hello')->assertOk();

    expect(array_column(records($this->directory), 'type'))->toBe(['log'])
        ->and(records($this->directory)[0]['context'])->toBe(['IBAN' => '[redacted]', 'pin_code' => '[redacted]']);
})->with([
    'text' => ['user, Request', ' iban,PIN'],
    'an array' => [['user', ' Request', null], ['iban', 'PIN', 7, '']],
]);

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

it('records every type but the ignored one', function (?string $ignored): void {
    useDatabase();
    config(['laradar-beacon.ignore' => $ignored, 'cache.default' => 'array']);
    $this->enableBeacon();
    requestOfEveryType();

    $this->get('/everything')->assertOk();

    expect(array_values(array_unique(array_column(records($this->directory), 'type'))))->toBe(array_values(array_diff(
        ['query', 'outgoing_request', 'cache_event', 'exception', 'log', 'request', 'user'],
        [$ignored],
    )));
})->with([null, 'request', 'query', 'outgoing_request', 'exception', 'cache_event', 'log', 'user']);

it('reads every setting from a cached configuration', function (): void {
    useDatabase();
    $this->app->instance('config_loaded_from_cache', true);
    config(['cache.default' => 'array', 'laradar-beacon' => [
        'enabled' => true,
        'spool' => "{$this->directory}/spool",
        'max_files' => 2,
        'max_bytes' => 1_000_000,
        'log_level' => 'warning',
        'ignore' => 'cache_event, query',
        'redact' => 'iban',
        'user_name_attribute' => 'nickname',
        'user_username_attribute' => 'handle',
    ]]);
    $this->enableBeacon();
    requestOfEveryType();

    $this->get('/everything')->assertOk();

    expect(array_column(records($this->directory), 'type'))->toBe(['outgoing_request', 'exception', 'log', 'log', 'request', 'user'])
        ->and(recordsOf($this->directory, 'log')[1]['context'])->toBe(['iban' => '[redacted]', 'password' => '[redacted]'])
        ->and(recordsOf($this->directory, 'user')[0])->toMatchArray(['name' => 'Zed', 'username' => '@zoe']);

    // The first request left one chunk and the second leaves another, which is the limit.
    foreach ([2, 2] as $chunks) {
        ageUsage("{$this->directory}/spool");
        $this->get('/everything')->assertOk();

        expect(glob("{$this->directory}/spool/ready/*"))->toHaveCount($chunks);
    }
});

it('falls back when the configuration was cached by an earlier version', function (): void {
    useDatabase();
    $this->app->instance('config_loaded_from_cache', true);
    config(['cache.default' => 'array', 'laradar-beacon' => [
        'enabled' => true,
        'spool' => "{$this->directory}/spool",
        'max_files' => 250_000,
        'max_bytes' => 5_368_709_120,
    ]]);
    $this->enableBeacon();
    requestOfEveryType();

    $this->get('/everything')->assertOk();

    expect(array_column(records($this->directory), 'type'))
        ->toBe(['query', 'outgoing_request', 'cache_event', 'exception', 'log', 'log', 'log', 'request', 'user'])
        ->and(recordsOf($this->directory, 'log')[2]['context'])->toBe(['iban' => 'NL00', 'password' => '[redacted]'])
        ->and(recordsOf($this->directory, 'user')[0])->toMatchArray(['name' => 'Zoë', 'username' => 'zoe@example.com'])
        ->and(recordsOf($this->directory, 'request')[0]['server'])->toBe(gethostname());
});

it('is enabled by LARADAR_ENABLED, or else by a token', function (?string $value, bool $withToken, bool $withoutToken): void {
    putenv($value === null ? 'LARADAR_ENABLED' : "LARADAR_ENABLED={$value}");

    try {
        foreach (['LARADAR_TOKEN=ldr_marker' => $withToken, 'LARADAR_TOKEN=' => $withoutToken, 'LARADAR_TOKEN' => $withoutToken] as $token => $isEnabled) {
            putenv($token);

            expect((require __DIR__.'/../config/laradar-beacon.php')['enabled'])->toBe($isEnabled);
        }
    } finally {
        putenv('LARADAR_ENABLED');
        putenv('LARADAR_TOKEN');
    }
})->with([
    'not set' => [null, true, false],
    'empty' => ['', true, false],
    'null' => ['null', true, false],
    'true' => ['true', true, true],
    '1' => ['1', true, true],
    'false' => ['false', false, false],
    '0' => ['0', false, false],
    'a mistake' => ['yes', false, false],
]);

it('never records the token, even when the application logs its configuration', function (): void {
    $this->restartBeacon(['token' => 'ldr_marker']);
    Route::get('/hello', fn () => Log::info('Settings', ['all' => config('laradar-beacon')]) ?? 'hello');

    $this->get('/hello')->assertOk();

    expect(recordsOf($this->directory, 'log')[0]['context']['all']['token'])->toBe('[redacted]')
        ->and(spoolBytes($this->directory))->not->toContain('ldr_marker');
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

/**
 * A route that leaves at least one record of every type.
 */
function requestOfEveryType(): void
{
    Http::fake();
    Route::get('/everything', function (): string {
        Auth::setUser((new User)->forceFill([
            'id' => 1207, 'name' => 'Zoë', 'email' => 'zoe@example.com', 'nickname' => 'Zed', 'handle' => '@zoe',
        ]));
        DB::select('select 1');
        Http::get('https://example.com/');
        Cache::get('products');
        report(new DomainException('Out of stock'));
        Log::debug('A detail.');
        Log::warning('A warning.', ['iban' => 'NL00', 'password' => 'marker']);

        return 'everything';
    });
}
