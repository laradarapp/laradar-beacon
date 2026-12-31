<?php

declare(strict_types=1);

namespace Laradar\Beacon;

/**
 * The release of laradar-watcher that this version of the package runs. Everything about it is here, and is filled in
 * as the README says under "Releasing".
 */
final readonly class WatcherRelease
{
    /** Stands where an address is not decided yet. */
    public const string NO_ADDRESS = 'ADDRESS-TO-FILL-IN';

    /**
     * @param  string  $address  What the names of the binaries are appended to, without a slash at the end
     * @param  array<string, string>  $checksums  The SHA-256 of each binary in lower-case hexadecimal digits, by its name
     */
    public function __construct(
        public string $version = '0.1.0',
        public string $address = self::NO_ADDRESS,
        public array $checksums = [],
    ) {}
}
