<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Closure;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use ReflectionFunction;
use ReflectionProperty;
use Throwable;

use function intdiv;
use function is_object;
use function is_string;

/**
 * Records each run of a scheduled task once, whatever Laravel announces about it.
 */
final class ScheduledTaskRecorder
{
    public const string TYPE = 'scheduled_task';

    private const int MAX_NAME_BYTES = 512;

    private const int MAX_EXPRESSION_BYTES = 255;

    /** What runs the tasks that are due. */
    private const string RUN_COMMAND = 'schedule:run';

    /** What Laravel runs when a background task is over. */
    private const string FINISH_COMMAND = 'schedule:finish';

    private const string PROCESSED = 'processed';

    private const string FAILED = 'failed';

    private const string SKIPPED = 'skipped';

    /** The task that is running and not recorded yet. */
    private ?Event $task = null;

    /** On the clock that is never set. */
    private int $startedAt = 0;

    /** Whether the task is an execution of its own. Otherwise it is part of the one that runs the schedule. */
    private bool $isExecution = false;

    private bool $isBackgroundRecorded = false;

    public function __construct(
        private readonly Recorder $recorder,
        private readonly FaultLog $faults,
        private readonly UserRecorder $user,
        private readonly TraceContext $trace,
        private readonly bool $isIgnored = false,
    ) {}

    /**
     * Whether the caller is part of a condition of a task, such as when(), which decides if the scheduler runs it.
     */
    public static function isChoosing(): bool
    {
        return array_any(
            debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),
            fn (array $frame): bool => $frame['function'] === 'filtersPass' && is_a($frame['class'] ?? '', Event::class, true),
        );
    }

    public function taskStarting(ScheduledTaskStarting $event): void
    {
        try {
            $this->start($event->task);
            $this->trace->startBackgroundTask($event->task->runInBackground);
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    /**
     * This comes also for a task that failed, before the announcement that it did, for one that was skipped because its
     * previous run is still going, and as soon as one has been sent to the background.
     */
    public function taskFinished(ScheduledTaskFinished $event): void
    {
        $task = $event->task;

        if ($task !== $this->task) {
            return;
        }

        $outcome = match (true) {
            $task->skippedBecauseOverlapping => self::SKIPPED,
            // It is recorded by the process that Laravel starts when it is over.
            $task->runInBackground => null,
            default => $this->outcome($task),
        };

        $this->end($outcome, isTimed: $outcome !== self::SKIPPED);
    }

    /**
     * Only a task that threw, or could not be started, is still running by now.
     */
    public function taskFailed(ScheduledTaskFailed $event): void
    {
        if ($event->task === $this->task) {
            $this->end(self::FAILED, isTimed: ! $event->task->runInBackground);
        }
    }

    public function taskSkipped(ScheduledTaskSkipped $event): void
    {
        try {
            $this->start($event->task);
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }

        $this->end(self::SKIPPED, isTimed: false);
    }

    /**
     * Laravel announces every task of the same command and expression, but one process ends one run.
     */
    public function backgroundTaskFinished(ScheduledBackgroundTaskFinished $event): void
    {
        $this->recordBackgroundTask($event->task, $this->outcome($event->task));
    }

    /**
     * Laravel announces the end of a background task only after the application's own callbacks, one of which may throw.
     */
    public function commandFinished(CommandFinished $event): void
    {
        if ($event->command === self::RUN_COMMAND) {
            // Whatever is reported after this did not come from the last task.
            $this->recorder->closeEnded();
        }

        if ($event->command !== self::FINISH_COMMAND || $event->exitCode === 0) {
            return;
        }

        try {
            $mutex = $event->input->getArgument('id');

            foreach (app(Schedule::class)->events() as $task) {
                if ($task->mutexName() === $mutex) {
                    $this->recordBackgroundTask($task, self::FAILED);

                    return;
                }
            }
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    private function recordBackgroundTask(Event $task, string $outcome): void
    {
        if ($this->isBackgroundRecorded) {
            return;
        }

        $this->isBackgroundRecorded = true;

        try {
            $executionId = $this->trace->receivedTask();

            // It was sampled out when it was started.
            if ($executionId === '') {
                return;
            }

            $this->start($task, $this->trace->received(), $executionId);
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }

        $this->end($outcome, isTimed: false);
    }

    private function start(Event $task, ?string $traceId = null, ?string $executionId = null): void
    {
        $this->task = $task;
        $this->isExecution = ! $this->recorder->isRunning();
        $this->startedAt = hrtime(true);

        if ($this->isExecution) {
            // Several tasks run in one process, which keeps its guards.
            $this->user->ignoreCurrent();
            $this->recorder->start(self::TYPE, $this->name($task), $traceId, function (): void {
                $this->add(self::FAILED, isTimed: true, isInterrupted: true);
            }, $executionId);
        }
    }

    /**
     * @param  string|null  $outcome  Null when it is not known yet
     * @param  bool  $isTimed  Whether the time that passed is the time that the task took
     */
    private function end(?string $outcome, bool $isTimed): void
    {
        $this->trace->startBackgroundTask(false);
        $this->recorder->attempt(fn () => $this->add($outcome, $isTimed));

        // The scheduler reports the failure only after this.
        if ($this->isExecution) {
            $this->recorder->finish(mayReport: $outcome === self::FAILED);
        }

        $this->task = null;
        $this->isExecution = false;
    }

    private function add(?string $outcome, bool $isTimed, bool $isInterrupted = false): void
    {
        $task = $this->task;

        if (! $task instanceof Event) {
            return;
        }

        $duration = $isTimed ? intdiv(hrtime(true) - $this->startedAt, 1000) : 0;
        $endedAt = Recorder::now();

        if ($outcome !== null && ! $this->isIgnored) {
            $this->recorder->add(self::TYPE, $endedAt - $duration, [
                // Without one, a duration of 0 would count as a very short run.
                ...($isTimed ? ['duration' => $duration] : []),
                'name' => $this->name($task),
                'expression' => Text::identifier($task->expression, self::MAX_EXPRESSION_BYTES),
                'outcome' => $outcome,
                ...$this->recorder->server(),
            ]);
        }

        if ($this->isExecution) {
            $this->user->add($endedAt, afterFatalError: $isInterrupted);
        }
    }

    private function outcome(Event $task): string
    {
        return $task->exitCode === 0 ? self::PROCESSED : self::FAILED;
    }

    /**
     * Never the description of a command, which is prose, nor the summary that Laravel shows, which may be the whole
     * line for the shell.
     */
    private function name(Event $task): string
    {
        if (! $task instanceof CallbackEvent) {
            return CommandName::inShell((string) $task->command);
        }

        $job = $this->job($task);

        return $job === null
            ? Text::identifier(is_string($task->description) && $task->description !== '' ? $task->description : 'Callback', self::MAX_NAME_BYTES)
            : JobName::of(['data' => ['commandName' => $job]]);
    }

    /**
     * The class of a scheduled job. Laravel wraps it in a closure, and describes it by the name that the application gives it.
     */
    private function job(CallbackEvent $task): ?string
    {
        $callback = (new ReflectionProperty(CallbackEvent::class, 'callback'))->getValue($task);

        if (! $callback instanceof Closure) {
            return null;
        }

        $closure = new ReflectionFunction($callback);

        if ($closure->getClosureScopeClass()?->getName() !== Schedule::class) {
            return null;
        }

        $job = $closure->getClosureUsedVariables()['job'] ?? null;

        return is_object($job) ? $job::class : (is_string($job) ? $job : null);
    }
}
