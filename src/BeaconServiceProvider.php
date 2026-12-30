<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;

final class BeaconServiceProvider extends ServiceProvider
{
    /**
     * Named as text, because Octane is not a dependency of the package.
     */
    private const string OCTANE_REQUEST_RECEIVED = 'Laravel\Octane\Events\RequestReceived';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/laradar-beacon.php', 'laradar-beacon');
    }

    public function boot(): void
    {
        if (config('laradar-beacon.enabled') !== true) {
            return;
        }

        $this->whenResolved(KernelContract::class, $this->recordRequests(...));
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

    private function recordRequests(KernelContract $kernel): void
    {
        if (! $kernel instanceof Kernel) {
            return;
        }

        $faults = new FaultLog(config('laradar-beacon.spool'));
        $ignored = $this->list('ignore');
        $user = $this->userRecorder($faults);
        $redactor = new Redactor($this->list('redact'));
        $recorder = new Recorder(
            $kernel,
            $this->spoolWriter(),
            $faults,
            $user,
            $redactor,
            recordsRequests: ! in_array('request', $ignored, true),
            recordsUsers: ! in_array('user', $ignored, true),
        );

        $events = $this->app->make('events');

        $events->listen(RequestHandled::class, $recorder->responseReady(...));

        // An earlier request in the same process may have ended without being terminated.
        $events->listen(self::OCTANE_REQUEST_RECEIVED, fn () => $recorder->forget());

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

        if (! in_array('log', $ignored, true)) {
            $events->listen(MessageLogged::class, (new LogRecorder(
                $recorder,
                $faults,
                $redactor,
                config('laradar-beacon.log_level'),
            ))->messageLogged(...));
        }

        $this->whenResolved(ExceptionHandlerContract::class, function (ExceptionHandlerContract $handler) use ($recorder, $faults, $user, $ignored): void {
            if (! $handler instanceof ExceptionHandler) {
                return;
            }

            $handler->reportable(fn (FatalError $error) => $recorder->fatalErrorReported());

            if (! in_array('exception', $ignored, true)) {
                $handler->reportable((new ExceptionRecorder($recorder, $faults, $user))->exceptionReported(...));
            }
        });

        // Handlers run when a request took longer than the threshold, and every request must count,
        // even one during which the system clock was set back.
        $kernel->whenRequestLifecycleIsLongerThan(-INF, $recorder->requestTerminated(...));

        register_shutdown_function($recorder->processEnded(...));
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

    private function userRecorder(FaultLog $faults): UserRecorder
    {
        $name = config('laradar-beacon.user_name_attribute');
        $username = config('laradar-beacon.user_username_attribute');

        return new UserRecorder(
            $faults,
            is_string($name) && $name !== '' ? $name : 'name',
            is_string($username) ? $username : '',
        );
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
