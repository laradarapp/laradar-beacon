<?php

declare(strict_types=1);

namespace Laradar\Beacon;

/**
 * One attempt to run a job, until it is recorded.
 */
final class JobAttempt
{
    public ?string $outcome = null;

    /**
     * @param  array{job_id: string, class: string, queue: string}  $fields
     * @param  int  $startedAt  In nanoseconds, on the clock that is never set
     * @param  bool  $isExecution  Whether it is an execution of its own. Otherwise it is part of the one that runs it
     */
    public function __construct(
        public readonly array $fields,
        public readonly int $startedAt,
        public readonly bool $isExecution,
    ) {}
}
