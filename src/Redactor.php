<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use Throwable;
use UnitEnum;

use function count;
use function is_array;
use function is_finite;
use function is_float;
use function is_int;
use function is_nan;
use function is_scalar;
use function is_string;
use function preg_match;
use function str_contains;
use function strlen;

/**
 * Turns the context of a log line into plain values without secrets.
 *
 * Nothing here calls a method that the application could have written: it might throw, make a query or
 * return something it should not.
 */
final class Redactor
{
    /** Arrays below this many levels are not read. */
    public const int MAX_DEPTH = 8;

    /** The walk stops once this much of a context is certain to be recorded. */
    public const int MAX_BYTES = 65_536;

    /**
     * A key is secret when its name contains one of these, in any case.
     */
    private const array SECRET_NAMES = [
        'password', 'passwd', 'secret', 'token', 'authorization', 'cookie', 'signature',
        'api_key', 'api-key', 'apikey', 'card', 'cvv', 'cvc',
        'pwd', 'passphrase', 'private_key', 'private-key', 'privatekey', 'access_key', 'access-key', 'accesskey',
        'credential', 'bearer', 'csrf', 'dbpass', 'sessid',
    ];

    /** A context that is copied counts at most this many bytes, with so many for each value besides its text. */
    private const int MAX_COPIED_BYTES = 512;

    private const int VALUE_BYTES = 8;

    /** So many names are remembered at most, and none that is longer than this. */
    private const int MAX_REMEMBERED = 500;

    private const int MAX_REMEMBERED_BYTES = 64;

    private readonly string $secretNames;

    /** @var array<string, bool> Whether each name that the current request has used is secret */
    private array $remembered = [];

    /** What the current context takes at least when it is encoded. */
    private int $bytes = 0;

    /** Whether the current context may hold an exception. */
    private bool $mayHoldException = false;

    /**
     * @param  list<string>  $moreNames
     */
    public function __construct(array $moreNames = [])
    {
        $this->secretNames = self::pattern([...self::SECRET_NAMES, ...$moreNames]);
    }

    /**
     * Forget the names of the current request.
     */
    public function forget(): void
    {
        $this->remembered = [];
    }

    /**
     * The context without secrets, or only the start of it when bytes() is more than the maximum.
     *
     * @param  array<mixed>  $context
     * @return array<mixed>
     */
    public function redact(array $context): array
    {
        // The braces, without the comma that the last value does not have.
        $this->bytes = 1;
        $this->mayHoldException = false;

        $redacted = $this->values($context, 1);

        // Then its end was not read.
        if ($this->bytes > self::MAX_BYTES) {
            $this->mayHoldException = true;
        }

        return $redacted;
    }

    /**
     * How many bytes of the last context were counted. Text counts with its length before it is made safe, so that
     * one of many megabytes is never touched.
     */
    public function bytes(): int
    {
        return $this->bytes;
    }

    /**
     * A copy of a small context that holds nothing but text, numbers and the like, or null. It can be redacted later,
     * because nothing the application does can change it any more, not even through a reference.
     *
     * @param  array<mixed>  $context
     * @return array<mixed>|null
     */
    public function copyPlain(array $context, int $depth = 1, int &$bytes = 0): ?array
    {
        $copy = [];

        foreach ($context as $key => $value) {
            $bytes += self::VALUE_BYTES;

            if (is_string($key)) {
                $bytes += strlen($key);
            }

            if (is_string($value)) {
                $bytes += strlen($value);
            } elseif (is_array($value)) {
                $value = $depth < self::MAX_DEPTH ? $this->copyPlain($value, $depth + 1, $bytes) : null;

                if ($value === null) {
                    return null;
                }
            } elseif ($value !== null && ! is_scalar($value)) {
                return null;
            }

            if ($bytes > self::MAX_COPIED_BYTES) {
                return null;
            }

            $copy[$key] = $value;
        }

        return $copy;
    }

    /**
     * Whether an exception may be anywhere in the last context, also under a name that is secret.
     */
    public function mayHoldException(): bool
    {
        return $this->mayHoldException;
    }

    /**
     * One pattern for all names, grouped by their first letter: most letters of a key then rule out all at once.
     *
     * @param  list<string>  $names
     */
    private static function pattern(array $names): string
    {
        $groups = [];

        foreach ($names as $name) {
            $name = mb_scrub($name, 'UTF-8');
            $groups[mb_substr($name, 0, 1, 'UTF-8')][] = preg_quote(mb_substr($name, 1, null, 'UTF-8'), '/');
        }

        $patterns = [];

        foreach ($groups as $first => $rests) {
            $patterns[] = preg_quote((string) $first, '/').'(?:'.implode('|', $rests).')';
        }

        return '/'.implode('|', [...$patterns, ...self::words()]).'/iu';
    }

