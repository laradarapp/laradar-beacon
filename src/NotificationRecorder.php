<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Throwable;
use WeakMap;

use function intdiv;

/**
 * Records every notification that was sent, once for each channel.
 */
final readonly class NotificationRecorder
{
    private const int MAX_CLASS_BYTES = 512;

    private const int MAX_CHANNEL_BYTES = 255;

    /** @var WeakMap<object, int> When the sending of each notification started. Laravel sends a copy for each channel */
    private WeakMap $started;

    public function __construct(
        private Recorder $recorder,
        private FaultLog $faults,
    ) {
        $this->started = new WeakMap;
    }

    /**
     * This returns nothing, because an answer would decide for the application whether the notification is sent.
     */
    public function notificationSending(NotificationSending $event): void
    {
        try {
            if ($this->recorder->isRecording()) {
                $this->started[$event->notification] = (int) hrtime(true);
            }
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    /**
     * A channel can announce a failure without throwing, and Laravel then still announces that it was sent.
     */
    public function notificationFailed(NotificationFailed $event): void
    {
        try {
            unset($this->started[$event->notification]);
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    public function notificationSent(NotificationSent $event): void
    {
        try {
            $notification = $event->notification;

            if (! isset($this->started[$notification])) {
                return;
            }

            $duration = intdiv(hrtime(true) - $this->started[$notification], 1000);
            unset($this->started[$notification]);

            $this->recorder->add('notification', Recorder::now() - $duration, [
                'duration' => $duration,
                'class' => Text::className($notification::class, self::MAX_CLASS_BYTES),
                'channel' => Text::identifier($event->channel, self::MAX_CHANNEL_BYTES),
            ]);
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }
}
