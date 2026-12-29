<?php

declare(strict_types=1);

namespace Laradar\Beacon;

/**
 * One request, as version 1 of the `request` record in tests/Formats/README.md.
 */
final readonly class RequestRecord
{
    /**
     * @param  int  $timestamp  Start of the request, in microseconds since the Unix epoch
     * @param  int  $duration  Microseconds from the start until the response was ready
     * @param  string  $domain  The route's own domain pattern, or empty
     * @param  string  $path  The route pattern, or empty when no route matched
     */
    public function __construct(
        public int $timestamp,
        public string $traceId,
        public string $executionId,
        public int $duration,
        public string $method,
        public string $domain,
        public string $path,
        public int $status,
    ) {}

    /**
     * The record as one line of a chunk, including its newline.
     */
    public function toLine(): string
    {
        return json_encode([
            'v' => 1,
            'type' => 'request',
            'timestamp' => $this->timestamp,
            'trace_id' => $this->traceId,
            'execution_id' => $this->executionId,
            'duration' => $this->duration,
            'method' => $this->method,
            'domain' => $this->domain,
            'path' => $this->path,
            'status' => $this->status,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }
}
