<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Closure;
use Ramsey\Uuid\Uuid;
use Throwable;

use function in_array;
use function is_string;
use function json_encode;
use function random_int;
use function strlen;
use function substr;

/**
 * Collects the records of one execution at a time, and writes them when it ends. Those of a very large one are
 * written in parts, so that they never take much memory.
 *
 * Records are encoded when they are added. The memory in use is then the bytes that wait to be written,
 * and nothing here keeps an object of the application alive.
 */
final class Recorder
{
    public const string REQUEST = 'request';

    /** Nothing runs that is recorded. */
    private const int IDLE = 0;

    private const int RECORDING = 1;

    /** The execution is over and written, but Laravel may still report what ended it. */
    private const int ENDING = 3;

    /** The package itself is reading something of the application. */
    private const int READING = 2;

    /** An execution runs of which nothing is recorded. */
    private const int SAMPLED_OUT = 4;

    /** What is taken while an execution is ending. */
    private const array LATE_TYPES = ['exception', 'log'];

    private const array FATAL_ERRORS = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];

    /**
     * At this many records or bytes, a part is written while the execution is still running.
     */
    private const int MAX_RECORDS = 500;

    private const int MAX_BYTES = 1024 ** 2;

    /** The same once the first record that waits is older than this when another is added. */
    private const int MAX_WAIT_NANOSECONDS = 5_000_000_000;

    /** How finely a share of executions can be given. */
    private const int RATE_STEPS = 1_000_000;

    private int $state = self::IDLE;

    /** What reading interrupted. */
    private int $stateBefore = self::IDLE;

    /** Starts the request that is being handled, if there is one. */
    private ?Closure $startRequest = null;

    /** The type of the execution's own record. */
    private string $type = '';

    /** What the execution is called, or what finds that out. */
    private string|Closure $name = '';

    /** Adds the execution's own record after a fatal error. */
    private ?Closure $ended = null;

    /** Adds the records of what runs within the execution then. */
    private ?Closure $interrupted = null;

    private string $traceId = '';

    /** Empty when nothing of the execution is recorded. */
    private string $executionId = '';

    /** The records that wait to be written, one per line. */
    private string $lines = '';

    /** How many they are. */
    private int $count = 0;

    /** When the first of them was added, on the clock that is never set. */
    private int $waitingSince = 0;

    private bool $endedFatally = false;

    /**
     * @param  array<string, float>  $rates  The share of executions of each type that are recorded, from 0 to 1. All of them unless given
     */
    public function __construct(
        private readonly SpoolWriter $spool,
        private readonly FaultLog $faults,
        private readonly Redactor $redactor,
        private readonly array $rates = [],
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
     * A request has no event at its start, so it starts when something first needs it. This is called whenever nothing
     * runs, and may call start().
     *
     * @param  Closure(): void  $start
     */
    public function startRequestsWith(Closure $start): void
    {
        $this->startRequest = $start;
    }

    /**
     * What runs within an execution may have a record of its own, which a fatal error must not lose either.
     *
     * @param  Closure(): void  $interrupted  Adds those records, before that of the execution itself
     */
    public function whenInterrupted(Closure $interrupted): void
    {
        $this->interrupted = $interrupted;
    }

    /**
     * Start an execution. Only call this when none is running.
     *
     * Whether it is recorded is decided here, once and for everything in it. If not, it runs like any other, so that
     * what it does starts no execution of its own, and still has a trace for the work it causes elsewhere.
     *
     * @param  string  $type  The type of its own record
     * @param  string|Closure(): string  $name  What it is called, or what finds that out, which gives nothing while it is unknown
     * @param  string|null  $traceId  A new one unless given
     * @param  (Closure(): void)|null  $ended  Adds its own record after a fatal error
     * @param  string|null  $executionId  A new one unless given
     */
    public function start(string $type, string|Closure $name, ?string $traceId, ?Closure $ended = null, ?string $executionId = null): void
    {
        $this->forget();

        $this->type = $type;
        $this->name = $name;
        $this->ended = $ended;
        $this->traceId = $traceId ?? Uuid::uuid7()->toString();

        if ($this->isChosen($type)) {
            $this->executionId = $executionId ?? Uuid::uuid7()->toString();
            $this->state = self::RECORDING;
        } else {
            $this->state = self::SAMPLED_OUT;
        }
    }

    /**
     * Whether an execution is running. Other work then belongs to it.
     */
    public function isRunning(): bool
    {
        if ($this->state === self::IDLE && $this->startRequest instanceof Closure) {
            ($this->startRequest)();
        }

        return $this->state !== self::IDLE && $this->state !== self::ENDING;
    }

    /**
     * Whether an execution is over, but Laravel may still report what ended it.
     */
    public function isEnding(): bool
    {
        // The application may end the report itself, and then nothing announces that the scheduler has moved on.
        if ($this->state === self::ENDING
            && $this->type === ScheduledTaskRecorder::TYPE
            && ScheduledTaskRecorder::isChoosing()) {
            $this->forget();
        }

        return $this->state === self::ENDING;
    }

    /**
     * Whether a record would be taken now. While an execution is ending, only an exception or a log line would.
     */
    public function isRecording(): bool
    {
        // Every hook asks this first, so the usual answer takes one comparison.
        if ($this->state === self::RECORDING) {
            return true;
        }

        return $this->isEnding()
            ? $this->executionId !== ''
            : $this->isRunning() && $this->state === self::RECORDING;
    }

    /**
     * The trace of the current execution, for the work it causes elsewhere. Null when nothing runs.
     */
    public function traceId(): ?string
    {
        return $this->isRunning() ? $this->traceId : null;
    }

    /**
     * The id of the current execution, or null when nothing is recorded.
     */
    public function executionId(): ?string
    {
        return $this->isRunning() && $this->executionId !== '' ? $this->executionId : null;
    }

    /**
     * The type of the current execution's own record.
     */
    public function type(): string
    {
        return $this->type;
    }

    /**
     * What the current execution is called. It is worked out once, because every log line has it.
     */
    public function name(): string
    {
        if ($this->name instanceof Closure) {
            $name = ($this->name)();

            if ($name === '') {
                return '';
            }

            $this->name = $name;
        }

        return $this->name;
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
        if ($this->state === self::READING) {
            return $read();
        }

        $this->stateBefore = $this->state;
        $this->state = self::READING;

        try {
            return $read();
        } finally {
            $this->stopReading();
        }
    }

    /**
     * Add a record to those of the current execution, if there is one.
     *
     * @param  int  $timestamp  Microseconds since the Unix epoch
     * @param  array<string, mixed>|string  $fields  The type's own fields, in the order of the format specification, or those encoded
     */
    public function add(string $type, int $timestamp, array|string $fields): void
    {
        // This runs for every record, so the usual case takes one comparison.
        if ($this->state !== self::RECORDING) {
            if ($this->isEnding()) {
                $this->addLate($type, $timestamp, $fields);
            }

            if (! $this->isRunning() || $this->state !== self::RECORDING) {
                return;
            }
        }

        $this->lines .= self::line($type, $timestamp, $this->traceId, $this->executionId, $fields);
        $now = hrtime(true);

        if ($this->count++ === 0) {
            $this->waitingSince = $now;
        }

        if ($this->count >= self::MAX_RECORDS
            || strlen($this->lines) >= self::MAX_BYTES
            || $now - $this->waitingSince > self::MAX_WAIT_NANOSECONDS) {
            $this->write(mayMeasure: $this->type !== self::REQUEST);
        }
    }

    /**
     * End the current execution and write what waits. The response of a request must have been sent.
     *
     * @param  bool  $mayReport  Whether Laravel still reports an exception that ended it. That and its log line are then
     *                           taken until the next execution starts, and written at once: that may be hours away
     */
    public function finish(bool $mayReport = false): void
    {
        $this->attempt(fn () => $this->write(mayMeasure: true));

        if ($mayReport && in_array($this->state, [self::RECORDING, self::SAMPLED_OUT], true)) {
            $this->state = self::ENDING;
        } else {
            $this->forget();
        }
    }

    /**
     * Take nothing more of an execution that is over.
     */
    public function closeEnded(): void
    {
        if ($this->state === self::ENDING) {
            $this->forget();
        }
    }

    /**
     * Do one step of several, so that its failure is no reason to lose the records of the others.
     */
    public function attempt(Closure $step): void
    {
        try {
            $step();
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    /**
     * Note that PHP is ending the process with a fatal error.
     */
    public function fatalErrorReported(): void
    {
        $this->endedFatally = true;

        // What was freed can then be used for values of any size. The memory may have run out.
        gc_mem_caches();

        // The error may have come while the package was reading, and must be recorded all the same.
        $this->stopReading();
    }

    /**
     * Record again, although what the package was reading never came to its end.
     */
    public function stopReading(): void
    {
        if ($this->state === self::READING) {
            $this->state = $this->stateBefore;
        }
    }

    /**
     * Write what waits now, because the process is about to be killed.
     */
    public function writeNow(): void
    {
        $this->attempt(fn () => $this->write(mayMeasure: $this->type !== self::REQUEST));
    }

    /**
     * Write the records of an execution that a fatal error has ended. Laravel has reported the error by now.
     */
    public function processEnded(): void
    {
        $this->attempt(function (): void {
            $this->stopReading();

            // A warning silenced since then replaces the last error, so that alone does not tell.
            if (! $this->endedFatally && ! in_array(error_get_last()['type'] ?? null, self::FATAL_ERRORS, true)
                || ! $this->isRunning()) {
                return;
            }

            $mayMeasure = $this->type !== self::REQUEST;

            // PHP may be out of memory, so what is ready goes first and as it is.
            $this->attempt(fn () => $this->write($mayMeasure));
            $this->attempt(fn () => $this->interrupted instanceof Closure ? ($this->interrupted)() : null);
            $this->attempt(fn () => $this->ended instanceof Closure ? ($this->ended)() : null);
            $this->write($mayMeasure);
        });
    }

    /**
     * Start afresh. A process may run many executions, which must not inherit anything.
     */
    public function forget(): void
    {
        $this->state = self::IDLE;
        $this->type = '';
        $this->name = '';
        $this->ended = null;
        $this->traceId = '';
        $this->executionId = '';
        $this->lines = '';
        $this->count = 0;
        $this->endedFatally = false;
        $this->redactor->forget();
        Text::forgetJob();
    }

    /**
     * PHP's other random numbers can be seeded, and drawing one would change those that the application gets.
     */
    private function isChosen(string $type): bool
    {
        $rate = $this->rates[$type] ?? 1.0;

        return $rate >= 1.0 || $rate > 0.0 && random_int(1, self::RATE_STEPS) <= $rate * self::RATE_STEPS;
    }

    /**
     * Take what Laravel reports once an execution is over.
     *
     * @param  array<string, mixed>|string  $fields
     */
    private function addLate(string $type, int $timestamp, array|string $fields): void
    {
        if (in_array($type, self::LATE_TYPES, true)) {
            $this->lines = self::line($type, $timestamp, $this->traceId, $this->executionId, $fields);
            $this->write(mayMeasure: true);
        }
    }

    /**
     * Write what waits as one chunk. It is let go first, so that a failure loses it but never repeats it.
     *
     * @param  bool  $mayMeasure  Never before a response has been sent: counting a large spool takes long enough to notice
     */
    private function write(bool $mayMeasure): void
    {
        $lines = $this->lines;
        $this->lines = '';
        $this->count = 0;

        if ($lines === '') {
            return;
        }

        if ($mayMeasure) {
            // A spool that cannot be measured may still take the records.
            $this->attempt($this->spool->measure(...));
        }

        $this->spool->write($lines);
    }
}
