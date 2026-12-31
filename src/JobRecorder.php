<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Queue\Jobs\RedisJob;
use Illuminate\Queue\Jobs\SqsJob;
use Illuminate\Queue\Jobs\SyncJob;
use Throwable;
use WeakMap;

use function intdiv;
use function is_string;

/**
 * Records each job that is queued, and each attempt to run one.
 *
 * Laravel may announce the outcome of an attempt more than once, or not at all. The first announcement counts, and the
 * record is made when the attempt is over.
 */
final class JobRecorder
{
    private const int MAX_ID_BYTES = 255;

    private const string PROCESSED = 'processed';

    private const string RELEASED = 'released';

    private const string FAILED = 'failed';

    /**
     * The attempts that are not recorded yet. A job can run others synchronously.
     *
     * @var WeakMap<Job, JobAttempt>
     */
    private WeakMap $attempts;

    public function __construct(
        private readonly Recorder $recorder,
        private readonly FaultLog $faults,
        private readonly UserRecorder $user,
        private readonly TraceContext $trace,
        private readonly bool $isIgnored = false,
    ) {
        $this->attempts = new WeakMap;

        $recorder->whenInterrupted($this->interrupted(...));
    }

    public function jobQueued(JobQueued $event): void
    {
        try {
            if (! $this->recorder->isRecording()) {
                return;
            }

            $this->recorder->add('queued_job', Recorder::now(), $this->fields($event->payload(), $event->connectionName, $event->queue));
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    public function jobStarting(JobProcessing $event): void
    {
        try {
            $job = $event->job;
            // Reporting what a job threw can run others at once, such as one that sends a notification.
            $isExecution = ! $this->recorder->isRunning() && ! ($job instanceof SyncJob && $this->recorder->isEnding());

            $attempt = new JobAttempt(hrtime(true), $isExecution);

            if ($isExecution) {
                // A worker keeps its guards, and with them the user of an earlier job.
                $this->user->ignoreCurrent();
                $this->recorder->start('job', fn (): string => $attempt->fields['class'] ?? '', $this->trace->received());
            }

            $this->attempts[$job] = $attempt;

            if (! $this->recorder->isRecording()) {
                return;
            }

            $payload = $job->payload();
            $attempt->fields = $this->fields($payload, $job->getConnectionName(), $job->getQueue());
            $this->recorder->attempt(fn () => $attempt->number = $this->number($job));
            $displayName = $payload['displayName'] ?? null;

            if (is_string($displayName)) {
                if (! str_contains($attempt->fields['class'], $displayName)) {
                    // What was logged before the job has nothing to do with its name.
                    $this->recorder->encodeWaiting();
                }

                Text::renameJob(spl_object_id($job), $displayName, $attempt->fields['class']);
            }
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    /**
     * A job that failed or released itself is announced as processed all the same.
     */
    public function outcomeKnown(JobProcessed|JobFailed|JobReleasedAfterException $event): void
    {
        try {
            $job = $event->job;
            $attempt = $this->attempts[$job] ?? null;

            if (! $attempt instanceof JobAttempt || $attempt->outcome !== null) {
                return;
            }

            $attempt->outcome = match (true) {
                $event instanceof JobFailed, $job->hasFailed() => self::FAILED,
                $event instanceof JobReleasedAfterException, $job->isReleased() => self::RELEASED,
                default => self::PROCESSED,
            };
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    public function jobAttempted(JobAttempted $event): void
    {
        $job = $event->job;
        $isExecution = isset($this->attempts[$job]) && $this->attempts[$job]->isExecution;

        // A job that released or deleted itself and then threw has no outcome yet.
        $this->recorder->attempt(fn () => $this->end($job, $job->isReleased() && ! $job->hasFailed() ? self::RELEASED : self::FAILED));

        if ($isExecution) {
            // The worker reports what the job threw only after this.
            $this->recorder->finish(mayReport: $event->exception instanceof Throwable);
        }
    }

    /**
     * The worker usually kills itself right after this, so everything is written now. It may also throw instead, and
     * then announce the outcome after all.
     *
     * The alarm can still go off when an attempt is over, and then there is nothing left to record.
     */
    public function jobTimedOut(JobTimedOut $event): void
    {
        $attempt = $this->attempts[$event->job] ?? null;

        if (! $attempt instanceof JobAttempt) {
            return;
        }

        $this->recorder->stopReading();
        $this->recorder->attempt($this->interrupted(...));

        if ($attempt->isExecution) {
            $this->recorder->finish(mayReport: true);
        } else {
            $this->recorder->writeNow();
        }
    }

    /**
     * The worker is done with the last job, and whatever it reports from now on is its own.
     */
    public function workerMovedOn(): void
    {
        $this->recorder->closeEnded();
    }

    /**
     * Record the attempts that something has ended from outside, the innermost first.
     */
    private function interrupted(): void
    {
        $jobs = [];

        foreach ($this->attempts as $job => $attempt) {
            $jobs[] = $job;
        }

        foreach (array_reverse($jobs) as $job) {
            // A queue hands the job out again, but nobody runs a synchronous one a second time.
            $this->end($job, $job instanceof SyncJob ? self::FAILED : self::RELEASED, isInterrupted: true);
        }
    }

    /**
     * @param  string  $otherwise  The outcome when none is known
     */
    private function end(Job $job, string $otherwise, bool $isInterrupted = false): void
    {
        $attempt = $this->attempts[$job] ?? null;

        if (! $attempt instanceof JobAttempt) {
            return;
        }

        unset($this->attempts[$job]);

        if (! $this->recorder->isRecording()) {
            return;
        }

        $duration = intdiv(hrtime(true) - $attempt->startedAt, 1000);
        $endedAt = Recorder::now();

        if (! $this->isIgnored && $attempt->fields !== null) {
            $this->recorder->add('job_attempt', $endedAt - $duration, [
                'duration' => $duration,
                ...$attempt->fields,
                'outcome' => $attempt->outcome ?? $otherwise,
                ...($attempt->number === null ? [] : ['attempt' => $attempt->number]),
                ...$this->recorder->server(),
            ]);
        }

        if ($attempt->isExecution) {
            // What is reported about it later still quotes its display name.
            $this->user->add($endedAt, afterFatalError: $isInterrupted);
        } else {
            Text::forgetJob(spl_object_id($job));
        }
    }

    /**
     * The number of the attempt. These know it from what they were taken off the queue with. Others may ask their queue over
     * the network, as Beanstalkd's does.
     */
    private function number(Job $job): ?int
    {
        return match (true) {
            $job instanceof SyncJob, $job instanceof DatabaseJob, $job instanceof RedisJob, $job instanceof SqsJob => $job->attempts(),
            default => null,
        };
    }

    /**
     * What both records say of a job.
     *
     * @param  array<mixed>  $payload
     * @return array{job_id: string, class: string, queue: string}
     */
    private function fields(array $payload, string $connection, mixed $queue): array
    {
        $id = $payload['uuid'] ?? null;

        return [
            'job_id' => is_string($id) ? Text::identifier($id, self::MAX_ID_BYTES) : '',
            'class' => JobName::of($payload),
            'queue' => JobName::queue($connection, $queue),
        ];
    }
}
