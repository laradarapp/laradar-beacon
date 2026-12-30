<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Throwable;

use function array_slice;
use function in_array;
use function is_array;
use function is_string;
use function str_starts_with;
use function strlen;

/**
 * Records the log lines of the application, from a minimum level on, with their context.
 */
final readonly class LogRecorder
{
    private const array LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    private const int MAX_LEVEL_BYTES = 64;

    private const int MAX_MESSAGE_BYTES = 8192;

    private const int MAX_CONTEXT_BYTES = 65_536;

    private const int MAX_NAME_BYTES = 2100;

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
    ) {
        $minimum = is_string($minimumLevel) ? array_search(strtolower(trim($minimumLevel)), self::LEVELS, true) : false;

        $this->skippedLevels = array_slice(self::LEVELS, 0, (int) $minimum);
    }

    public function messageLogged(MessageLogged $event): void
    {
        try {
            $message = (string) $event->message;

            if (in_array($event->level, $this->skippedLevels, true)
                || ! $this->recorder->isRecording()
                || str_starts_with($message, FaultLog::PREFIX)) {
                return;
            }

            $error = $this->queryError($event->context);

            $this->recorder->add('log', Recorder::now(), [
                'level' => Text::clean((string) $event->level, self::MAX_LEVEL_BYTES),
                'message' => $error instanceof QueryException
                    ? Text::message($error, self::MAX_MESSAGE_BYTES)
                    : Text::clean($message, self::MAX_MESSAGE_BYTES),
                'context' => $this->context($event->context),
                'execution_type' => 'request',
                'execution_name' => Text::clean($this->recorder->requestName(), self::MAX_NAME_BYTES),
            ]);
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    /**
     * The context as the format wants it: always an object, and replaced whole when it is too large.
     *
     * @param  array<mixed>  $context
     */
    private function context(array $context): object
    {
        if ($context === []) {
            return (object) [];
        }

        $redacted = (object) $this->redactor->redact($context);
        $bytes = strlen(Recorder::encode($redacted));

        return $bytes > self::MAX_CONTEXT_BYTES
            ? (object) ['_laradar' => 'context too large', 'bytes' => $bytes]
            : $redacted;
    }

    /**
     * The first query error in the context, at any depth that is recorded. The message of the line is then likely
     * to repeat it.
     *
     * @param  array<mixed>  $context
     */
    private function queryError(array $context, int $depth = 1): ?QueryException
    {
        foreach ($context as $value) {
            $error = match (true) {
                $value instanceof Throwable => Text::queryError($value),
                is_array($value) && $depth < Redactor::MAX_DEPTH => $this->queryError($value, $depth + 1),
                default => null,
            };

            if ($error instanceof QueryException) {
                return $error;
            }
        }

        return null;
    }
}
