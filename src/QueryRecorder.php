<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Database\Events\QueryExecuted;
use Throwable;

use function max;
use function round;

/**
 * Records each database query that succeeded. Never touch the event's bindings here.
 */
final readonly class QueryRecorder
{
    private const int MAX_SQL_BYTES = 32_768;

    private const int MAX_CONNECTION_BYTES = 255;

    public function __construct(
        private Recorder $recorder,
        private FaultLog $faults,
    ) {}

    public function queryExecuted(QueryExecuted $event): void
    {
        try {
            if (! $this->recorder->isRecording()) {
                return;
            }

            $duration = max(0, (int) round($event->time * 1000));

            $this->recorder->add('query', Recorder::now() - $duration, [
                'duration' => $duration,
                'sql' => Text::identifier($event->sql, self::MAX_SQL_BYTES),
                'connection' => Text::identifier((string) $event->connectionName, self::MAX_CONNECTION_BYTES),
            ]);
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }
}
