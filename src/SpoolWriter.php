<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Ramsey\Uuid\Uuid;
use RuntimeException;

use function dirname;
use function strlen;

/**
 * Writes chunks to the spool described in tests/Formats/README.md.
 *
 * PHP warnings are silenced and every result is checked instead, so that the host application's
 * error handler never hears about a spool it does not know exists.
 */
final readonly class SpoolWriter
{
    /**
     * The web, queue and watcher users share these directories through a common group.
     */
    private const int DIRECTORY_MODE = 0o2775;

    /**
     * The watcher is another user, and must be able to read every chunk whatever the application's umask.
     */
    private const int FILE_MODE = 0o640;

    public function __construct(private string $path) {}

    /**
     * Store lines as one new chunk, which is complete as soon as it appears in ready/.
     */
    public function write(string $lines): void
    {
        $this->prepare();

        $name = Uuid::uuid7()->toString().'.ndjson';
        $temporary = "{$this->path}/tmp/{$name}";

        $stored = @file_put_contents($temporary, $lines) === strlen($lines)
            && @chmod($temporary, self::FILE_MODE)
            && @rename($temporary, "{$this->path}/ready/{$name}");

        if (! $stored) {
            @unlink($temporary);

            throw new RuntimeException("Could not write a chunk to {$this->path}.");
        }
    }

    private function prepare(): void
    {
        $this->ensureDirectory($this->path);

        if (! is_file("{$this->path}/.gitignore")) {
            @file_put_contents("{$this->path}/.gitignore", "*\n");
        }

        $this->ensureDirectory("{$this->path}/tmp");
        $this->ensureDirectory("{$this->path}/ready");
    }

    private function ensureDirectory(string $path): void
    {
        if (is_dir($path)) {
            return;
        }

        if (@mkdir($path)) {
            // mkdir() applies the umask, which would drop the group's write access.
            @chmod($path, self::DIRECTORY_MODE);

            return;
        }

        // Another process may have created it in the meantime.
        clearstatcache(true, $path);

        if (! is_dir($path)) {
            throw new RuntimeException('Could not create '.basename($path).' in '.dirname($path).'.');
        }
    }
}
