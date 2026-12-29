<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use function strlen;

/**
 * Puts complete files into the spool: written under tmp/, checked, then renamed into place.
 */
final class SpoolFile
{
    /**
     * The watcher and the application's other users must be able to read every file, whatever the umask.
     */
    private const int MODE = 0o640;

    /**
     * Replace the destination with a new file. When that fails, nothing is left behind.
     */
    public static function store(string $temporary, string $destination, string $content): bool
    {
        $stored = @file_put_contents($temporary, $content) === strlen($content)
            && @chmod($temporary, self::MODE)
            && @rename($temporary, $destination);

        if (! $stored) {
            @unlink($temporary);
        }

        return $stored;
    }
}
