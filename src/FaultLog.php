<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

use function dirname;

/**
 * Tells the application's log about spool problems, in one line per minute at most.
 *
 * The minute is remembered as a marker file in the system's temporary directory. It cannot be in the
 * spool, which may be what is broken, and PHP-FPM workers share no memory. Only one process can create
 * the marker of a minute, and it is never changed afterwards, because a process of another system user
 * would not be allowed to.
 */
final readonly class FaultLog
{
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
                Log::warning('Laradar could not record: '.$this->describe($fault));
            }
        } catch (Throwable) {
            // Never the host application's problem.
        }
    }

    private function claimMinute(): bool
    {
        $marker = $this->markers.Carbon::now('UTC')->format('YmdHi');
        $handle = @fopen($marker, 'x');

        if ($handle === false) {
            return false;
        }

        fclose($handle);

        foreach (glob("{$this->markers}*") ?: [] as $other) {
            if ($other < $marker) {
                // In a sticky directory, another user's marker stays until that user's next one.
                @unlink($other);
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
