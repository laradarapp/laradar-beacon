<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Collects the records of one HTTP request, and writes them once the response has been sent.
 *
 * Records are encoded when they are added. The memory in use is then the bytes that wait to be written,
 * and nothing here keeps an object of the application alive.
 */
final class Recorder
{
    private ?string $traceId = null;

    private ?string $executionId = null;

    /** The records that wait to be written, one per line. */
    private string $lines = '';

    private ?Carbon $respondedAt = null;

    public function __construct(
        private readonly Kernel $kernel,
        private readonly SpoolWriter $spool,
        private readonly FaultLog $faults,
        private readonly bool $recordsRequests = true,
    ) {}

    /**
     * One record as a line of a chunk, including its newline.
     *
     * @param  array<string, mixed>  $record
     */
    public static function encode(array $record): string
    {
        return json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }

    /**
     * The current time, in microseconds since the Unix epoch.
     */
    public static function now(): int
    {
        return (int) (microtime(true) * 1_000_000);
    }

    /**
     * Whether an HTTP request is being handled. Nothing else is recorded.
     */
    public function isRecording(): bool
    {
        return $this->kernel->requestStartedAt() instanceof Carbon;
    }

    /**
     * Add a record to those of the current request, if there is one.
     *
     * @param  int  $timestamp  Microseconds since the Unix epoch
     * @param  array<string, mixed>  $fields  The type's own fields, in the order of the format specification
     */
    public function add(string $type, int $timestamp, array $fields): void
    {
        if (! $this->isRecording()) {
            return;
        }

        $this->lines .= self::encode([
            'v' => 1,
            'type' => $type,
            'timestamp' => $timestamp,
            'trace_id' => $this->traceId ??= Uuid::uuid7()->toString(),
            'execution_id' => $this->executionId ??= Uuid::uuid7()->toString(),
            ...$fields,
        ]);
    }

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
     * Measure the spool and write the records, once the response has been sent.
     */
    public function requestTerminated(Carbon $startedAt, Request $request, Response $response): void
    {
        try {
            $this->spool->measure();
        } catch (Throwable $fault) {
            // No reason to lose the records.
            $this->faults->report($fault);
        }

        try {
            if ($this->recordsRequests && $this->respondedAt instanceof Carbon) {
                $this->addRequest($startedAt, $this->respondedAt, $request, $response->getStatusCode());
            }
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }

        try {
            $this->write();
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }

        $this->forget();
    }

    private function addRequest(Carbon $startedAt, Carbon $endedAt, Request $request, int $status): void
    {
        $timestamp = $this->microseconds($startedAt);

        $this->add('request', $timestamp, RequestRecord::of($request, $this->kernel->getApplication()->make('router'))->fields(
            // The system clock can be set back while a request runs.
            duration: max(0, $this->microseconds($endedAt) - $timestamp),
            status: $status,
        ));
    }

    private function write(): void
    {
        if ($this->lines !== '') {
            $this->spool->write($this->lines);
        }
    }

    private function forget(): void
    {
        $this->traceId = null;
        $this->executionId = null;
        $this->lines = '';
        $this->respondedAt = null;
    }

    private function microseconds(Carbon $time): int
    {
        return (int) $time->format('Uu');
    }
}
