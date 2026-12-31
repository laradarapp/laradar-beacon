<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Cache\Events\CacheEvent;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyForgetFailed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWriteFailed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Session;
use Throwable;

use function strlen;

/**
 * Records what happens to each cache key, never the cached value.
 */
final readonly class CacheRecorder implements RecordEncoder
{
    /**
     * The events to listen to, and how the format names them.
     */
    public const array EVENTS = [
        CacheHit::class => 'hit',
        CacheMissed::class => 'miss',
        KeyWritten::class => 'write',
        KeyForgotten::class => 'delete',
        KeyWriteFailed::class => 'write_failed',
        KeyForgetFailed::class => 'delete_failed',
    ];

    private const int MAX_KEY_BYTES = 1024;

    public function __construct(
        private Recorder $recorder,
        private FaultLog $faults,
    ) {}

    public function cacheUsed(CacheEvent $event): void
    {
        try {
            if ($this->recorder->state !== Recorder::RECORDING && ! $this->recorder->isRecording()) {
                return;
            }

            $key = (string) $event->key;

            $this->recorder->keep([
                $this,
                microtime(true),
                $event::class,
                // Sessions kept in a cache use their id as the key, and whoever has the id is signed in. This cannot
                // wait, because the session may get another id.
                Container::getInstance()->resolved('session') && $this->isSessionId($key) ? '[session]' : $key,
            ], strlen($key));
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    public function line(array $record, string $traceId, string $executionId, string $caller): string
    {
        [, $time, $class, $key] = $record;

        return Recorder::line('cache_event', Recorder::microseconds($time), $traceId, $executionId, [
            'event' => self::EVENTS[$class],
            'key' => Text::identifier($key, self::MAX_KEY_BYTES),
        ], $caller);
    }

    private function isSessionId(string $key): bool
    {
        // Asking for the session of an application that has not started one would create it.
        return Session::getDrivers() !== []
            && Session::getId() === $key;
    }
}
