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
use Illuminate\Support\Facades\Session;
use Throwable;

/**
 * Records what happens to each cache key, never the cached value.
 */
final readonly class CacheRecorder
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
            if (! $this->recorder->isRecording()) {
                return;
            }

            $key = (string) $event->key;

            $this->recorder->add('cache_event', Recorder::now(), [
                'event' => self::EVENTS[$event::class],
                // Sessions kept in a cache use their id as the key, and whoever has the id is signed in.
                'key' => $this->isSessionId($key) ? '[session]' : Text::identifier($key, self::MAX_KEY_BYTES),
            ]);
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    private function isSessionId(string $key): bool
    {
        // Asking for the session of an application that has not started one would create it.
        return app()->resolved('session')
            && Session::getDrivers() !== []
            && Session::getId() === $key;
    }
}
