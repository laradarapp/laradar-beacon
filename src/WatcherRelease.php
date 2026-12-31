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
        public string $version = '0.1.0-rc.1',
        public string $address = 'https://github.com/laradarapp/laradar-watcher/releases/download/v0.1.0-rc.1',
        public array $checksums = [
            'laradar-watcher-linux-arm64' => '7fe92126e92b9fdf2966a9867b216d86a84ecf02715e322c76c165ee8d1d8e32',
            'laradar-watcher-linux-x86_64' => '2b6dcf8c60b69b3823eb6fadf38b902438430d861522e78eb88e1214050ead85',
            'laradar-watcher-macos-arm64' => 'c928d962d6ecacd737e2555daddc2bee05419e902c4e02fa9e3f55e334b1477f',
        ],
    ) {}
}
