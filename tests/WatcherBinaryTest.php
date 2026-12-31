<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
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

it('keeps nothing of a download that breaks off', function (string $status): void {
    // A real server, because a faked answer is always whole.
    $server = Process::start([PHP_BINARY, '-r', <<<'CODE'
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo stream_socket_get_name($server, false), "\n";
        $client = stream_socket_accept($server, 20);
        while (trim((string) fgets($client)) !== '');
        fwrite($client, "HTTP/1.1 {$argv[1]}\r\nContent-Length: 1000\r\n\r\nthe pro");
        CODE, $status]);
    for ($waited = 0; $waited < 100 && ! str_contains($server->output(), "\n"); $waited++) {
        usleep(50_000);
    }
    $binary = new WatcherBinary(new WatcherRelease('1.2.3', 'http://'.trim($server->output()), [$this->name => hash('sha256', 'the program')]));

    expect(fn () => $binary->path(null))->toThrow(RuntimeException::class, 'Could not download')
        ->and(scandir(dirname($this->path)))->toBe(['.', '..']);
})->with(['200 OK', '500 Internal Server Error']);

it('removes what a stopped download left, and nothing else', function (): void {
    Http::fake(['*' => Http::response('the program')]);
    $directory = dirname($this->path);
    mkdir($directory, recursive: true);
    $stale = "{$directory}/01a2c150-1c40-7a52-8f03-6b1e94d7c2a8.tmp";
    $running = "{$directory}/01a2c150-1c40-7a52-8f03-6b1e94d7c2a9.tmp";

    foreach ([$stale, $running, "{$directory}/notes.tmp", "{$directory}/notes"] as $file) {
        file_put_contents($file, 'the pro');
        touch($file, time() - ($file === $running ? 60 : 600));
    }

    $this->binary->path(null);

    expect(array_values(array_diff(scandir($directory), ['.', '..'])))->toBe([basename($running), $this->name, 'notes', 'notes.tmp']);

    // Also once the program is there.
    touch($running, time() - 600);
    $this->binary->path(null);

    expect($running)->not->toBeFile();
});

it('knows the address and a checksum of every released binary', function (): void {
    $release = new WatcherRelease;

    expect($release->address)->toBe("https://github.com/laradarapp/laradar-watcher/releases/download/v{$release->version}")
        ->and($release->checksums)->toHaveKeys(['laradar-watcher-linux-arm64', 'laradar-watcher-linux-x86_64', 'laradar-watcher-macos-arm64'])
        ->toHaveCount(3)
        ->each->toMatch('/^[0-9a-f]{64}$/');
});

it('downloads nothing without a checksum', function (): void {
    Http::fake();

    expect(fn () => (new WatcherBinary(new WatcherRelease('1.2.3', RELEASE_ADDRESS, [])))->path(null))->toThrow(RuntimeException::class, 'Set LARADAR_WATCHER_BINARY');
    Http::assertNothingSent();
});

it('takes the binary that the user installed, whatever was released', function (): void {
    Http::fake();

    expect($this->binary->path('/bin/sh'))->toBe('/bin/sh');
    Http::assertNothingSent();
});

it('refuses a configured path that cannot be run', function (string $path): void {
    expect(fn () => $this->binary->path($path))->toThrow(RuntimeException::class, "and {$path} is not.");
})->with(['/missing', 'bin/sh', '/bin', __FILE__]);
