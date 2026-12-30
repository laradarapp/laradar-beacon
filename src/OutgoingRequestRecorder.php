<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Closure;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

use function hrtime;
use function intdiv;

/**
 * Middleware for Laravel's HTTP client that records every attempt and every redirect as a request of its own.
 *
 * It only watches: the application gets the same promise as without it.
 */
final readonly class OutgoingRequestRecorder
{
    private const int MAX_HOST_BYTES = 255;

    public function __construct(
        private Recorder $recorder,
        private FaultLog $faults,
    ) {}

    public function __invoke(callable $handler): Closure
    {
        return function (RequestInterface $request, array $options) use ($handler): mixed {
            $startedAt = hrtime(true);

            try {
                $promise = $handler($request, $options);
            } catch (GuzzleException $exception) {
                // Laravel's fakes throw where a real handler returns a rejected promise.
                $this->finished($request, $startedAt, $exception);

                throw $exception;
            }

            try {
                $this->watch($promise, fn (mixed $outcome) => $this->finished($request, $startedAt, $outcome));
            } catch (Throwable $fault) {
                $this->faults->report($fault);
            }

            return $promise;
        };
    }

    /**
     * A promise that is already settled is read at once: Guzzle does not call the handlers of a rejected one
     * before the application gets the exception.
     *
     * @param  Closure(mixed): void  $finished
     */
    private function watch(PromiseInterface $promise, Closure $finished): void
    {
        if ($promise->getState() === PromiseInterface::PENDING) {
            $promise->then($finished, $finished);

            return;
        }

        try {
            $outcome = $promise->wait();
        } catch (Throwable $reason) {
            $outcome = $reason;
        }

        $finished($outcome);
    }

    /**
     * @param  mixed  $outcome  The response, or the reason why there is none
     */
    private function finished(RequestInterface $request, int $startedAt, mixed $outcome): void
    {
        try {
            if (! $this->recorder->isRecording()) {
                return;
            }

            $duration = intdiv(hrtime(true) - $startedAt, 1000);

            $this->recorder->add('outgoing_request', Recorder::now() - $duration, [
                'duration' => $duration,
                'host' => Text::identifier($request->getUri()->getHost(), self::MAX_HOST_BYTES),
                'status' => $this->status($outcome),
            ]);
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    /**
     * A call can fail after its status has arrived. Which exceptions then carry the response differs
     * between the versions of Guzzle that Laravel accepts.
     */
    private function status(mixed $outcome): int
    {
        if ($outcome instanceof Throwable && method_exists($outcome, 'getResponse')) {
            $outcome = $outcome->getResponse();
        }

        return $outcome instanceof ResponseInterface ? $outcome->getStatusCode() : 0;
    }
}
