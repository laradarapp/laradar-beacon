<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

use function dirname;

/**
 * Tells the application's log about spool problems, in one line per minute at most.
 *
 * The minute is remembered as an empty directory in the system's temporary directory. It cannot be in the
 * spool, which may be what is broken, and PHP-FPM workers share no memory. Only one process can create
 * the marker of a minute, and it is never changed afterwards, because a process of another system user
 * would not be allowed to.
 *
 * Every local user can write there and guess the name. A directory is safe, where a file is not:
 * mkdir() and rmdir() never follow a link that someone else has put in its place.
 */
final readonly class FaultLog
{
    /** How each line starts, by which the package recognises its own. */
    public const string PREFIX = 'Laradar could not record: ';

    private string $markers;

    public function __construct(string $spool)
    {
        $this->markers = sys_get_temp_dir().'/laradar-beacon-'.hash('xxh128', $spool).'-';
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
        $marker = $this->markers.gmdate('YmdHi', time());

        if (! @mkdir($marker, 0o700)) {
            return false;
        }

        foreach (glob($this->markers.str_repeat('[0-9]', 12)) ?: [] as $other) {
            if ($other < $marker) {
                // In a sticky directory, another user's marker stays until that user's next one.
                @rmdir($other);
            }
        }

        return true;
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
