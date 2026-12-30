<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Throwable;
use WeakReference;

use function is_float;
use function is_int;
use function is_string;

/**
 * Knows the signed-in user, but only one that the application has already looked up: asking for any other
 * could make a query. Whatever its attributes do is not recorded as the application's.
 */
final class UserRecorder
{
    private const int MAX_BYTES = 255;

    /** @var WeakReference<Authenticatable>|null Who was signed in before the current execution started */
    private ?WeakReference $earlier = null;

    /**
     * @param  string  $usernameAttribute  Empty for the email or else the username
     */
    public function __construct(
        private readonly Recorder $recorder,
        private readonly FaultLog $faults,
        private readonly string $nameAttribute,
        private readonly string $usernameAttribute,
        private readonly bool $isIgnored = false,
    ) {}

    /**
     * Whoever is signed in now belongs to earlier work of this process, and not to the execution that starts.
     */
    public function ignoreCurrent(): void
    {
        $user = $this->signedIn();
        $this->earlier = $user instanceof Authenticatable ? WeakReference::create($user) : null;
    }

    /**
     * Record the signed-in user of the current execution, if there is one.
     *
     * @param  bool  $afterFatalError  Then nothing of the application may run, and what only its code knows is empty
     */
    public function add(int $endedAt, bool $afterFatalError = false): void
    {
        // Reading a user for nothing could make a query.
        $fields = $this->isIgnored || ! $this->recorder->isRecording() ? null : $this->recorder->quietly(fn (): ?array => $this->fields($afterFatalError));

        if ($fields !== null) {
            $this->recorder->add('user', $endedAt, $fields);
        }
    }

    /**
     * The id of the signed-in user, or empty for a guest. It is part of other records, which a fault must not lose.
     */
    public function id(): string
    {
        try {
            return $this->recorder->quietly(fn (): string => $this->text($this->user()?->getAuthIdentifier()));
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
    private function fields(bool $afterFatalError): ?array
    {
        $user = $this->user();
        $id = $this->id();

        if (! $user instanceof Authenticatable || $id === '') {
            return null;
        }

        $read = $afterFatalError ? $this->stored(...) : $this->attribute(...);

        return [
            'id' => $id,
            'name' => $this->text($read($user, $this->nameAttribute)),
            'username' => $this->text($this->usernameAttribute === ''
                ? $read($user, 'email') ?? $read($user, 'username')
                : $read($user, $this->usernameAttribute)),
        ];
    }

    private function user(): ?Authenticatable
    {
        $user = $this->signedIn();

        return $user !== $this->earlier?->get() ? $user : null;
    }

    private function signedIn(): ?Authenticatable
    {
        return app()->resolved('auth') && Auth::hasResolvedGuards() && Auth::hasUser() ? Auth::user() : null;
    }

    /**
     * An attribute that the user does not have is null. Reading it could raise an error.
     */
    private function attribute(Authenticatable $user, string $name): mixed
    {
        // Not with isset(), which already runs an accessor. That may be slow, or make a query.
        $exists = $user instanceof Model ? $user->hasAttribute($name) : isset($user->{$name});

        return $exists ? $user->{$name} : null;
    }

    /**
     * The value of an attribute that no code of the application has to work out.
     */
    private function stored(Authenticatable $user, string $name): mixed
    {
        if (! $user instanceof Model) {
            return get_object_vars($user)[$name] ?? null;
        }

        return $user->hasGetMutator($name) || $user->hasAttributeMutator($name) || $user->hasCast($name)
            ? null
            : $user->getAttributes()[$name] ?? null;
    }

    private function text(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value)
            ? Text::identifier((string) $value, self::MAX_BYTES)
            : '';
    }
}
