<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

use function dirname;
use function function_exists;
use function storage_path;

/**
 * Tells the application's log about spool problems, in one line per minute at most.
 *
 * The minute is remembered as an empty directory in the system's temporary directory. It cannot be in the
 * spool, which may be what is broken, and PHP-FPM workers share no memory. Only one process can create
 * the marker of a minute. Each system user of the application has markers of its own, and so a line of its own.
 *
 * Every local user can write there and guess the name. A directory is safe, where a file is not:
 * mkdir() and rmdir() never follow a link that someone else has put in its place. Nor can they silence the
 * log: when the marker of a minute is not a directory of this user, the application's storage directory
 * takes its place, where other users of the machine cannot write.
 */
final readonly class FaultLog
{
    /** How each line starts, by which the package recognises its own. */
    public const string PREFIX = 'Laradar could not record: ';

    /** What the name of each marker begins with. */
    private string $prefix;

    /** The system user of this process, or null where PHP cannot tell. */
    private ?int $user;

    public function __construct(string $spool)
    {
        $this->user = function_exists('posix_geteuid') ? posix_geteuid() : null;
        $this->prefix = '/laradar-beacon-'.hash('xxh128', $spool).'-'.($this->user ?? 'all').'-';
    }

    /**
     * Log the fault, unless one was logged this minute. Nothing thrown in here reaches the caller.
     */
    public function report(Throwable $fault): void
    {
        try {
            if ($this->claimMinute()) {
                Log::warning(self::PREFIX.$this->describe($fault));
            }
        } catch (Throwable) {
            // Never the host application's problem.
        }
    }

    private function claimMinute(): bool
    {
        $minute = gmdate('YmdHi', time());

        return $this->claimIn(sys_get_temp_dir(), $minute)
            ?? $this->claimIn(storage_path('framework'), $minute)
            ?? false;
    }

    /**
     * Whether this process is the first of its user in that minute. Null when the directory cannot tell.
     */
    private function claimIn(string $directory, string $minute): ?bool
    {
        $markers = $directory.$this->prefix;

        if (! @mkdir($markers.$minute, 0o700)) {
            return $this->isOwn($markers.$minute) ? false : null;
        }

        foreach (glob($markers.str_repeat('[0-9]', 12)) ?: [] as $other) {
            if ($other < $markers.$minute) {
                @rmdir($other);
            }
        }

        return true;
    }

    private function isOwn(string $marker): bool
    {
        clearstatcache(true, $marker);

        return ! is_link($marker)
            && is_dir($marker)
            && ($this->user === null || @fileowner($marker) === $this->user);
    }

    /**
     * Only the package's own messages are known to hold none of the application's data.
     */
    private function describe(Throwable $fault): string
    {
        return $fault::class === RuntimeException::class && dirname($fault->getFile()) === __DIR__
            ? $fault->getMessage()
            : get_debug_type($fault);
    }
}
