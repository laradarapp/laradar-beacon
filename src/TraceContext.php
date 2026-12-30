<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Log\Context\Events\ContextDehydrating;
use Illuminate\Support\Facades\Context;
use Ramsey\Uuid\Uuid;
use Throwable;

use function is_string;

/**
 * Lets work that runs elsewhere, such as a queued job, continue the trace of the execution that caused it.
 *
 * Laravel copies its context whenever some of it leaves the process: into the payload of a job, and into the
 * environment of a process it starts. The id is added to that copy alone, and hidden, so that the application's own
 * log lines never show it.
 */
final readonly class TraceContext
{
    private const string TRACE_ID = 'laradar_trace_id';

    public function __construct(
        private Recorder $recorder,
        private FaultLog $faults,
    ) {}

    public function contextLeaving(ContextDehydrating $event): void
    {
        try {
            $traceId = $this->recorder->traceId();

            if ($traceId !== null) {
                $event->context->addHidden(self::TRACE_ID, $traceId);
            }
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    /**
     * The id of the trace that this process, or the current job, was given. Ids are written without being
     * escaped, so nothing but a UUID will do.
     */
    public function received(): ?string
    {
        $traceId = Context::getHidden(self::TRACE_ID);

        return is_string($traceId) && Uuid::isValid($traceId) ? $traceId : null;
    }
}
