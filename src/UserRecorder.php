<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use Throwable;

use function is_float;
use function is_int;
use function is_string;

/**
 * Knows the signed-in user, but only one that the application has already looked up: asking for any other
 * could make a query.
 */
final readonly class UserRecorder
{
    private const int MAX_BYTES = 255;

    /**
     * @param  string  $usernameAttribute  Empty for the email or else the username
     */
    public function __construct(
        private FaultLog $faults,
        private string $nameAttribute,
        private string $usernameAttribute,
    ) {}

    /**
     * The id of the signed-in user, or empty for a guest. It is part of other records, which a fault must not lose.
     */
    public function id(): string
    {
        try {
            return $this->text($this->user()?->getAuthIdentifier());
        } catch (Throwable $fault) {
            $this->faults->report($fault);

            return '';
        }
    }

    /**
     * The fields of the `user` record, or null for a guest.
     *
     * @return array{id: string, name: string, username: string}|null
     */
    public function fields(): ?array
    {
        $user = $this->user();
        $id = $this->id();

        if (! $user instanceof Authenticatable || $id === '') {
            return null;
        }

        return [
            'id' => $id,
            'name' => $this->attribute($user, $this->nameAttribute),
            'username' => $this->attribute($user, $this->usernameAttribute ?: (isset($user->email) ? 'email' : 'username')),
        ];
    }

    private function user(): ?Authenticatable
    {
        return app()->resolved('auth') && Auth::hasResolvedGuards() && Auth::hasUser() ? Auth::user() : null;
    }

    /**
     * An attribute that the user does not have is empty. Reading it could raise an error.
     */
    private function attribute(Authenticatable $user, string $name): string
    {
        return isset($user->{$name}) ? $this->text($user->{$name}) : '';
    }

    private function text(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value)
            ? Text::identifier((string) $value, self::MAX_BYTES)
            : '';
    }
}
