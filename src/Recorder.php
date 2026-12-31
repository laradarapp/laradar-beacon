<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Closure;
use Ramsey\Uuid\Uuid;
use Throwable;

use function array_key_first;
use function array_key_last;
use function function_exists;
use function in_array;
use function is_int;
use function is_string;
use function json_encode;
use function random_int;
use function strlen;
use function substr;

/**
 * Collects the records of one execution at a time, and writes them when it ends. Those of a very large one are
 * written in parts, so that they never take much memory.
 *
 * Records are encoded when they are added, or when they are written if they are small and hold plain values. Both keep
 * the memory in use close to the bytes that are written, and nothing here keeps an object of the application alive.
 */
final class Recorder
{
    public const string REQUEST = 'request';

    public const int RECORDING = 1;

    /** Nothing runs that is recorded. */
    private const int IDLE = 0;

    /** The execution is over and written, but Laravel may still report what ended it. */
    private const int ENDING = 3;

    /** The package itself is reading something of the application. */
    private const int READING = 2;

    /** An execution runs of which nothing is recorded. */
    private const int SAMPLED_OUT = 4;

    private const array FATAL_ERRORS = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];

    /**
     * At this many records or bytes, a part is written while the execution is still running.
     */
    private const int MAX_RECORDS = 500;

    private const int MAX_BYTES = 1024 ** 2;

    /** After a fatal error the parts are this small, because there may be no memory to put a large one together. */
    private const int MAX_BYTES_AFTER_FATAL_ERROR = 16_384;

    private const int MAX_NAME_BYTES = 2100;

    private const int MAX_SERVER_BYTES = 255;

    /**
     * What says which execution made it. The other types are executions themselves, or log lines, which say it in their own
     * fields.
     */
    private const array TYPES_WITH_CALLER = [
        'query' => true, 'outgoing_request' => true, 'exception' => true, 'cache_event' => true,
        'queued_job' => true, 'job_attempt' => true, 'mail' => true, 'notification' => true,
    ];

    /** A record with more text is encoded at once. After a fatal error there may be little memory left to do it. */
    private const int MAX_WAITING_BYTES = 1024;

    /** About what a line takes besides the text of its record. */
    private const int LINE_BYTES = 300;

    /** The same once the first record that waits is older than this when another is added. */
    private const int MAX_WAIT_NANOSECONDS = 5_000_000_000;

    /** How finely a share of executions can be given. */
    private const int RATE_STEPS = 1_000_000;

    /** Only to be read outside. What runs for most records of a request compares it, which spares a call of isRecording(). */
    public int $state = self::IDLE;

    /** What reading interrupted. */
    private int $stateBefore = self::IDLE;

    /** Starts the request that is being handled, if there is one. */
    private ?Closure $startRequest = null;

    /** The type of the execution's own record. */
    private string $type = '';

    /** What the execution is called, or what finds that out. */
    private string|Closure $name = '';

    /** The last name of a request that was made safe. */
    private string $requestName = '';

    /** What became of it. */
    private string $safeRequestName = '';

    /** What ends each line that says which execution made it, with the closing brace. Empty until it is needed. */
    private string $caller = '';

    /** The name that is in it. */
    private string $callerName = '';

    /** The server as it is recorded. Null until it is needed, and empty when it is not known. */
    private ?string $server = null;

    /** Adds the execution's own record after a fatal error. */
    private ?Closure $ended = null;

    /** Adds the records of what runs within the execution then. */
    private ?Closure $interrupted = null;

    /** Empty until it is needed. */
    private string $traceId = '';

    /** Empty until it is needed. */
    private string $executionId = '';

    /** Whether the execution is recorded. */
    private bool $isChosen = false;

    /** @var array<int, string|array{0: RecordEncoder, ...}> The records that wait to be written: lines, and records that are not encoded yet */
    private array $waiting = [];

    /** How many they are. */
    private int $count = 0;

    /** About how many bytes they take. */
    private int $bytes = 0;

    /** How often what waits was written. */
    private int $writes = 0;

    /** When the first of them was added, on the clock that is never set. */
    private int $waitingSince = 0;

    private bool $endedFatally = false;

    /**
     * @param  array<string, float>  $rates  The share of executions of each type that are recorded, from 0 to 1. All of them unless given
     * @param  mixed  $serverName  What the application calls this server. Without a name it is that of the host
     */
    public function __construct(
        private readonly SpoolWriter $spool,
        private readonly FaultLog $faults,
        private readonly Redactor $redactor,
        private readonly array $rates = [],
        private readonly mixed $serverName = null,
    ) {}

    /**
     * One record as a line of a chunk, including its newline.
     *
     * The fields that every type starts with are plain numbers and ids, so they need no encoder. That saves
     * a third of the time, for something done hundreds of times in a request.
     *
     * @param  array<string, mixed>|string  $fields  The type's own fields, in the order of the format specification, or those encoded
     * @param  string  $caller  What goes in the place of the closing brace, as a RecordEncoder gets it
     */
    public static function line(string $type, int $timestamp, string $traceId, string $executionId, array|string $fields, string $caller = ''): string
    {
        $encoded = is_string($fields) ? $fields : self::encode($fields);

        return "{\"v\":1,\"type\":\"{$type}\",\"timestamp\":{$timestamp},\"trace_id\":\"{$traceId}\",\"execution_id\":\"{$executionId}\","
            .($caller === '' ? substr($encoded, 1) : substr($encoded, 1, -1).$caller)."\n";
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
        return self::microseconds(microtime(true));
    }

    /**
     * What microtime(true) gave, in microseconds.
     */
    public static function microseconds(float $time): int
    {
        return (int) ($time * 1_000_000);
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
        $this->traceId = $traceId ?? '';
        $this->executionId = $executionId ?? '';
        $this->isChosen = $this->isChosen($type);
        $this->state = $this->isChosen ? self::RECORDING : self::SAMPLED_OUT;

        if ($type !== self::REQUEST) {
            // The process may fork, and both sides must then have the same ids. Those of a request are made when they
            // are needed, which is mostly after the response. That does not cover a request that forks before: its child
            // gets ids of its own. This is accepted, because forking a web request is rare, as the child shares the
            // connections of its parent, and making the ids any earlier costs every request the time that this saves.
            $this->currentTraceId();
            $this->currentExecutionId();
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
            ? $this->isChosen
            : $this->isRunning() && $this->state === self::RECORDING;
    }

    /**
     * The trace of the current execution, for the work it causes elsewhere. Null when nothing runs.
     */
    public function traceId(): ?string
    {
        return $this->isRunning() ? $this->currentTraceId() : null;
    }

    /**
     * The id of the current execution, or null when nothing is recorded.
     */
    public function executionId(): ?string
    {
        return $this->isRunning() && $this->isChosen ? $this->currentExecutionId() : null;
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
     *
     * For a request that is the pattern of its route as the application wrote it. Pass it through safeName().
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
     * What name() gave as it is recorded. That of a request is made safe once, and only when it is written.
     */
    public function safeName(string $name): string
    {
        if ($this->type !== self::REQUEST) {
            return $name;
        }

        if ($name !== $this->requestName) {
            $this->safeRequestName = Text::identifier($name, self::MAX_NAME_BYTES);
            $this->requestName = $name;
        }

        return $this->safeRequestName;
    }

    /**
     * The field that says which server the execution runs on, or nothing when that is not known.
     *
     * The name of the host is asked for here, once in a process, and never in the configuration: that may have been
     * cached on another machine.
     *
     * @return array{server?: string}
     */
    public function server(): array
    {
        if ($this->server === null) {
            // A fault is no reason to ask again.
            $this->server = '';
            $this->attempt(function (): void {
                $name = is_string($this->serverName) || is_int($this->serverName) ? trim((string) $this->serverName) : '';

                if ($name === '' && function_exists('gethostname')) {
                    $name = (string) gethostname();
                }

                $this->server = Text::identifier($name, self::MAX_SERVER_BYTES);
            });
        }

        return $this->server === '' ? [] : ['server' => $this->server];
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
            if ($type === 'exception' && $this->isEnding()) {
                $this->writeLate(self::line($type, $timestamp, $this->currentTraceId(), $this->currentExecutionId(), $fields, $this->caller()));
            }

            if (! $this->isRunning() || $this->state !== self::RECORDING) {
                return;
            }
        }

        $caller = isset(self::TYPES_WITH_CALLER[$type]) ? $this->caller() : '';
        $line = self::line($type, $timestamp, $this->currentTraceId(), $this->currentExecutionId(), $fields, $caller);
        $this->keep($line, strlen($line));
    }

    /**
     * Keep a record until it is written, which is now when enough of them wait or the first has waited for long.
     *
     * This runs for most records of a request, so it calls nothing that the usual case does not need.
     *
     * @param  string|array{0: RecordEncoder, ...}  $record  A line, or what its encoder makes one of
     * @param  int  $bytes  The length of the line, or of all text that is in the array
     * @param  bool  $isTakenLate  Whether Laravel may report it once an execution is over
     */
    public function keep(string|array $record, int $bytes, bool $isTakenLate = false): void
    {
        if ($this->state !== self::RECORDING) {
            if ($isTakenLate && $this->isEnding()) {
                $this->writeLate(is_string($record) ? $record : $record[0]->line($record, $this->currentTraceId(), $this->currentExecutionId(), $this->caller()));
            }

            return;
        }

        if (is_string($record)) {
            $this->keepLine($record);
        } elseif ($bytes > self::MAX_WAITING_BYTES) {
            $record = $record[0]->line($record, $this->currentTraceId(), $this->currentExecutionId(), $this->caller());
            $bytes = strlen($record);
            $this->keepLine($record);
        } else {
            $this->waiting[] = $record;
            $bytes += self::LINE_BYTES;
        }

        $this->bytes += $bytes;
        $now = hrtime(true);

        if ($this->count++ === 0) {
            $this->waitingSince = $now;
        }

        if ($this->count >= self::MAX_RECORDS
            || $this->bytes >= self::MAX_BYTES
            || $now - $this->waitingSince > self::MAX_WAIT_NANOSECONDS) {
            $this->write(mayMeasure: $this->type !== self::REQUEST);
        }
    }

    /**
     * Encode what waits now, because something that this depends on is about to change.
     */
    public function encodeWaiting(): void
    {
        foreach ($this->waiting as $number => $record) {
            if (! is_string($record)) {
                $this->waiting[$number] = $this->encoded($record, $this->caller());
            }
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

            $this->endedFatally = true;
            gc_mem_caches();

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
        $this->requestName = '';
        $this->safeRequestName = '';
        $this->caller = '';
        $this->callerName = '';
        $this->ended = null;
        $this->traceId = '';
        $this->executionId = '';
        $this->isChosen = false;
        $this->waiting = [];
        $this->count = 0;
        $this->bytes = 0;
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

    private function currentTraceId(): string
    {
        return $this->traceId === '' ? $this->traceId = Uuid::uuid7()->toString() : $this->traceId;
    }

    private function currentExecutionId(): string
    {
        return $this->executionId === '' ? $this->executionId = Uuid::uuid7()->toString() : $this->executionId;
    }

    /**
     * What a line ends with to say which execution made it: its type and name, as the log lines have them, and the closing
     * brace. It is made once for each name, and not for every record.
     *
     * If that fails, the lines of this execution end without it. That is no reason to lose them.
     */
    private function caller(): string
    {
        if ($this->caller === '}') {
            return '}';
        }

        try {
            // A request has no name until its route is known.
            $name = $this->name();

            if ($this->caller === '' || $name !== $this->callerName) {
                $this->caller = ','.substr(self::encode(['execution_type' => $this->type, 'execution_name' => $this->safeName($name)]), 1);
                $this->callerName = $name;
            }
        } catch (Throwable $fault) {
            $this->caller = '}';
            $this->faults->report($fault);
        }

        return $this->caller;
    }

    /**
     * Write what Laravel reports once an execution is over: an exception, or a log line.
     */
    private function writeLate(string $line): void
    {
        $this->waiting = [$line];
        $this->write(mayMeasure: true);
    }

    /**
     * Lines that follow each other are one text, so that putting a chunk together takes no second copy of them. One text
     * is never more than fits into a chunk.
     */
    private function keepLine(string $line): void
    {
        $last = array_key_last($this->waiting);

        if ($last !== null && is_string($this->waiting[$last]) && strlen($this->waiting[$last]) < self::MAX_BYTES) {
            $this->waiting[$last] .= $line;
        } else {
            $this->waiting[] = $line;
        }
    }

    /**
     * Write what waits, as one chunk unless it is too large for that. Only the length of the lines themselves decides
     * this: a chunk is full at 1 MB, and the record that fills it is the last one in it.
     *
     * Each part is let go before it is written, so that a failure loses it but never repeats it. Until then its records
     * stay where they are: encoding them may be what uses up the memory, and they are then written after that error.
     *
     * @param  bool  $mayMeasure  Never before a response has been sent: counting a large spool takes long enough to notice
     */
    private function write(bool $mayMeasure): void
    {
        if ($this->waiting === []) {
            return;
        }

        if ($mayMeasure) {
            // A spool that cannot be measured may still take the records.
            $this->attempt($this->spool->measure(...));
        }

        $write = ++$this->writes;
        $maxBytes = $this->endedFatally ? self::MAX_BYTES_AFTER_FATAL_ERROR : self::MAX_BYTES;
        $first = (int) array_key_first($this->waiting);
        $last = (int) array_key_last($this->waiting);
        $lines = '';
        $caller = null;

        for ($number = $first; $number <= $last; $number++) {
            $record = $this->waiting[$number] ?? '';
            // Nothing in here changes what the execution is called.
            $text = is_string($record) ? $record : $this->encoded($record, $caller ??= $this->caller());

            // A signal may have come in between, and its handler has then written them all.
            if ($this->writes !== $write) {
                return;
            }

            // A text may be many lines, and then has a chunk of its own when it does not fit into this one.
            if (is_string($record) && $lines !== '' && strlen($lines) + strlen($text) > $maxBytes) {
                $this->letGo($first, $number - 1);
                $first = $number;
                $this->store($lines);
                $lines = '';

                if ($this->writes !== $write) {
                    return;
                }
            }

            $lines .= $text;

            if ($number < $last && strlen($lines) < $maxBytes) {
                continue;
            }

            $this->letGo($first, $number);
            $first = $number + 1;
            $part = $lines;
            $lines = '';
            $this->store($part);
        }

        if ($this->waiting === []) {
            // The numbers start again.
            $this->waiting = [];
        }

        $this->count = 0;
        $this->bytes = 0;
    }

    /**
     * Forget the records with these numbers. One by one, because a copy of the list would take memory.
     */
    private function letGo(int $first, int $last): void
    {
        for ($number = $first; $number <= $last; $number++) {
            unset($this->waiting[$number]);
        }
    }

    private function store(string $lines): void
    {
        if ($lines !== '') {
            $this->attempt(fn () => $this->spool->write($lines));
        }
    }

    /**
     * A record that cannot be encoded is no reason to lose the others.
     *
     * @param  array{0: RecordEncoder, ...}  $record
     */
    private function encoded(array $record, string $caller): string
    {
        try {
            return $record[0]->line($record, $this->currentTraceId(), $this->currentExecutionId(), $caller);
        } catch (Throwable $fault) {
            $this->faults->report($fault);

            return '';
        }
    }
}
