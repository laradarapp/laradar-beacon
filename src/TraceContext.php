<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Log\Context\Events\ContextDehydrating;
use Illuminate\Support\Facades\Context;
use Throwable;

use function is_string;

/**
 * Lets work that runs elsewhere, such as a queued job, continue the trace of the execution that caused it.
 *
 * Laravel copies its context whenever some of it leaves the process: into the payload of a job, and into the
 * environment of a process it starts. The id is added to that copy alone, and hidden, so that the application's own
 * log lines never show it.
 */
final class TraceContext
{
    private const string TRACE_ID = 'laradar_trace_id';

    /** The execution of a background task, for the process that announces its end. Empty when it is not recorded. */
    private const string TASK = 'laradar_task';

    private const string UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    private bool $startsBackgroundTask = false;

    public function __construct(
        private readonly Recorder $recorder,
        private readonly FaultLog $faults,
    ) {}

    public function contextLeaving(ContextDehydrating $event): void
    {
        try {
            $traceId = $this->recorder->traceId();

            if ($traceId !== null) {
                $event->context->addHidden(self::TRACE_ID, $traceId);
            }

            // What such a task itself queues or starts gets the context of the task, but is something else.
            $event->context->forgetHidden(self::TASK);

            if ($this->startsBackgroundTask) {
                $event->context->addHidden(self::TASK, $this->recorder->executionId() ?? '');
            }
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    /**
     * Whether a background task is being started, whose process announces its end by itself.
     */
    public function startBackgroundTask(bool $isStarting): void
    {
        $this->startsBackgroundTask = $isStarting;
    }

    /**
     * The execution of the background task whose end this process announces. Empty when it is not recorded, and null
     * when nothing is known, because `sudo` drops the variable that carries it.
     */
    public function receivedTask(): ?string
    {
        $executionId = Context::getHidden(self::TASK);

        return $executionId === '' ? '' : $this->uuid($executionId);
    }

    /**
     * The id of the trace that this process, or the current job, was given. Ids are written without being
     * escaped, so nothing but a UUID will do. The format specification asks for version 7.
     */
    public function received(): ?string
    {
        return $this->uuid(Context::getHidden(self::TRACE_ID));
    }

    private function uuid(mixed $value): ?string
    {
        return is_string($value) && preg_match(self::UUID, $value) === 1 ? $value : null;
    }
}
