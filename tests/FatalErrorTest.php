<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Process;

/**
 * Handle one request in a process of its own. Gives what that process printed.
 *
 * @param  array<string, string>  $environment
 */
function endFatally(string $directory, string $uri, bool $enabled = true, array $environment = []): string
{
    $base = "{$directory}/application";

    foreach (['bootstrap/cache', 'storage/logs', 'storage/framework/views'] as $path) {
        (new Filesystem)->ensureDirectoryExists("{$base}/{$path}");
    }

    file_put_contents("{$base}/declared-twice.php", "<?php\n\nfunction declared_twice() {}\nfunction declared_twice() {}\n");

    return Process::env([
        'APP_ENV' => 'production',
        'APP_DEBUG' => 'false',
        'APP_RUNNING_IN_CONSOLE' => 'false',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => ':memory:',
        'LOG_CHANNEL' => 'single',
        'LARADAR_ENABLED' => $enabled ? 'true' : 'false',
        ...$environment,
    ])->run([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', __DIR__.'/fatal.php', $base, $uri])->output();
}

it('records a request that ends in a fatal error', function (string $uri, string $path, string $message): void {
    $output = endFatally($this->directory, $uri);
    $spool = "{$this->directory}/application/storage/laradar";
    rename($spool, "{$this->directory}/spool");

    $records = records($this->directory);

    expect(array_column($records, 'type'))->toBe(['query', 'exception', 'log', 'request'])
        ->and($records[1])->toMatchArray(['handled' => false])
        ->and($records[1]['message'])->toContain($message)
        ->and($records[3])->toMatchArray(['method' => 'GET', 'path' => $path, 'status' => 500])
        ->and($records[3]['duration'])->toBeGreaterThan(0)
        ->and(array_unique(array_column($records, 'execution_id')))->toHaveCount(1)
        ->and($output)->toContain('Server Error')->toBe(endFatally($this->directory, $uri, enabled: false))
        ->and($spool)->not->toBeDirectory();
})->with([
    'a function declared twice' => ['/declared-twice/7', '/declared-twice/{item}', 'Cannot redeclare'],
    'out of memory at once' => ['/out-of-memory/at-once', '/out-of-memory/{item}', 'Allowed memory size'],
    'out of memory little by little' => ['/out-of-memory/little-by-little', '/out-of-memory/{item}', 'Allowed memory size'],
]);

it('records the user only when the application had looked it up', function (string $signedIn, array $types, ?string $user): void {
    endFatally($this->directory, '/declared-twice/7', environment: ['SIGNED_IN' => $signedIn, 'SESSION_DRIVER' => 'array']);
    rename("{$this->directory}/application/storage/laradar", "{$this->directory}/spool");

    $records = records($this->directory);

    expect(array_column($records, 'type'))->toBe($types)
        ->and($records[3]['user'] ?? null)->toBe($user)
        ->and($records[1]['user'] ?? null)->toBe($user);
})->with([
    'looked up' => ['resolved', ['query', 'exception', 'log', 'request', 'user'], '1207'],
    'only a session' => ['session', ['query', 'exception', 'log', 'request'], null],
]);
