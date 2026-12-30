<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Closure;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function in_array;
use function is_string;
use function json_encode;
use function max;
use function strlen;
use function substr;

/**
 * Collects the records of one HTTP request, and writes them once the response has been sent. Those of a very
 * large request are written in parts, so that they never take much memory.
 *
 * Records are encoded when they are added. The memory in use is then the bytes that wait to be written,
 * and nothing here keeps an object of the application alive.
 */
final class Recorder
{
    private const array FATAL_ERRORS = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];

    /**
     * At this many records or bytes, a part is written while the request is still running.
     */
    private const int MAX_RECORDS = 500;

    private const int MAX_BYTES = 1024 ** 2;

    private const int MAX_NAME_BYTES = 2100;

    private ?string $traceId = null;

    private ?string $executionId = null;

    private string $requestName = '';

    /** The records that wait to be written, one per line. */
    private string $lines = '';

    /** How many they are. */
    private int $count = 0;

    private ?Carbon $respondedAt = null;

    private bool $endedFatally = false;

    /** Whether the record of the request itself is among those added. */
    private bool $hasRequest = false;

    /** Whether the package itself is reading something of the application. */
    private bool $isReading = false;

    public function __construct(
        private readonly Kernel $kernel,
        private readonly SpoolWriter $spool,
        private readonly FaultLog $faults,
        private readonly UserRecorder $user,
        private readonly Redactor $redactor,
        private readonly bool $recordsRequests = true,
        private readonly bool $recordsUsers = true,
    ) {}

    /**
     * One record as a line of a chunk, including its newline.
     *
     * The fields that every type starts with are plain numbers and ids, so they need no encoder. That saves
     * a third of the time, for something done hundreds of times in a request.
     *
     * @param  array<string, mixed>|string  $fields  The type's own fields, in the order of the format specification, or those encoded
     */
    public static function line(string $type, int $timestamp, string $traceId, string $executionId, array|string $fields): string
    {
        return "{\"v\":1,\"type\":\"{$type}\",\"timestamp\":{$timestamp},\"trace_id\":\"{$traceId}\",\"execution_id\":\"{$executionId}\","
            .substr(is_string($fields) ? $fields : self::encode($fields), 1)."\n";
    }

    /**
     * @param  array<mixed>|object  $value
     */
    public static function encode(array|object $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
        return ! $this->isReading && $this->kernel->requestStartedAt() instanceof Carbon;
    }

    /**
     * Read something of the application without recording what that does, such as the query of an accessor.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public function quietly(Closure $read): mixed
    {
        $this->isReading = true;

        try {
            return $read();
        } finally {
            $this->isReading = false;
        }
    }

    /**
     * What the current request is called, such as `GET /products/{product}`. Empty while no route is known, and
     * worked out once from then on, because every log line has it.
     */
    public function requestName(): string
    {
        if ($this->requestName === '') {
            $this->requestName = Text::identifier(RequestRecord::of($this->currentRequest())->name(), self::MAX_NAME_BYTES);
        }

        return $this->requestName;
    }

    /**
     * Add a record to those of the current request, if there is one.
     *
     * @param  int  $timestamp  Microseconds since the Unix epoch
     * @param  array<string, mixed>|string  $fields  The type's own fields, in the order of the format specification, or those encoded
     */
    public function add(string $type, int $timestamp, array|string $fields): void
    {
        // As in isRecording(), without the call: this runs for every record.
        if ($this->isReading || ! $this->kernel->requestStartedAt() instanceof Carbon) {
            return;
        }

        $this->traceId ??= Uuid::uuid7()->toString();
        $this->executionId ??= Uuid::uuid7()->toString();
        $this->lines .= self::line($type, $timestamp, $this->traceId, $this->executionId, $fields);
        $this->count++;

        if ($this->count >= self::MAX_RECORDS || strlen($this->lines) >= self::MAX_BYTES) {
            $this->write();
        }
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
        // When one step fails, that is no reason to lose the records.
        $this->attempt(fn () => $this->spool->measure());
        $this->attempt(fn () => $this->respondedAt instanceof Carbon
            ? $this->addRequest($startedAt, $this->respondedAt, $request, $response->getStatusCode())
            : null);
        $this->attempt(fn () => $this->addUser($this->respondedAt ?? Carbon::now()));
        $this->attempt($this->write(...));

        $this->forget();
    }

    /**
     * Note that PHP is ending the request with a fatal error.
     */
    public function fatalErrorReported(): void
    {
        $this->endedFatally = true;

        // The error may have come while the package was reading, and must be recorded all the same.
        $this->isReading = false;
    }

    /**
     * Write the records of a request that a fatal error has ended. Laravel has reported the error by now.
     */
    public function processEnded(): void
    {
        try {
            $startedAt = $this->kernel->requestStartedAt();

            // A warning silenced since then replaces the last error, so that alone does not tell.
            if (! $startedAt instanceof Carbon
                || ! $this->endedFatally && ! in_array(error_get_last()['type'] ?? null, self::FATAL_ERRORS, true)) {
                return;
            }

            // PHP may be out of memory, so what is ready goes first and as it is.
            $this->attempt($this->write(...));
            $this->addRequest($startedAt, $endedAt = Carbon::now(), $this->currentRequest(), 500);
            $this->attempt(fn () => $this->addUser($endedAt, afterFatalError: true));
            $this->write();
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    /**
     * Start afresh. The process of a request may handle others, which must not inherit anything.
     */
    public function forget(): void
    {
        $this->traceId = null;
        $this->executionId = null;
        $this->requestName = '';
        $this->lines = '';
        $this->count = 0;
        $this->respondedAt = null;
        $this->endedFatally = false;
        $this->hasRequest = false;
        $this->isReading = false;
        $this->redactor->forget();
    }

    private function attempt(Closure $step): void
    {
        try {
            $step();
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    private function addRequest(Carbon $startedAt, Carbon $endedAt, Request $request, int $status): void
    {
        // A fatal error after the response leads here twice. The first time knew the real status.
        if (! $this->recordsRequests || $this->hasRequest) {
            return;
        }

        $timestamp = $this->microseconds($startedAt);

        $this->add('request', $timestamp, RequestRecord::of($request)->fields(
            // The system clock can be set back while a request runs.
            duration: max(0, $this->microseconds($endedAt) - $timestamp),
            status: $status,
            user: $this->quietly($this->user->id(...)),
        ));
        $this->hasRequest = true;
    }

    private function addUser(Carbon $endedAt, bool $afterFatalError = false): void
    {
        $fields = $this->recordsUsers ? $this->quietly(fn (): ?array => $this->user->fields($afterFatalError)) : null;

        if ($fields !== null) {
            $this->add('user', $this->microseconds($endedAt), $fields);
        }
    }

    /**
     * Looked up each time, because the next request under Octane has an application of its own.
     */
    private function currentRequest(): Request
    {
        return $this->kernel->getApplication()->make('request');
    }

    /**
     * Write what waits as one chunk. It is let go first, so that a failure loses it but never repeats it.
     *
     * This may run before the response has been sent, so it must not measure the spool.
     */
    private function write(): void
    {
        $lines = $this->lines;
        $this->lines = '';
        $this->count = 0;

        if ($lines !== '') {
            $this->spool->write($lines);
        }
    }

    private function microseconds(Carbon $time): int
    {
        return (int) $time->format('Uu');
    }
}
