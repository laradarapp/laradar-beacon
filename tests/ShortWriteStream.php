<?php

declare(strict_types=1);

namespace Laradar\Beacon\Tests;

use function strlen;

/**
 * A stream wrapper over real files that stores only the first ten bytes, like a disk that fills up.
 */
final class ShortWriteStream
{
    public const string SCHEME = 'short-write';

    /** @var resource|null */
    public $context;

    /** How many bytes all streams were given. */
    public static int $written = 0;

    /** @var resource */
    private $handle;

    private int $remaining = 10;

    public function stream_open(string $path, string $mode): bool
    {
        $handle = @fopen(self::real($path), $mode);

        if ($handle === false) {
            return false;
        }

        $this->handle = $handle;

        return true;
    }

    public function stream_write(string $data): int
    {
        self::$written += strlen($data);
        $data = substr($data, 0, $this->remaining);
        $this->remaining -= strlen($data);

        return $data === '' ? 0 : fwrite($this->handle, $data);
    }

    public function stream_close(): void
    {
        fclose($this->handle);
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path): array|false
    {
        return @stat(self::real($path));
    }

    public function rename(string $from, string $to): bool
    {
        return rename(self::real($from), self::real($to));
    }

    public function unlink(string $path): bool
    {
        return unlink(self::real($path));
    }

    private static function real(string $path): string
    {
        return substr($path, strlen(self::SCHEME.'://'));
    }
}
