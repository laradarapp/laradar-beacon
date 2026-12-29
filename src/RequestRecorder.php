<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Carbon;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function in_array;

/**
 * Turns each handled request into one record.
 *
 * Nothing thrown in here may reach the host application, so both entry points swallow every fault.
 */
final class RequestRecorder
{
    private const array STANDARD_METHODS = [
        'GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'CONNECT', 'TRACE',
    ];

    private ?Carbon $respondedAt = null;

    public function __construct(
        private readonly SpoolWriter $spool,
        private readonly Router $router,
        private readonly FaultLog $faults,
    ) {}

    /**
     * Note when the response was ready, so that work done after sending it is not counted.
     */
    public function responseReady(): void
    {
        try {
            $this->respondedAt = Carbon::now();
        } catch (Throwable) {
            // Never the host application's problem.
        }
    }

    /**
     * Measure the spool and write the record, once the response has been sent.
     */
    public function requestTerminated(Carbon $startedAt, Request $request, Response $response): void
    {
        try {
            $this->spool->measure();
        } catch (Throwable $fault) {
            // No reason to lose the record.
            $this->faults->report($fault);
        }

        try {
            if ($this->respondedAt instanceof Carbon) {
                $this->spool->write($this->record($startedAt, $this->respondedAt, $request, $response)->toLine());
            }
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        } finally {
            $this->respondedAt = null;
        }
    }

    private function record(Carbon $startedAt, Carbon $respondedAt, Request $request, Response $response): RequestRecord
    {
        $route = $this->route($request);
        $timestamp = $this->microseconds($startedAt);

        return new RequestRecord(
            timestamp: $timestamp,
            traceId: Uuid::uuid7()->toString(),
            executionId: Uuid::uuid7()->toString(),
            // The system clock can be set back while a request runs.
            duration: max(0, $this->microseconds($respondedAt) - $timestamp),
            method: $this->method($request),
            domain: $route?->getDomain() ?? '',
            path: $route instanceof Route ? '/'.ltrim($route->uri(), '/') : '',
            status: $response->getStatusCode(),
        );
    }

    /**
     * The route the application registered for the request, if there is one.
     *
     * When a URL only answers to other methods, Laravel replies to OPTIONS through a route it makes up
     * on the spot, with the raw path as its pattern. Such a route responds to OPTIONS alone and is not
     * in the collection. Patterns are compared, because cached routes are not always the same objects.
     */
    private function route(Request $request): ?Route
    {
        $route = $request->route();

        if (! $route instanceof Route || $route->methods() !== ['OPTIONS']) {
            return $route instanceof Route ? $route : null;
        }

        foreach ($this->router->getRoutes()->get('OPTIONS') as $registered) {
            if ($registered->uri() === $route->uri() && $registered->getDomain() === $route->getDomain()) {
                return $route;
            }
        }

        return null;
    }

    /**
     * `_method` and `X-HTTP-Method-Override` let a body or header value into the request's method,
     * so only a well-known one is taken from there.
     */
    private function method(Request $request): string
    {
        $method = $request->getMethod();

        return in_array($method, self::STANDARD_METHODS, true) ? $method : $request->getRealMethod();
    }

    private function microseconds(Carbon $time): int
    {
        return (int) $time->format('Uu');
    }
}
