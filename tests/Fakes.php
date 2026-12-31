<?php

declare(strict_types=1);

namespace Laradar\Beacon\Tests;

use Closure;

/**
 * What the functions in tests/functions.php do instead of PHP's own, until the end of the test.
 */
final class Fakes
{
    /** The time on this host's clock. */
    public static ?int $time = null;

    /** Called with the path of each directory that is about to be listed. */
    public static ?Closure $listing = null;

    /** Called whenever the package asks for the exact time, which every hook does. */
    public static ?Closure $clock = null;

    /** Gives the name of this host. */
    public static ?Closure $hostName = null;

    /** Called whenever the trace of an exception is about to be read. */
    public static ?Closure $trace = null;

    /** So many nanoseconds more than really passed. */
    public static int $elapsed = 0;

    public static function reset(): void
    {
        self::$elapsed = 0;
        self::$time = null;
        self::$listing = null;
        self::$clock = null;
        self::$hostName = null;
        self::$trace = null;
    }
}
