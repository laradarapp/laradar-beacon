<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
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

    public function __construct(private readonly SpoolWriter $spool) {}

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
     * Write the record, once the response has been sent.
     */
    public function requestTerminated(Carbon $startedAt, Request $request, Response $response): void
    {
        try {
            if ($this->respondedAt instanceof Carbon) {
                $this->spool->write($this->record($startedAt, $this->respondedAt, $request, $response)->toLine());
            }
        } catch (Throwable) {
            // Never the host application's problem.
        } finally {
            $this->respondedAt = null;
        }
    }

    private function record(Carbon $startedAt, Carbon $respondedAt, Request $request, Response $response): RequestRecord
    {
        $route = $request->route();
        $route = $route instanceof Route ? $route : null;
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
