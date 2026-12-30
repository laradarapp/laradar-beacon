<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Throwable;
use WeakMap;

use function intdiv;
use function is_object;

/**
 * Records every message that was sent, by the class that made it.
 */
final readonly class MailRecorder
{
    private const int MAX_CLASS_BYTES = 512;

    /** @var WeakMap<object, int> When the sending of each message started, on the clock that is never set */
    private WeakMap $started;

    public function __construct(
        private Recorder $recorder,
        private FaultLog $faults,
    ) {
        $this->started = new WeakMap;
    }

    /**
     * This returns nothing, because an answer would decide for the application whether the message is sent.
     */
    public function messageSending(MessageSending $event): void
    {
        try {
            $message = $event->data['message'] ?? null;

            if (is_object($message) && $this->recorder->isRecording()) {
                $this->started[$message] = (int) hrtime(true);
            }
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    public function messageSent(MessageSent $event): void
    {
        try {
            $message = $event->data['message'] ?? null;

            if (! is_object($message) || ! isset($this->started[$message])) {
                return;
            }

            $duration = intdiv(hrtime(true) - $this->started[$message], 1000);
            unset($this->started[$message]);

            $this->recorder->add('mail', Recorder::now() - $duration, [
                'duration' => $duration,
                'class' => Text::className(
                    $event->data['__laravel_mailable'] ?? $event->data['__laravel_notification'] ?? null,
                    self::MAX_CLASS_BYTES,
                ),
            ]);
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }
}
