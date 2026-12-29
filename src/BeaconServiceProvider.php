<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\ServiceProvider;
use Throwable;

final class BeaconServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/laradar-beacon.php', 'laradar-beacon');
    }

    public function boot(): void
    {
        if (config('laradar-beacon.enabled') !== true) {
            return;
        }

        $this->callAfterResolving(KernelContract::class, function (KernelContract $kernel): void {
            try {
                $this->recordRequests($kernel);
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

        $recorder = new RequestRecorder(new SpoolWriter(config('laradar-beacon.spool')), $this->app->make('router'));

        $this->app->make('events')->listen(RequestHandled::class, $recorder->responseReady(...));

        // Handlers run when a request took longer than the threshold, and every request must count,
        // even one during which the system clock was set back.
        $kernel->whenRequestLifecycleIsLongerThan(-INF, $recorder->requestTerminated(...));
    }
}
