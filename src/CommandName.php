<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use function basename;
use function in_array;
use function preg_match;
use function preg_replace;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * What a command is called. Its arguments and options are never part of that.
 */
final readonly class CommandName
{
    private const int MAX_BYTES = 512;

    /** One piece of a word as a shell reads it. A word with a substitution in it is not taken apart. */
    private const string PIECE = '(?:\'[^\']*+\'|"[^"`$\\\\]*+"|\\\\.|[^\s\'"\\\\`$;|&<>()])';

    /**
     * @param  string  $name  The name that the command itself declares
     */
    public static function of(string $name): string
    {
        return Text::identifier($name, self::MAX_BYTES);
    }

    /**
     * The name of the command in what follows `artisan`, which may go on with arguments and options.
     */
    public static function inLine(string $line): string
    {
        return preg_match('/\A\s*([a-z][\w:.\-]*)(?=\s|\z)/i', $line, $name) === 1 ? self::of($name[1]) : 'artisan';
    }

    /**
     * What a line for a shell runs: the name of an artisan command, or else the file name of the program.
     */
    public static function inShell(string $line): string
    {
        $offset = 0;

        while (preg_match('/\G\s*+[a-z_]\w*+='.self::PIECE.'*+\s++/is', $line, $variable, 0, $offset) === 1) {
            $offset += strlen($variable[0]);
        }

        $program = self::file($line, $offset);

        if (preg_match('/\Aphp|php\z/i', $program) === 1) {
            $script = self::script($line, $offset);

            if ($script !== null) {
                return self::inLine($script);
            }
        }

        return match ($program) {
            'artisan' => self::inLine(substr($line, $offset)),
            '' => 'Shell command',
            default => self::of($program),
        };
    }

    /**
     * What follows `artisan` when that is the script that PHP is given.
     */
    private static function script(string $line, int $offset): ?string
    {
        do {
            $word = self::word($line, $offset);

            if (in_array($word, ['-d', '-c'], true)) {
                self::word($line, $offset);
            }
        } while ($word !== null && (str_starts_with($word, '-') || $word === 'php-cli'));

        return $word !== null && basename($word) === 'artisan' ? substr($line, $offset) : null;
    }

    /**
     * The name of the file that the next word names. Empty when it is not clearly one, such as a variable that no
     * command follows.
     */
    private static function file(string $line, int &$offset): string
    {
        $word = self::word($line, $offset) ?? '';
        $file = basename($word);

        return ! str_contains($word, '=') && preg_match('/\A[\w.+\-]+\z/', $file) === 1 ? $file : '';
    }

    /**
     * The next word without its quotes, or null when there is none that can be read.
     */
    private static function word(string $line, int &$offset): ?string
    {
        if (preg_match('/\G\s*+('.self::PIECE.'++)(?=[\s;|&<>()]|\z)/s', $line, $word, 0, $offset) !== 1) {
            return null;
        }

        $offset += strlen($word[0]);

        return (string) preg_replace('/\'([^\']*+)\'|"([^"]*+)"|\\\\(.)/s', '$1$2$3', $word[1]);
    }
}
