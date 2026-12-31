<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Ramsey\Uuid\Uuid;
use RuntimeException;

use function dirname;
use function function_exists;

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

    private const int MIN_FREE_BYTES = 1024 ** 3;

    public function __construct(
        private string $path,
        private SpoolUsage $usage,
        private int $minFreeBytes = self::MIN_FREE_BYTES,
    ) {}

    /**
     * Check the size of the spool, at most once a minute. Only call this after the response has been sent.
     */
    public function measure(): void
    {
        $this->prepare();

        $this->usage->measure();
    }

    /**
     * Store lines as one new chunk, which is complete as soon as it appears in ready/.
     *
     * This may run before the response has been sent, so it relies on the last measurement.
     */
    public function write(string $lines): void
    {
        $this->prepare();

        $this->refuseWhenFull();

        $name = Uuid::uuid7()->toString().'.ndjson';

        if (! SpoolFile::store("{$this->path}/tmp/{$name}", "{$this->path}/ready/{$name}", $lines)) {
            throw new RuntimeException("Could not write a chunk to {$this->path}.");
        }
    }

    /**
     * Create whatever is missing of the spool.
     */
    public function prepare(): void
    {
        $this->ensureDirectory($this->path);

        if (! is_file("{$this->path}/.gitignore")) {
            @file_put_contents("{$this->path}/.gitignore", "*\n");
        }

        $this->ensureDirectory("{$this->path}/tmp");
        $this->ensureDirectory("{$this->path}/ready");
    }

    /**
     * Free space that cannot be read does not stop recording. The other two limits still apply then.
     */
    private function refuseWhenFull(): void
    {
        // Some hosts disable the function, which removes it.
        $free = function_exists('disk_free_space') ? @disk_free_space($this->path) : false;

        if ($free !== false && $free < $this->minFreeBytes) {
            throw new RuntimeException("Recording stopped: the disk of {$this->path} has less than {$this->minFreeBytes} bytes free.");
        }

        $limit = match ($this->usage->reached()) {
            SpoolUsage::FILES => "{$this->usage->maxFiles} files (LARADAR_SPOOL_MAX_FILES)",
            SpoolUsage::BYTES => "{$this->usage->maxBytes} bytes (LARADAR_SPOOL_MAX_BYTES)",
            null => null,
        };

        if ($limit !== null) {
            throw new RuntimeException("Recording stopped: {$this->path} has reached its limit of {$limit}.");
        }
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
