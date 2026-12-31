<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\View\ViewException;
use Throwable;

use function dirname;
use function in_array;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Where in the application's own code an exception comes from.
 *
 * It is the first frame, from the throw site outwards, that is neither in vendor/ nor an entry script. The
 * throw site alone would not do: Laravel throws every query error at the same line of its own code.
 */
final readonly class Location
{
    public const int MAX_FILE_BYTES = 1024;

    private function __construct(
        public string $file,
        public int $line,
    ) {}

    public static function of(Throwable $exception): self
    {
        $exception = self::unwrapped($exception);
        $file = $exception->getFile();
        $line = $exception->getLine();

        // Never read the arguments in a frame: they are the application's values.
        foreach ([['file' => $file, 'line' => $line], ...$exception->getTrace()] as $frame) {
            if (isset($frame['file']) && self::isApplicationCode($frame['file'])) {
                [$file, $line] = [$frame['file'], $frame['line'] ?? 0];

                break;
            }
        }

        return new self(Text::identifier(self::relative($file, self::basePaths()), self::MAX_FILE_BYTES), $line);
    }

    /**
     * Laravel wraps what a view throws, and the frames of the wrapper do not include the view.
     */
    public static function unwrapped(Throwable $exception): Throwable
    {
        while ($exception instanceof ViewException && $exception->getPrevious() instanceof Throwable) {
            $exception = $exception->getPrevious();
        }

        return $exception;
    }

    /**
     * What relative() needs. Resolving them reads the disk, so do it once for many files.
     *
     * @return list<string>
     */
    public static function basePaths(): array
    {
        return self::paths(base_path());
    }

    /**
     * Only the name of a file outside the application, so that no absolute path is recorded.
     *
     * @param  list<string>  $basePaths  From basePaths()
     */
    public static function relative(string $file, array $basePaths): string
    {
        if (self::isStream($file)) {
            return 'closure';
        }

        foreach ($basePaths as $directory) {
            if (str_starts_with($file, "{$directory}/")) {
                return substr($file, strlen($directory) + 1);
            }
        }

        return basename($file);
    }

    private static function isApplicationCode(string $file): bool
    {
        if (self::isStream($file)) {
            return false;
        }

        // The package itself is outside vendor/ when Composer links it to a local copy.
        foreach ([...self::paths(base_path('vendor')), __DIR__] as $directory) {
            if (str_starts_with($file, "{$directory}/")) {
                return false;
            }
        }

        return ! in_array(dirname($file), self::paths(public_path()), true)
            && ! in_array($file, self::paths(base_path('artisan')), true);
    }

    /**
     * Once routes are cached, the name of a closure's file is its whole source code.
     */
    private static function isStream(string $file): bool
    {
        return str_contains($file, '://');
    }

    /**
     * A path as given and as resolved, because deployments often reach a release through a link.
     *
     * @return list<string>
     */
    private static function paths(string $path): array
    {
        $resolved = @realpath($path);

        return $resolved === false ? [$path] : [$path, $resolved];
    }
}
