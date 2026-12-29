<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Support\Carbon;
use Ramsey\Uuid\Uuid;
use RuntimeException;

use function in_array;

/**
 * Knows whether the spool has reached its size or file limit.
 *
 * The last result is kept in the `usage` file described in tests/Formats/README.md. Its modification
 * time says when the spool was last measured, or when a process claimed the check.
 */
final class SpoolUsage
{
    public const int DEFAULT_MAX_FILES = 250_000;

    public const int DEFAULT_MAX_BYTES = 5 * 1024 ** 3;

    public const string FILES = 'files';

    public const string BYTES = 'bytes';

    private const string OK = 'ok';

    private const int SECONDS_BETWEEN_CHECKS = 60;

    /**
     * Reading the size of every file in a large spool takes over a second on macOS. Beyond this many
     * files, one in SAMPLE_EVERY is read and counted that many times.
     */
    private const int SIZED_FILES = 10_000;

    private const int SAMPLE_EVERY = 32;

    private ?int $claimFailedAt = null;

    public function __construct(
        private readonly string $path,
        public readonly int $maxFiles,
        public readonly int $maxBytes,
    ) {}

    /**
     * The limit that the last measurement found reached, if any. This never measures.
     *
     * @return self::FILES|self::BYTES|null
     */
    public function reached(): ?string
    {
        $word = trim((string) @file_get_contents("{$this->path}/usage"));

        return in_array($word, [self::FILES, self::BYTES], true) ? $word : null;
    }

    /**
     * Count the spool, unless that was done less than a minute ago. In a large spool this takes long
     * enough to notice, so it must never run before a response has been sent.
     */
    public function measure(): void
    {
        if ($this->isRecent($this->checkedAt()) || $this->isRecent($this->claimFailedAt)) {
            return;
        }

        // The claim stops other processes from counting too. It repeats the previous result, or they
        // would resume writing to a full spool in the meantime.
        if (! $this->store($this->reached() ?? self::OK)) {
            $this->claimFailedAt = $this->now();

            throw new RuntimeException("Could not replace the usage file in {$this->path}.");
        }

        if (! $this->store($this->count())) {
            throw new RuntimeException("Could not replace the usage file in {$this->path}.");
        }
    }

    private function count(): string
    {
        [$batches, $batchBytes] = $this->countDirectory("{$this->path}/batches", PHP_INT_MAX);
        [$chunks, $chunkBytes] = $this->countDirectory("{$this->path}/ready", self::SIZED_FILES);

        return match (true) {
            $batches + $chunks >= $this->maxFiles => self::FILES,
            $batchBytes + $chunkBytes >= $this->maxBytes => self::BYTES,
            default => self::OK,
        };
    }

    /**
     * The number of files in a directory and their total size, estimated beyond the first $sized files.
     *
     * @return array{int, int}
     */
    private function countDirectory(string $directory, int $sized): array
    {
        $handle = @opendir($directory);

        if ($handle === false) {
            clearstatcache(true, $directory);

            return file_exists($directory)
                ? throw new RuntimeException("Could not read {$directory}.")
                : [0, 0];
        }

        $files = 0;
        $bytes = 0;

        while (($name = readdir($handle)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            // The watcher may delete a file at any moment, which leaves it without a size.
            if ($files < $sized) {
                $bytes += (int) @filesize("{$directory}/{$name}");
            } elseif (($files - $sized) % self::SAMPLE_EVERY === 0) {
                $bytes += (int) @filesize("{$directory}/{$name}") * self::SAMPLE_EVERY;
            }

            $files++;
        }

        closedir($handle);

        return [$files, $bytes];
    }

    private function store(string $word): bool
    {
        $temporary = "{$this->path}/tmp/".Uuid::uuid7()->toString().'.usage';

        return SpoolFile::store($temporary, "{$this->path}/usage", "{$word}\n");
    }

    private function checkedAt(): ?int
    {
        clearstatcache(true, "{$this->path}/usage");

        return @filemtime("{$this->path}/usage") ?: null;
    }

    /**
     * A time in the future is not recent, or a clock that was set back would switch the limits off.
     */
    private function isRecent(?int $time): bool
    {
        $age = $time === null ? null : $this->now() - $time;

        return $age !== null && $age >= 0 && $age < self::SECONDS_BETWEEN_CHECKS;
    }

    private function now(): int
    {
        return Carbon::now()->getTimestamp();
    }
}
