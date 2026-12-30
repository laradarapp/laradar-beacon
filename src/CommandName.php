<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use function preg_match;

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

    /**
     * The name of the command in a line of text that may go on with arguments and options.
     */
    public static function inLine(string $line): string
    {
        return preg_match('/\A\s*([a-z][\w:.\-]*)(?=\s|\z)/i', $line, $name) === 1 ? self::of($name[1]) : 'artisan';
    }
}
