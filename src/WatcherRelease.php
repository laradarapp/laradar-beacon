<?php

declare(strict_types=1);

namespace Laradar\Beacon;

/**
 * The release of laradar-watcher that this version of the package runs. Everything about it is here, and is filled in
 * as the README says under "Releasing".
 */
final readonly class WatcherRelease
{
    /**
     * @param  string  $address  What the names of the binaries are appended to, without a slash at the end
     * @param  array<string, string>  $checksums  The SHA-256 of each binary in lower-case hexadecimal digits, by its name
     */
    public function __construct(
        public string $version = '0.1.1',
        public string $address = 'https://github.com/laradarapp/laradar-watcher/releases/download/v0.1.1',
        public array $checksums = [
            'laradar-watcher-linux-arm64' => 'ce08cf2c0250e185e27323f3fb4b3d28746e62db31ed4e07afa7e168d02ff9d9',
            'laradar-watcher-linux-x86_64' => '9f5402c93b596a27dde08dd46bfe4591fe3aba8e68c04f4640e7396957a95b49',
            'laradar-watcher-macos-arm64' => '7b51fdc4f86a46ee93a45fd7f649a9e6da1af3c4a95d31dbe012031c944bcb7e',
        ],
    ) {}
}
