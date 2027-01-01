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
     * The watcher and the application's other users must be able to read every file, and nobody else, whatever the umask.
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
     * Write a complete new file, or leave nothing behind. It gets its mode while it is still empty.
     *
     * Changing the umask instead would change it for every thread of the process, and so for files of the application.
     */
    public static function create(string $temporary, string $content): bool
    {
        // Fails when there is anything at that path. Only a link that leads nowhere is followed, so the name must not be
        // one that another user can guess.
        $file = @fopen($temporary, 'xb');

        if ($file === false) {
            return false;
        }

        $created = @chmod($temporary, self::MODE) && @fwrite($file, $content) === strlen($content);

        if (! @fclose($file) || ! $created) {
            @unlink($temporary);

            return false;
        }

        return true;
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
