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
        return self::create($temporary, $content) && self::move($temporary, $destination);
    }

    /**
     * Write a complete temporary file, or leave nothing behind.
     */
    public static function create(string $temporary, string $content): bool
    {
        $created = @file_put_contents($temporary, $content) === strlen($content)
            && @chmod($temporary, self::MODE);

        if (! $created) {
            @unlink($temporary);
        }

        return $created;
    }

    /**
     * Move a temporary file into place, or delete it.
     */
    public static function move(string $temporary, string $destination): bool
    {
        $moved = @rename($temporary, $destination);

        if (! $moved) {
            @unlink($temporary);
        }

        return $moved;
    }
}
