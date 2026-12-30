<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function max;

/**
 * Knows when an HTTP request starts and ends, and records it. Its records are written once the response has been sent.
 */
final class RequestRecorder
{
    private const int MAX_NAME_BYTES = 2100;

    /** When the request of the current execution started. */
    private ?Carbon $startedAt = null;

    /** The same of the last one that ended. The kernel still names it while other handlers run. */
    private ?Carbon $finished = null;

    private ?Carbon $respondedAt = null;

    /** Whether the record of the request itself is among those added. */
    private bool $isRecorded = false;

    public function __construct(
        private readonly Kernel $kernel,
        private readonly Recorder $recorder,
        private readonly UserRecorder $user,
        private readonly bool $isIgnored = false,
    ) {}

    /**
     * Start the request that the kernel is handling, unless its records have been written already.
     */
    public function start(): void
    {
        $startedAt = $this->kernel->requestStartedAt();

        if (! $startedAt instanceof Carbon || $startedAt === $this->finished) {
            return;
        }

        $this->recorder->start(Recorder::REQUEST, $this->name(...), null, $this->endedFatally(...));

        $this->startedAt = $startedAt;
        $this->isRecorded = false;
    }

    /**
     * Note when the response was ready, so that work done after sending it is not counted.
     */
    public function responseReady(): void
    {
        try {
            $this->respondedAt = Carbon::now();

            // A command that handles a request by itself may never terminate it, and it must not start later on.
            if ($this->recorder->isRunning() && ! $this->startedAt instanceof Carbon) {
                $this->finished = $this->kernel->requestStartedAt();
            }
        } catch (Throwable) {
            // Never the host application's problem.
        }
    }

    /**
     * Write the records, once the response has been sent.
     */
    public function terminated(Carbon $startedAt, Request $request, Response $response): void
    {
        // Something else is running when a command, for example, handles a request by itself.
        if ($this->recorder->isRunning() && $this->startedAt instanceof Carbon) {
            $this->recorder->attempt(fn () => $this->respondedAt instanceof Carbon
                ? $this->add($startedAt, $this->respondedAt, $request, $response->getStatusCode())
                : null);
            $this->recorder->attempt(fn () => $this->user->add($this->microseconds($this->respondedAt ?? Carbon::now())));
            $this->recorder->finish();
        }

        $this->finished = $startedAt;
        $this->startedAt = null;
        $this->respondedAt = null;
    }

    /**
     * Start afresh. An earlier request in the same process may have ended without being terminated.
     */
    public function forget(): void
    {
        $this->recorder->forget();
        $this->startedAt = null;
        $this->finished = null;
        $this->respondedAt = null;
    }

    /**
     * Such as `GET /products/{product}`. Empty while no route is known.
     */
    private function name(): string
    {
        return Text::identifier(RequestRecord::of($this->currentRequest())->name(), self::MAX_NAME_BYTES);
    }

    private function endedFatally(): void
    {
        $endedAt = Carbon::now();

        if ($this->startedAt instanceof Carbon) {
            $this->add($this->startedAt, $endedAt, $this->currentRequest(), 500);
        }

        $this->user->add($this->microseconds($endedAt), afterFatalError: true);
    }

    private function add(Carbon $startedAt, Carbon $endedAt, Request $request, int $status): void
    {
        // A fatal error after the response leads here twice. The first time knew the real status.
        if ($this->isIgnored || $this->isRecorded || ! $this->recorder->isRecording()) {
            return;
        }

        $timestamp = $this->microseconds($startedAt);

        $this->recorder->add('request', $timestamp, RequestRecord::of($request)->fields(
            // The system clock can be set back while a request runs.
            duration: max(0, $this->microseconds($endedAt) - $timestamp),
            status: $status,
            user: $this->user->id(),
        ));
        $this->isRecorded = true;
    }

    /**
     * Looked up each time, because the next request under Octane has an application of its own.
     */
    private function currentRequest(): Request
    {
        return $this->kernel->getApplication()->make('request');
    }

    private function microseconds(Carbon $time): int
    {
        return (int) $time->format('Uu');
    }
}
