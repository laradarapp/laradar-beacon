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

            $timestamp = Recorder::now();
            $fields = [
                'level' => Text::identifier((string) $event->level, self::MAX_LEVEL_BYTES),
                'message' => $error instanceof QueryException
                    ? Text::message($error, self::MAX_MESSAGE_BYTES)
                    : Text::clean($message, self::MAX_MESSAGE_BYTES),
                'context' => (object) $this->redactor->redact($event->context),
                'execution_type' => 'request',
                'execution_name' => $this->recorder->requestName(),
            ];
            $bytes = $this->redactor->bytes();
            $encoded = $bytes > Redactor::MAX_BYTES ? '' : Recorder::encode($fields);

            // The context is measured by itself only when the whole is too large for it.
            if (strlen($encoded) > Redactor::MAX_BYTES) {
                $bytes = strlen(Recorder::encode($fields['context']));
            }

            if ($bytes > Redactor::MAX_BYTES) {
                $encoded = Recorder::encode([...$fields, 'context' => ['_laradar' => 'context too large', 'bytes' => $bytes]]);
            }

            $this->recorder->add('log', $timestamp, $encoded);
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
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
