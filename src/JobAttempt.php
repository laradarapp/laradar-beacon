<?php

declare(strict_types=1);

namespace Laradar\Beacon;

/**
 * One attempt to run a job, until it is recorded.
 */
final class JobAttempt
{
    public ?string $outcome = null;

    /** @var array{job_id: string, class: string, queue: string}|null What the record says of the job. Null when there will be none */
    public ?array $fields = null;

    /** 1 for the first. Null when it is not known */
    public ?int $number = null;

    /**
     * @param  int  $startedAt  In nanoseconds, on the clock that is never set
     * @param  bool  $isExecution  Whether it is an execution of its own. Otherwise it is part of the one that runs it
     */
    public function __construct(
        public readonly int $startedAt,
        public readonly bool $isExecution,
    ) {}
}
