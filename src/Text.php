<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Database\QueryException;
use Throwable;

use function mb_check_encoding;
use function preg_match;
use function str_contains;
use function strlen;
use function substr;

/**
 * Makes text safe to record. Every text that the application supplies goes through here.
 */
final class Text
{
    private const string REDACTED = '[redacted]';

    /** The base path that the pattern is for. It is the same for every request of a process. */
    private static ?string $basePath = null;

    private static ?string $basePathPattern = null;

    /**
     * Valid UTF-8 without database values, URLs or the application's base path, of at most this many bytes.
     */
    public static function clean(string $text, int $maxBytes = PHP_INT_MAX): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }

        // Nearly every text ends here, and there are many in a request. Without a slash there is no URL and no path.
        // No search starts with a space, because it would stop at each one of a query.
        if (strlen($text) <= $maxBytes
            && ! str_contains($text, '/')
            && ! str_contains($text, 'SQLSTATE[')
            && ! str_contains($text, '(Connection: ')) {
            return $text;
        }

        return self::cut(self::withoutBasePath(self::withoutUrls(self::withoutDatabaseValues($text))), $maxBytes);
    }

    /**
     * The same for the pattern of a route, which keeps the base path. A route may well start with `/app`, where
     * many containers keep the application, and it is an address and not a file.
     */
    public static function route(string $pattern, int $maxBytes): string
    {
        if (! mb_check_encoding($pattern, 'UTF-8')) {
            $pattern = mb_scrub($pattern, 'UTF-8');
        }

        return self::cut(self::withoutUrls(self::withoutDatabaseValues($pattern)), $maxBytes);
    }

    /**
     * The message of an exception. That of a query error is rebuilt, because it holds the bound values.
     */
    public static function message(Throwable $exception, int $maxBytes): string
    {
        $query = self::queryError($exception);

        return $query instanceof QueryException
            ? self::queryMessage($query, $maxBytes)
            : self::clean($exception->getMessage(), $maxBytes);
    }

    /**
     * The query error that an exception is, or that caused it.
     */
    public static function queryError(Throwable $exception): ?QueryException
    {
        do {
            if ($exception instanceof QueryException) {
                return $exception;
            }
        } while (($exception = $exception->getPrevious()) instanceof Throwable);

        return null;
    }

    private static function queryMessage(QueryException $error, int $maxBytes): string
    {
        // Without a connection there is a driver code as well, but the SQLSTATE is always the first of these.
        $code = ($error->errorInfo[0] ?? null) ?: $error->getCode();

        return self::cut("SQLSTATE[{$code}] ".self::clean($error->getSql()), $maxBytes);
    }

    /**
     * Drop what follows an error code of the database, and what Laravel adds to it. Both can quote values,
     * and a value may hold anything, so there is no telling where it ends.
     */
    private static function withoutDatabaseValues(string $text): string
    {
        $text = (string) preg_replace('/(SQLSTATE\[(?:\w{1,10}\])?).*/s', '$1', $text, 1);
        $end = strpos($text, ' (Connection: ');

        return $end === false ? $text : substr($text, 0, $end);
    }

    /**
     * Keep only the scheme and host of absolute URLs, also of those with slashes escaped for JSON.
     */
    private static function withoutUrls(string $text): string
    {
        // Possessive and only from the start of a word, so that a long text takes one pass.
        return (string) preg_replace_callback(
            '~(?<![a-z0-9+.\-])([a-z0-9+.\-]*+):(\\\\*+/\\\\*+/)([^\x00-\x20"<>]*+)~i',
            fn (array $url): string => "{$url[1]}:{$url[2]}".self::host($url[3]).'/'.self::REDACTED,
            $text,
        );
    }

    /**
     * Make paths within the application relative to it, as in an exception's location.
     */
    private static function withoutBasePath(string $text): string
    {
        $base = rtrim(base_path(), '/');

        if ($base !== self::$basePath) {
            self::$basePath = $base;
            self::$basePathPattern = self::basePathPattern($base);
        }

        return self::$basePathPattern === null ? $text : (string) preg_replace(self::$basePathPattern, '', $text);
    }

    /**
     * Matches the base path as given and as resolved, because deployments often reach a release through a link,
     * and each of them also with slashes escaped for JSON.
     */
    private static function basePathPattern(string $base): ?string
    {
        // The longest first, because one may end with the other.
        $paths = array_filter([$base, rtrim((string) @realpath($base), '/')], fn (string $path): bool => $path !== '');
        usort($paths, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        if ($paths === []) {
            return null;
        }

        $paths = array_map(
            fn (string $path): string => str_replace('/', '\\\\*+/', preg_quote($path, '~')),
            array_unique($paths),
        );

        // Only from the start of a run of backslashes, so that a long one takes one pass. A longer name that
        // starts the same is another directory.
        return '~(?<!\\\\)(?:'.implode('|', $paths).')(?:\\\\*+/|(?!\w|-|\.\w))~';
    }

    /**
     * The host at the start of an address without its scheme. Empty when it is not clearly one, such as
     * after an address was cut within the password.
     */
    private static function host(string $address): string
    {
        return preg_match('~^(?:[^/?#\\\\]*@)?([^/?#\\\\@:\[\]]+|\[[0-9a-f:.]+\])(?::\d*)?(?=[/?#\\\\]|$)~i', $address, $host) === 1
            ? $host[1]
            : '';
    }

    private static function cut(string $text, int $maxBytes): string
    {
        return mb_strcut($text, 0, $maxBytes, 'UTF-8');
    }
}
