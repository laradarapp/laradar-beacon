<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Log\Events\MessageLogged;
use Throwable;

use function array_slice;
use function in_array;
use function is_array;
use function is_string;
use function str_starts_with;
use function strlen;
use function strtolower;

/**
 * Records the log lines of the application, from a minimum level on, with their context.
 */
final readonly class LogRecorder implements RecordEncoder
{
    private const array LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    private const int MAX_LEVEL_BYTES = 64;

    private const int MAX_MESSAGE_BYTES = 8192;

    /** So many values of a context are searched for an exception whose message is rebuilt. */
    private const int MAX_SEARCHED = 10_000;

    /** @var list<string> */
    private array $skippedLevels;

    /**
     * @param  mixed  $minimumLevel  Anything but the name of a level means the lowest one
     */
    public function __construct(
        private Recorder $recorder,
        private FaultLog $faults,
        private Redactor $redactor,
        mixed $minimumLevel,
        private bool $isIgnored = false,
    ) {
        $minimum = is_string($minimumLevel) ? array_search(strtolower(trim($minimumLevel)), self::LEVELS, true) : false;

        $this->skippedLevels = array_slice(self::LEVELS, 0, (int) $minimum);
    }

    public function messageLogged(MessageLogged $event): void
    {
        if (! $this->isIgnored) {
            $this->record($event);
        }

        try {
            // Whatever comes next belongs to something else, such as the condition of the next scheduled task.
            if ($this->recorder->state !== Recorder::RECORDING
                && $this->recorder->isEnding()
                && ExceptionRecorder::isLastLine()) {
                $this->recorder->closeEnded();
            }
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    public function line(array $record, string $traceId, string $executionId, string $caller): string
    {
        // The caller is among the fields of a log line, with the name that the execution had then.
        // Without a number of bytes, the message and the context are as the application gave them.
        [, $time, $level, $message, $context, $bytes, $name] = $record;

        if ($bytes === null) {
            $message = Text::clean($message, self::MAX_MESSAGE_BYTES);
            $context = $this->redactor->redact($context);
            $bytes = $this->redactor->bytes();
        }

        $fields = [
            'level' => Text::identifier($level, self::MAX_LEVEL_BYTES),
            'message' => $message,
            'context' => (object) $context,
            'execution_type' => $this->recorder->type(),
            'execution_name' => $this->recorder->safeName($name),
        ];
        $encoded = $bytes > Redactor::MAX_BYTES ? '' : Recorder::encode($fields);

        // The context is measured by itself only when the whole is too large for it.
        if (strlen($encoded) > Redactor::MAX_BYTES) {
            $bytes = strlen(Recorder::encode($fields['context']));
        }

        if ($bytes > Redactor::MAX_BYTES) {
            $encoded = Recorder::encode([...$fields, 'context' => ['_laradar' => 'context too large', 'bytes' => $bytes]]);
        }

        return Recorder::line('log', Recorder::microseconds($time), $traceId, $executionId, $encoded);
    }

    private function record(MessageLogged $event): void
    {
        try {
            $message = (string) $event->message;

            if ($this->skippedLevels !== [] && in_array(strtolower((string) $event->level), $this->skippedLevels, true)
                || $this->recorder->state !== Recorder::RECORDING && ! $this->recorder->isRecording()
                || str_starts_with($message, FaultLog::PREFIX)) {
                return;
            }

            $time = microtime(true);
            $name = $this->recorder->name();
            $bytes = 0;
            $context = Text::renamesJobs() ? null : $this->redactor->copyPlain($event->context, bytes: $bytes);

            if ($context !== null) {
                // Whatever is secret is removed when the line is made.
                $this->recorder->keep(
                    [$this, $time, (string) $event->level, $message, $context, null, $name],
                    strlen($message) + $bytes + strlen($name),
                    isTakenLate: true,
                );

                return;
            }

            $context = $this->redactor->redact($event->context);
            $bytes = $this->redactor->bytes();

            if ($bytes > Redactor::MAX_BYTES) {
                // Only its size is recorded, and the search for an exception takes memory too.
                $context = [];
            }

            $error = $this->redactor->mayHoldException() ? $this->errorToRebuild($event->context) : null;
            $message = $error instanceof Throwable
                ? Text::message($error, self::MAX_MESSAGE_BYTES)
                : Text::clean($message, self::MAX_MESSAGE_BYTES);

            $this->recorder->keep(
                [$this, $time, (string) $event->level, $message, $context, $bytes, $name],
                strlen($message) + $bytes + strlen($name),
                isTakenLate: true,
            );
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    /**
     * The exception in the context whose message is rebuilt and that is nearest to the top, at any depth that is
     * recorded. The message of the line is then likely to repeat it.
     *
     * Searched level by level, so that rows logged together with an error do not hide it. The message of a line with
     * more values than the limit still loses whatever a database said, as all text does.
     *
     * @param  array<mixed>  $context
     */
    private function errorToRebuild(array $context): ?Throwable
    {
        $searched = 0;
        $level = [$context];

        for ($depth = 1; $depth <= Redactor::MAX_DEPTH && $level !== []; $depth++) {
            $next = [];

            foreach ($level as $values) {
                foreach ($values as $value) {
                    if (++$searched > self::MAX_SEARCHED) {
                        return null;
                    }

                    if (is_array($value)) {
                        $next[] = $value;
                    } elseif ($value instanceof Throwable && ($error = Text::causeToRebuild($value)) instanceof Throwable) {
                        return $error;
                    }
                }
            }

            $level = $next;
        }

        return null;
    }
}
