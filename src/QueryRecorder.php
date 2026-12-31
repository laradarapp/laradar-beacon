<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Database\Events\QueryExecuted;
use Throwable;

use function max;
use function round;
use function strlen;

/**
 * Records each database query that succeeded. Never touch the event's bindings here.
 */
final readonly class QueryRecorder implements RecordEncoder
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
            if ($this->recorder->state !== Recorder::RECORDING && ! $this->recorder->isRecording()) {
                return;
            }

            $this->recorder->keep(
                [$this, microtime(true), $event->time, $event->sql, $event->connectionName],
                strlen($event->sql),
            );
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    public function line(array $record, string $traceId, string $executionId, string $caller): string
    {
        [, $endedAt, $milliseconds, $sql, $connection] = $record;
        $duration = max(0, (int) round($milliseconds * 1000));

        return Recorder::line('query', Recorder::microseconds($endedAt) - $duration, $traceId, $executionId, [
            'duration' => $duration,
            'sql' => Text::identifier($sql, self::MAX_SQL_BYTES),
            'connection' => Text::identifier((string) $connection, self::MAX_CONNECTION_BYTES),
        ], $caller);
    }
}