    /**
     * The patterns of secret names that are also part of ordinary ones, such as `passenger`, `footprint`, `className` and
     * `session_count`. They count only as words of a name. A word begins and ends beside anything but a letter, or where
     * capitals divide the words, as in `dbPass`, `DBPass` and `OTPCode`. Nothing divides `BYPASS`.
     *
     * @return list<string>
     */
    private static function words(): array
    {
        // Each looks back only after its own letters. Looking back first would double the time that every name takes.
        $begins = fn (int $length): string => '(?:(?<!\p{L}(?s:.{'.$length.'}))|(?-i:(?<=\p{Ll}\p{Lu}(?s:.{'.($length - 1).'}))'
            .'|(?<=\p{Lu}\p{Lu}\p{Ll}(?s:.{'.($length - 2).'}))))';
        $ends = '(?:(?!\p{L})|(?-i:(?<=\p{Ll})(?=\p{Lu})|(?<=\p{Lu})(?=\p{Lu}\p{Ll})))';

        return [
            "pass{$begins(4)}(?:\d*|[_-]?hash)\z",
            "session{$begins(7)}(?:[_-]?(?:id|key))?\z",
            "otp{$begins(3)}{$ends}",
            "totp{$begins(4)}{$ends}",
            // Also at only one end of a word, as in `userssn` and `ssnlast4`.
            "ssn(?:{$begins(3)}|{$ends})",
        ];
    }

    /**
     * An application may log a hundred thousand rows. A copy of them could use up its memory, so this stops early.
     *
     * @param  array<mixed>  $context
     * @return array<mixed>
     */
    private function values(array $context, int $depth): array
    {
        $redacted = [];

        foreach ($context as $key => $value) {
            $name = $key;
            $isSecret = false;

            // A name comes with quotes and a colon, text with quotes, and each value with a comma.
            if (is_int($key)) {
                $bytes = $this->bytes + 1;
            } else {
                $bytes = $this->bytes + strlen($key) + 4;

                if ($bytes <= self::MAX_BYTES) {
                    $isSecret = $this->remembered[$key] ?? null;

                    if ($isSecret === null) {
                        [$name, $isSecret] = $this->judge($key);
                    }
                }
            }

            if ($isSecret) {
                $bytes += strlen('"[redacted]"');
            } else {
                $bytes += is_string($value) ? strlen($value) + 2 : 1;
            }

            $this->bytes = $bytes;

            if ($bytes > self::MAX_BYTES) {
                break;
            }

            if ($isSecret) {
                $redacted[$name] = '[redacted]';
                $this->mayHoldException = $this->mayHoldException || ! is_scalar($value);
            } elseif (is_int($value)) {
                $redacted[$name] = $value;
            } else {
                $redacted[$name] = $this->value($value, $depth);
            }
        }

        return $redacted;
    }

    /**
     * How a name is recorded, and whether it is secret.
     *
     * @return array{string, bool}
     */
    private function judge(string $key): array
    {
        $name = Text::clean($key);
        $isSecret = $this->isSecret($name) || $name !== $key && $this->isSecret(mb_scrub($key, 'UTF-8'));

        // Only a name that is recorded as it is, whatever the base path, so that the answer depends on it alone.
        if ($name === $key
            && strlen($key) <= self::MAX_REMEMBERED_BYTES
            && count($this->remembered) < self::MAX_REMEMBERED
            && ! str_contains($key, '/')) {
            $this->remembered[$key] = $isSecret;
        }

        return [$name, $isSecret];
    }

    /**
     * A name that cannot be checked counts as secret.
     */
    private function isSecret(string $name): bool
    {
        return preg_match($this->secretNames, $name) !== 0;
    }

    private function value(mixed $value, int $depth): mixed
    {
        return match (true) {
            is_string($value) => Text::clean($value),
            is_float($value) && ! is_finite($value) => is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF'),
            $value === null, is_scalar($value) => $value,
            is_array($value) => $depth < self::MAX_DEPTH ? $this->values($value, $depth + 1) : '[too deep]',
            $value instanceof Throwable => $this->exception($value),
            // Copied first, because the application's own date class may override format().
            $value instanceof DateTimeInterface => DateTimeImmutable::createFromInterface($value)->format('Y-m-d\TH:i:s.uP'),
            $value instanceof BackedEnum => is_string($value->value) ? Text::clean($value->value) : $value->value,
            $value instanceof UnitEnum => $value->name,
            default => get_debug_type($value),
        };
    }

    /**
     * @return array{class: string, message: string, file: string, line: int}
     */
    private function exception(Throwable $exception): array
    {
        $this->mayHoldException = true;
        $location = Location::of($exception);
        $message = Text::message($exception, ExceptionRecorder::MAX_MESSAGE_BYTES);
        $this->bytes += strlen($message);

        return [
            'class' => get_debug_type($exception),
            'message' => $message,
            'file' => $location->file,
            'line' => $location->line,
        ];
    }
}
