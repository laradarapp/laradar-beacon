<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laradar\Beacon\WatcherBinary;
use Laradar\Beacon\WatcherRelease;

const RELEASE_ADDRESS = 'https://releases.example/v1.2.3';

beforeEach(function (): void {
    $this->app->useStoragePath("{$this->directory}/storage");
    $this->name = WatcherBinary::nameFor(PHP_OS_FAMILY, php_uname('m')) ?? $this->markTestSkipped('There is no binary for this system.');
    $this->path = "{$this->directory}/storage/app/laradar-watcher/1.2.3/{$this->name}";
    $this->binary = new WatcherBinary(new WatcherRelease('1.2.3', RELEASE_ADDRESS, [$this->name => hash('sha256', 'the program')]));
});

it('knows which systems have a binary', function (string $system, string $processor, ?string $name): void {
    expect(WatcherBinary::nameFor($system, $processor))->toBe($name);
})->with([
    ['Linux', 'x86_64', 'laradar-watcher-linux-x86_64'],
    ['Linux', 'aarch64', 'laradar-watcher-linux-arm64'],
    ['Darwin', 'arm64', 'laradar-watcher-macos-arm64'],
    ['Darwin', 'x86_64', null],
    ['Windows', 'AMD64', null],
    ['Linux', 'armv7l', null],
]);

it('downloads the binary once', function (): void {
    Http::fake([RELEASE_ADDRESS."/{$this->name}" => Http::response('the program')]);

    expect($this->binary->path(null))->toBe($this->path)
        ->and($this->binary->path(''))->toBe($this->path)
        ->and(file_get_contents($this->path))->toBe('the program')
        ->and(fileperms($this->path) & 0o777)->toBe(0o755)
        ->and(scandir(dirname($this->path)))->toBe(['.', '..', $this->name]);
    Http::assertSentCount(1);
});

it('replaces a copy that was changed', function (): void {
    Http::fake(['*' => Http::response('the program')]);
    mkdir(dirname($this->path), recursive: true);
    file_put_contents($this->path, 'another program');
    chmod($this->path, 0o755);

    $this->binary->path(null);

    expect(file_get_contents($this->path))->toBe('the program');
});

it('keeps nothing of a download that failed', function (Closure $answer, string $message): void {
    Http::fake(['*' => $answer]);

    expect(fn () => $this->binary->path(null))->toThrow(RuntimeException::class, $message)
        ->and(scandir(dirname($this->path)))->toBe(['.', '..']);
})->with([
    'another content' => [fn () => Http::response('another program'), 'was deleted, because its checksum is not the one'],
    'not found' => [fn () => Http::response('the program', 404), 'the answer was 404.'],
    'no connection' => [fn () => Http::failedConnection('Could not resolve host'), 'Could not resolve host'],
]);

it('downloads nothing before there is a release', function (WatcherRelease $release): void {
    Http::fake();

    expect(fn () => (new WatcherBinary($release))->path(null))->toThrow(RuntimeException::class, 'Set LARADAR_WATCHER_BINARY');
    Http::assertNothingSent();
})->with([
    'without an address' => fn () => new WatcherRelease('1.2.3', checksums: [$this->name => 'any']),
    'without a checksum' => fn () => new WatcherRelease('1.2.3', RELEASE_ADDRESS),
]);

it('takes the binary that the user installed, whatever was released', function (): void {
    Http::fake();

    expect($this->binary->path('/bin/sh'))->toBe('/bin/sh');
    Http::assertNothingSent();
});

it('refuses a configured path that cannot be run', function (string $path): void {
    expect(fn () => $this->binary->path($path))->toThrow(RuntimeException::class, "and {$path} is not.");
})->with(['/missing', 'bin/sh', '/bin', __FILE__]);
