<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use ErrorException;
use ParseError;
use Throwable;

use function str_contains;
use function strlen;

/**
 * The stack of an exception, from where it was thrown outwards.
 *
 * Of each frame only the file, line, class and function are read, by name. A frame may also hold the arguments, which are
 * the application's values and are never read, copied or encoded.
 */
final readonly class StackFrames
{
    private const int MAX_FRAMES = 50;

    private const int MAX_BYTES = 65_536;

    private const int MAX_FUNCTION_BYTES = 255;

    /** What PHP calls a closure, to which it adds the namespace, and from PHP 8.4 on also a file or a signature. */
    private const string CLOSURE = '{closure';

    /**
     * An encoded list, in which each frame is a place and the function that contains it. PHP gives them shifted by one: in
     * its trace, a function stands with the place that called it.
     */
    public static function of(Throwable $exception): string
    {
        $exception = Location::unwrapped($exception);
        $basePaths = Location::basePaths();
        $callers = array_slice($exception->getTrace(), 0, self::MAX_FRAMES);
        $place = ['file' => $exception->getFile(), 'line' => $exception->getLine()];
        $frames = '';

        for ($number = 0; $number < self::MAX_FRAMES && $place !== null; $number++) {
            $caller = $callers[$number] ?? null;
            // The trace of a warning starts with the error handler, and that of a file which PHP cannot read with what loaded
            // it. Neither contains the place.
            $function = $number === 0 && ($exception instanceof ErrorException || $exception instanceof ParseError) ? null : $caller;
            $frame = Recorder::encode([
                'file' => Text::identifier(Location::relative($place['file'] ?? '', $basePaths), Location::MAX_FILE_BYTES),
                'line' => $place['line'] ?? 0,
                'class' => Text::className($function['class'] ?? null, ExceptionRecorder::MAX_CLASS_BYTES),
                'function' => self::functionName($function['function'] ?? ''),
            ]);

            // With the brackets, and a comma before each but the first.
            if (strlen($frames) + strlen($frame) + 3 > self::MAX_BYTES) {
                break;
            }

            $frames .= $frames === '' ? $frame : ",{$frame}";
            $place = $caller;
        }

        return "[{$frames}]";
    }

    private static function functionName(string $name): string
    {
        return str_contains($name, self::CLOSURE) ? self::CLOSURE.'}' : Text::identifier($name, self::MAX_FUNCTION_BYTES);
    }
}
