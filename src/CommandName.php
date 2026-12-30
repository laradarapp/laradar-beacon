<?php

declare(strict_types=1);

namespace Laradar\Beacon;

/**
 * What a command is called. Its arguments and options are never part of that.
 */
final readonly class CommandName
{
    private const int MAX_BYTES = 512;

    /**
     * @param  string  $name  The name that the command itself declares
     */
    public static function of(string $name): string
    {
        return Text::identifier($name, self::MAX_BYTES);
    }
}
