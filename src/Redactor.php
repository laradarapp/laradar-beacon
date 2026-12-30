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

    /**
     * A key is secret when its name contains one of these, in any case.
     */
    private const array SECRET_NAMES = [
        'password', 'passwd', 'secret', 'token', 'authorization', 'cookie', 'signature',
        'api_key', 'api-key', 'apikey', 'card', 'cvv', 'cvc', 'ssn',
    ];

    /** So many names are remembered at most, and none that is longer than this. */
    private const int MAX_REMEMBERED = 500;

    private const int MAX_REMEMBERED_BYTES = 64;

    private readonly string $secretNames;

    /** @var array<string, bool> Whether each name that the current request has used is secret */
    private array $remembered = [];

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
     * @param  array<mixed>  $context
     * @return array<mixed>
     */
    public function redact(array $context, int $depth = 1): array
    {
        $redacted = [];

        foreach ($context as $key => $value) {
            if (is_int($key)) {
                $redacted[$key] = $this->value($value, $depth);

                continue;
            }

            $isSecret = $this->remembered[$key] ?? null;

            if ($isSecret !== null) {
                $redacted[$key] = $isSecret ? '[redacted]' : $this->value($value, $depth);

                continue;
            }

            $name = Text::clean($key);
            $isSecret = $this->isSecret($name) || $name !== $key && $this->isSecret(mb_scrub($key, 'UTF-8'));
            $redacted[$name] = $isSecret ? '[redacted]' : $this->value($value, $depth);

            // Only a name that is recorded as it is, whatever the base path, so that the answer depends on it alone.
            if ($name === $key
                && strlen($key) <= self::MAX_REMEMBERED_BYTES
                && count($this->remembered) < self::MAX_REMEMBERED
                && ! str_contains($key, '/')) {
                $this->remembered[$key] = $isSecret;
            }
        }

        return $redacted;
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

        return '/'.implode('|', $patterns).'/iu';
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
            is_array($value) => $depth < self::MAX_DEPTH ? $this->redact($value, $depth + 1) : '[too deep]',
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
        $location = Location::of($exception);

        return [
            'class' => get_debug_type($exception),
            'message' => Text::message($exception, ExceptionRecorder::MAX_MESSAGE_BYTES),
            'file' => $location->file,
            'line' => $location->line,
        ];
    }
}
