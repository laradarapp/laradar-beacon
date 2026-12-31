<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Closure;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Log\Context\Events\ContextDehydrating;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Arr;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;

final class BeaconServiceProvider extends ServiceProvider
{
    /**
     * Named as text, because Octane is not a dependency of the package.
     */
    private const string OCTANE_REQUEST_RECEIVED = 'Laravel\Octane\Events\RequestReceived';

    /**
     * Laravel sets 32 KB aside for reporting that the memory ran out. Its report often needs more, and when that
     * fails too, the process ends before the package can write what it holds.
     */
    private const int RESERVED_BYTES = 512 * 1024;

    /**
     * Whether to record, from what the environment says of LARADAR_ENABLED and LARADAR_TOKEN.
     */
    public static function isEnabled(mixed $enabled, mixed $token): bool
    {
        return match ($enabled) {
            null, '' => $token !== null && $token !== '',
            true, '1' => true,
            default => false,
        };
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/laradar-beacon.php', 'laradar-beacon');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([WatchCommand::class]);
        }

        if (config('laradar-beacon.enabled') !== true) {
            return;
        }

        try {
            $this->record();
        } catch (Throwable) {
            // Never the host application's problem.
        }
    }

    /**
     * Hook into a service as soon as the application uses it.
     *
     * @param  class-string  $service
     */
    private function whenResolved(string $service, Closure $hook): void
    {
        $this->callAfterResolving($service, function (object $instance) use ($hook): void {
            try {
                $hook($instance);
            } catch (Throwable) {
                // Never the host application's problem.
            }
        });
    }

    /**
     * Set aside more of the memory that Laravel lets go of before it reports a fatal error. Laravel does not document
     * the property, so without it everything is recorded all the same.
     */
    private function reserveMemory(): void
    {
        try {
            if (is_string(HandleExceptions::$reservedMemory) && strlen(HandleExceptions::$reservedMemory) < self::RESERVED_BYTES) {
                HandleExceptions::$reservedMemory = str_repeat('x', self::RESERVED_BYTES);
            }
        } catch (Throwable) {
            // Laravel's own reserve is then all there is.
        }
    }

    /**
     * Every kind of process gets these hooks. They do nothing until an execution starts.
     */
    private function record(): void
    {
        $this->reserveMemory();

        $faults = new FaultLog(config('laradar-beacon.spool'));
        $ignored = $this->list('ignore');
        $redactor = new Redactor($this->list('redact'));
        $recorder = new Recorder($this->spoolWriter(), $faults, $redactor, [
            Recorder::REQUEST => $this->rate('sample_requests'),
            'job' => $this->rate('sample_jobs'),
            'command' => $this->rate('sample_commands'),
            'scheduled_task' => $this->rate('sample_scheduled_tasks'),
        ], config('laradar-beacon.server_name'));
        $user = $this->userRecorder($recorder, $faults, isIgnored: in_array('user', $ignored, true));

        $events = $this->app->make('events');

        $this->whenResolved(KernelContract::class, function (KernelContract $kernel) use ($events, $recorder, $user, $ignored): void {
            if ($kernel instanceof Kernel) {
                $this->recordRequests($events, $kernel, new RequestRecorder($kernel, $recorder, $user, isIgnored: in_array('request', $ignored, true)), $recorder);
            }
        });

        $trace = new TraceContext($recorder, $faults);
        $events->listen(ContextDehydrating::class, $trace->contextLeaving(...));

        $this->recordJobs($events, new JobRecorder($recorder, $faults, $user, $trace, isIgnored: in_array('job_attempt', $ignored, true)), $ignored);

        if ($this->app->runningInConsole()) {
            $commands = new CommandRecorder($recorder, $faults, $user, $trace, isIgnored: in_array('command', $ignored, true));
            $events->listen(CommandStarting::class, $commands->commandStarting(...));
            $events->listen(CommandFinished::class, $commands->commandFinished(...));

            $tasks = new ScheduledTaskRecorder($recorder, $faults, $user, $trace, isIgnored: in_array('scheduled_task', $ignored, true));
            $events->listen(ScheduledTaskStarting::class, $tasks->taskStarting(...));
            $events->listen(ScheduledTaskFinished::class, $tasks->taskFinished(...));
            $events->listen(ScheduledTaskFailed::class, $tasks->taskFailed(...));
            $events->listen(ScheduledTaskSkipped::class, $tasks->taskSkipped(...));
            $events->listen(ScheduledBackgroundTaskFinished::class, $tasks->backgroundTaskFinished(...));
            $events->listen(CommandFinished::class, $tasks->commandFinished(...));
        }

        if (! in_array('query', $ignored, true)) {
            $events->listen(QueryExecuted::class, (new QueryRecorder($recorder, $faults))->queryExecuted(...));
        }

        if (! in_array('outgoing_request', $ignored, true)) {
            $this->whenResolved(HttpFactory::class, function (HttpFactory $http) use ($recorder, $faults): void {
                $http->globalMiddleware(new OutgoingRequestRecorder($recorder, $faults));
            });
        }

        if (! in_array('cache_event', $ignored, true)) {
            $events->listen(array_keys(CacheRecorder::EVENTS), (new CacheRecorder($recorder, $faults))->cacheUsed(...));
        }

        if (! in_array('mail', $ignored, true)) {
            $mail = new MailRecorder($recorder, $faults);
            $events->listen(MessageSending::class, $mail->messageSending(...));
            $events->listen(MessageSent::class, $mail->messageSent(...));
        }

        if (! in_array('notification', $ignored, true)) {
            $notifications = new NotificationRecorder($recorder, $faults);
            $events->listen(NotificationSending::class, $notifications->notificationSending(...));
            $events->listen(NotificationFailed::class, $notifications->notificationFailed(...));
            $events->listen(NotificationSent::class, $notifications->notificationSent(...));
        }

        // Also when they are ignored, because one of them ends the report of an exception.
        $events->listen(MessageLogged::class, (new LogRecorder(
            $recorder,
            $faults,
            $redactor,
            config('laradar-beacon.log_level'),
            isIgnored: in_array('log', $ignored, true),
        ))->messageLogged(...));

        $exceptions = in_array('exception', $ignored, true) ? null : new ExceptionRecorder($recorder, $faults, $user);

        // Another package may have wrapped the handler, as Collision does in the console. The wrapper passes this on to
        // the handler within, which may then have several of these listeners.
        $this->whenResolved(ExceptionHandlerContract::class, function (object $handler) use ($recorder, $faults, $exceptions): void {
            $reportable = [$handler, 'reportable'];

            if (! is_callable($reportable)) {
                $faults->report(new RuntimeException('The exception handler of the application does not say what it reports.'));

                return;
            }

            $reportable(fn (FatalError $error) => $recorder->fatalErrorReported());

            if ($exceptions instanceof ExceptionRecorder) {
                $reportable($exceptions->listener());
            }
        });

        register_shutdown_function($recorder->processEnded(...));
    }

    private function recordRequests(Dispatcher $events, Kernel $kernel, RequestRecorder $requests, Recorder $recorder): void
    {
        $recorder->startRequestsWith($requests->start(...));

        $events->listen(RequestHandled::class, $requests->responseReady(...));

        // An earlier request in the same process may have ended without being terminated.
        $events->listen(self::OCTANE_REQUEST_RECEIVED, fn () => $requests->forget());

        // Handlers run when a request took longer than the threshold, and every request must count,
        // even one during which the system clock was set back.
        $kernel->whenRequestLifecycleIsLongerThan(-INF, $requests->terminated(...));
    }

    /**
     * Any process can queue jobs, and run some of them at once.
     *
     * @param  list<string>  $ignored
     */
    private function recordJobs(Dispatcher $events, JobRecorder $jobs, array $ignored): void
    {
        if (! in_array('queued_job', $ignored, true)) {
            $events->listen(JobQueued::class, $jobs->jobQueued(...));
        }

        $events->listen(JobProcessing::class, $jobs->jobStarting(...));
        $events->listen([JobProcessed::class, JobFailed::class, JobReleasedAfterException::class], $jobs->outcomeKnown(...));
        $events->listen(JobAttempted::class, $jobs->jobAttempted(...));
        $events->listen(JobTimedOut::class, $jobs->jobTimedOut(...));
        $events->listen([Looping::class, JobPopping::class, WorkerStopping::class], fn () => $jobs->workerMovedOn());
    }

    private function spoolWriter(): SpoolWriter
    {
        $path = config('laradar-beacon.spool');

        // A configuration cached before the package was updated lacks the newer keys.
        return new SpoolWriter($path, new SpoolUsage(
            $path,
            config('laradar-beacon.max_files', SpoolUsage::DEFAULT_MAX_FILES),
            config('laradar-beacon.max_bytes', SpoolUsage::DEFAULT_MAX_BYTES),
        ));
    }

    private function userRecorder(Recorder $recorder, FaultLog $faults, bool $isIgnored): UserRecorder
    {
        $name = config('laradar-beacon.user_name_attribute');
        $username = config('laradar-beacon.user_username_attribute');

        return new UserRecorder(
            $recorder,
            $faults,
            is_string($name) && $name !== '' ? $name : 'name',
            is_string($username) ? $username : '',
            $isIgnored,
        );
    }

    /**
     * A share from 0 to 1. Anything else is a mistake, which must not lose records.
     */
    private function rate(string $setting): float
    {
        $rate = config("laradar-beacon.{$setting}");

        return is_numeric($rate) && $rate >= 0 && $rate <= 1 ? (float) $rate : 1.0;
    }

    /**
     * The lower-case names in a setting that lists them separated by commas, or as an array in a published file.
     *
     * @return list<string>
     */
    private function list(string $setting): array
    {
        $names = config("laradar-beacon.{$setting}");

        return array_values(array_filter(array_map(
            fn (string $name): string => mb_strtolower(trim($name)),
            is_string($names) ? explode(',', $names) : array_filter(Arr::wrap($names), is_string(...)),
        ), fn (string $name): bool => $name !== ''));
    }
}
