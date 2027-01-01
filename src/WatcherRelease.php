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
        public string $version = '0.2.0',
        public string $address = 'https://github.com/laradarapp/laradar-watcher/releases/download/v0.2.0',
        public array $checksums = [
            'laradar-watcher-linux-arm64' => 'e78fd27f05a024c5b39fa4a05b83475ca85b34c57c19e8de7b98b0938c3c78e9',
            'laradar-watcher-linux-x86_64' => 'afd8ee71852b2640b5fefe6335d749953cc53d67e252103e14cc57706c85a04c',
            'laradar-watcher-macos-arm64' => 'a71b96d0e219daf64cda8acbb4b09fa56b8ec67fc9d7c5d2fcea7292f3784ad7',
        ],
    ) {}
}
