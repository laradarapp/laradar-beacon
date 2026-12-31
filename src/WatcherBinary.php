<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;
use Ramsey\Uuid\Uuid;
use RuntimeException;

use function dirname;
use function is_string;

/**
 * Finds the program laradar-watcher: the one the user installed, or a released one that is downloaded once.
 *
 * What it throws is shown to whoever runs the command.
 */
final readonly class WatcherBinary
{
    private const int DOWNLOAD_SECONDS = 120;

    public function __construct(private WatcherRelease $release) {}

    /**
     * The name of the released binary for a system, as PHP names the two.
     */
    public static function nameFor(string $system, string $processor): ?string
    {
        return match ([$system, $processor]) {
            ['Linux', 'x86_64'], ['Linux', 'amd64'] => 'laradar-watcher-linux-x86_64',
            ['Linux', 'aarch64'], ['Linux', 'arm64'] => 'laradar-watcher-linux-arm64',
            ['Darwin', 'arm64'] => 'laradar-watcher-macos-arm64',
            default => null,
        };
    }

    /**
     * The full path of a binary that can be run. Only without a configured one is it downloaded, unless that was done before.
     */
    public function path(mixed $configured): string
    {
        if (is_string($configured) && $configured !== '') {
            return $this->configured($configured);
        }

        $name = self::nameFor(PHP_OS_FAMILY, php_uname('m'));

        if ($name === null) {
            throw new RuntimeException('There is no laradar-watcher for '.PHP_OS_FAMILY.' on '.php_uname('m').'. If you have built one, set LARADAR_WATCHER_BINARY to its full path.');
        }

        $checksum = $this->release->checksums[$name] ?? null;

        if ($checksum === null || $this->release->address === WatcherRelease::NO_ADDRESS) {
            throw new RuntimeException("There is no released {$name} yet. Set LARADAR_WATCHER_BINARY to the full path of a laradar-watcher.");
        }

        $path = storage_path("app/laradar-watcher/{$this->release->version}/{$name}");
        $this->removeLeftovers(dirname($path));

        if (! $this->matches($path, $checksum) || ! is_executable($path)) {
            $this->download("{$this->release->address}/{$name}", $path, $checksum);
        }

        return $path;
    }

    private function configured(string $path): string
    {
        if (! str_starts_with($path, '/') || ! is_file($path) || ! is_executable($path)) {
            throw new RuntimeException("LARADAR_WATCHER_BINARY must be the full path of a program that this user can run, and {$path} is not.");
        }

        return $path;
    }

    /**
     * Nothing has the final name before its checksum was right, so an interrupted download is never run.
     */
    private function download(string $url, string $path, string $checksum): void
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0o755, recursive: true) && ! is_dir($directory)) {
            throw new RuntimeException("Could not create {$directory}.");
        }

        // Its form is what removeLeftovers() looks for.
        $temporary = "{$directory}/".Uuid::uuid7()->toString().'.tmp';

        try {
            $response = Http::timeout(self::DOWNLOAD_SECONDS)->sink($temporary)->get($url);

            if (! $response->successful()) {
                throw new RuntimeException("Could not download {$url}: the answer was {$response->status()}.");
            }

            if (! $this->matches($temporary, $checksum)) {
                throw new RuntimeException("The download from {$url} was deleted, because its checksum is not the one that this version of laradar-beacon expects.");
            }

            if (! @chmod($temporary, 0o755) || ! @rename($temporary, $path)) {
                throw new RuntimeException("Could not write {$path}.");
            }
        } catch (HttpClientException $exception) {
            throw new RuntimeException("Could not download {$url}: {$exception->getMessage()}");
        } finally {
            @unlink($temporary);
        }
    }

    /**
     * Delete what a download left that was stopped before it could tidy up. One that still runs is younger than the
     * time it may take, and belongs to another process.
     */
    private function removeLeftovers(string $directory): void
    {
        foreach (glob("{$directory}/*.tmp") ?: [] as $file) {
            if (Uuid::isValid(basename($file, '.tmp')) && time() - (int) @filemtime($file) > self::DOWNLOAD_SECONDS) {
                @unlink($file);
            }
        }
    }

    private function matches(string $path, string $checksum): bool
    {
        return is_file($path) && hash_equals($checksum, (string) @hash_file('sha256', $path));
    }
}
