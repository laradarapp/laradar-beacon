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
        public string $version = '0.2.2',
        public string $address = 'https://github.com/laradarapp/laradar-watcher/releases/download/v0.2.2',
        public array $checksums = [
            'laradar-watcher-linux-arm64' => 'cfedc2617f8e9e2a92182759e75b4320b6b1119070ccb77e2625caa87963c9ed',
            'laradar-watcher-linux-x86_64' => 'd48d84dcee39b54b1ee19a1c82ab1995957057a383261c2c7ce29cd2dcf0d1ff',
            'laradar-watcher-macos-arm64' => '7c58c6826e03d985c6dadb22d3c4c9c612f26f9b460a042ba9e18a0986334f6e',
        ],
    ) {}
}
