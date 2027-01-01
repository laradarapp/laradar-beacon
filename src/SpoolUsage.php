<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Ramsey\Uuid\Uuid;
use RuntimeException;

use function in_array;
use function is_string;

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

    /** More than any word in the usage file takes. */
    private const int MAX_WORD_BYTES = 16;

    /**
     * Reading the size of every file in a large spool takes over a second on macOS. Beyond this many
     * files, one in SAMPLE_EVERY is read and counted that many times.
     */
    private const int SIZED_FILES = 10_000;

    private const int SAMPLE_EVERY = 32;

    /**
     * When this process last failed to share a result through the usage file.
     */
    private ?int $failedAt = null;

    /**
     * What this process counted itself, for when it could not share it.
     */
    private ?string $unshared = null;

    public function __construct(
        private readonly string $path,
        public readonly int $maxFiles,
        public readonly int $maxBytes,
    ) {}

    /**
     * A limit from the environment. Anything but a plain number, such as `5GB`, gives the default:
     * converting it would limit the spool to 5 bytes.
     */
    public static function limit(mixed $value, int $default): int
    {
        return is_string($value) && ctype_digit($value) ? (int) $value : $default;
    }

    /**
     * The limit that the last measurement found reached, if any. This never measures.
     *
     * @return self::FILES|self::BYTES|null
     */
    public function reached(): ?string
    {
        $word = $this->unshared ?? $this->shared();

        return in_array($word, [self::FILES, self::BYTES], true) ? $word : null;
    }

    /**
     * Count the spool, unless that was done less than a minute ago. In a large spool this takes long
     * enough to notice, so it must never run before a response has been sent.
     */
    public function measure(): void
    {
        if ($this->isRecent($this->failedAt)) {
            return;
        }

        $this->unshared = null;

        if ($this->isRecent($this->checkedAt())) {
            return;
        }

        $temporary = $this->temporaryFile();

        // The claim stops other processes from counting too. It repeats the previous result, or they
        // would resume writing to a full spool in the meantime.
        if (! $this->create($temporary, $this->reached() ?? self::OK)) {
            $this->failedAt = time();

            // Chunks go through tmp/ as well, so none can be written now and there is no need to count.
            throw new RuntimeException("Could not write to {$this->path}/tmp.");
        }

        $shared = SpoolFile::move($temporary, "{$this->path}/usage");
        [$result, $unreadable] = $this->count();
        $temporary = $this->temporaryFile();
        $shared = $shared
            && $this->create($temporary, $result)
            && SpoolFile::move($temporary, "{$this->path}/usage");

        if (! $shared) {
            $this->failedAt = time();
            $this->unshared = $result;
        }

        if ($unreadable !== []) {
            throw new RuntimeException('Could not read '.implode(' or ', $unreadable).', so the spool may pass its limits.');
        }

        if (! $shared) {
            throw new RuntimeException("Could not replace the usage file in {$this->path}.");
        }
    }

    /**
     * What the usage file says. Reading a pipe in its place would wait for somebody to write to it, and a link may lead
     * to one or to a file of any size.
     */
    private function shared(): string
    {
        $file = "{$this->path}/usage";

        return is_file($file) && ! is_link($file)
            ? trim((string) @file_get_contents($file, length: self::MAX_WORD_BYTES))
            : '';
    }

    /**
     * The result, and the directories that could not be read. Without those it is a lower bound.
     *
     * @return array{string, list<string>}
     */
    private function count(): array
    {
        $files = 0;
        $bytes = 0;
        $unreadable = [];

        foreach (['batches' => PHP_INT_MAX, 'ready' => self::SIZED_FILES] as $name => $sized) {
            $counted = $this->countDirectory("{$this->path}/{$name}", $sized);

            if ($counted === null) {
                $unreadable[] = "{$this->path}/{$name}";

                continue;
            }

            $files += $counted[0];
            $bytes += $counted[1];
        }

        return [match (true) {
            $files >= $this->maxFiles => self::FILES,
            $bytes >= $this->maxBytes => self::BYTES,
            default => self::OK,
        }, $unreadable];
    }

    /**
     * The number of files in a directory and their total size, estimated beyond the first $sized files.
     * Null when the directory exists but cannot be read.
     *
     * @return array{int, int}|null
     */
    private function countDirectory(string $directory, int $sized): ?array
    {
        $handle = @opendir($directory);

        if ($handle === false) {
            clearstatcache(true, $directory);

            return file_exists($directory) ? null : [0, 0];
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

    private function temporaryFile(): string
    {
        return "{$this->path}/tmp/".Uuid::uuid7()->toString().'.usage';
    }

    /**
     * Write a usage file under tmp/, dated by this host. A file server's clock may differ, and then
     * every request would find the result out of date.
     */
    private function create(string $temporary, string $word): bool
    {
        if (! SpoolFile::create($temporary, "{$word}\n")) {
            return false;
        }

        @touch($temporary, time());

        return true;
    }

    private function checkedAt(): ?int
    {
        clearstatcache(true, "{$this->path}/usage");

        return @filemtime("{$this->path}/usage") ?: null;
    }

    /**
     * Hosts that share a spool may disagree by a few seconds. A time further in the future is not
     * recent, or a clock that was set back would switch the limits off.
     */
    private function isRecent(?int $time): bool
    {
        return $time !== null && abs(time() - $time) < self::SECONDS_BETWEEN_CHECKS;
    }
}
