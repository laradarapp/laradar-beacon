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
        public string $version = '0.2.1',
        public string $address = 'https://github.com/laradarapp/laradar-watcher/releases/download/v0.2.1',
        public array $checksums = [
            'laradar-watcher-linux-arm64' => 'dcdef9128493c5fca0c654acfac411c764a130eff521503b014fecdbfd2fc817',
            'laradar-watcher-linux-x86_64' => 'e596e4ffb372954775280d46c4627befa77cbe4a2bd4dbeee481ffe559da6b9a',
            'laradar-watcher-macos-arm64' => '47d2ec5e37fef825f5ef4683bd3eca970d2af90282ce2a823760c536d54813fb',
        ],
    ) {}
}
