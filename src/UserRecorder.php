<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;

/**
 * Knows the signed-in user, but only one that the application has already looked up: asking for any other
 * could make a query.
 */
final readonly class UserRecorder
{
    private const int MAX_BYTES = 255;

    /**
     * The id of the signed-in user, or empty for a guest.
     */
    public function id(): string
    {
        return $this->text($this->user()?->getAuthIdentifier());
    }

    private function user(): ?Authenticatable
    {
        return app()->resolved('auth') && Auth::hasResolvedGuards() && Auth::hasUser() ? Auth::user() : null;
    }

    private function text(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value)
            ? Text::clean((string) $value, self::MAX_BYTES)
            : '';
    }
}
