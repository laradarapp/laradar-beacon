<?php

declare(strict_types=1);

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification as Notifications;
use Illuminate\Support\Facades\Route;
use Laradar\Beacon\Tests\Fakes;

final class PaymentReceived extends Notification
{
    /** What the custom channel does with it, by its name. */
    public function __construct(private readonly array $channels, public readonly string $does = 'send') {}

    /**
     * @return list<string>
     */
    public function via(): array
    {
        return $this->channels;
    }

    public function shouldSend(): bool
    {
        return $this->does !== 'skip';
    }

    public function toMail(): MailMessage
    {
        return (new MailMessage)->subject('marker subject')->line('marker body');
    }
}

final class PagerChannel
{
    public function send(AnonymousNotifiable $notifiable, PaymentReceived $notification): void
    {
        Fakes::$elapsed += 250_000_000;

        match ($notification->does) {
            'throw' => throw new DomainException('Refused'),
            // As channels do that hand the failure to the application.
            'announce a failure' => event(new NotificationFailed($notifiable, $notification, self::class)),
            default => null,
        };
    }
}

beforeEach(function (): void {
    $this->enableBeacon();
    config(['mail.default' => 'array']);
});

it('records a notification once for each channel', function (): void {
    Route::get('/orders', fn () => Notifications::route('mail', 'marker@example.org')
        ->notify(new PaymentReceived(['mail', PagerChannel::class])));

    $this->get('/orders')->assertOk();

    $sent = recordsOf($this->directory, 'notification');

    expect(array_map(fn (array $record): array => [$record['class'], $record['channel']], $sent))
        ->toBe([['PaymentReceived', 'mail'], ['PaymentReceived', 'PagerChannel']])
        ->and(array_map(gettype(...), $sent[0]))->toBe(specifiedTypes('notification'))
        ->and($sent[1]['duration'])->toBeGreaterThanOrEqual(250_000)->toBeLessThan(2_000_000)
        ->and(array_column(recordsOf($this->directory, 'mail'), 'class'))->toBe(['PaymentReceived'])
        ->and(spoolBytes($this->directory))->not->toContain('marker');
});

it('records nothing of a notification that was not sent', function (string $does): void {
    Route::get('/orders', function () use ($does): void {
        if ($does === 'cancel') {
            Event::listen(NotificationSending::class, fn (): bool => false);
        }

        rescue(fn () => Notifications::route('pager', 'marker')->notify(new PaymentReceived([PagerChannel::class], $does)), report: false);
    });

    $this->get('/orders')->assertOk();

    expect(array_column(records($this->directory), 'type'))->toBe(['request']);
})->with(['skip', 'cancel', 'throw', 'announce a failure']);

it('records no notification when that is ignored, and still its mail', function (): void {
    $this->restartBeacon(['ignore' => 'notification']);
    config(['mail.default' => 'array']);
    Route::get('/orders', fn () => Notifications::route('mail', 'marker@example.org')->notify(new PaymentReceived(['mail'])));

    $this->get('/orders')->assertOk();

    expect(array_column(records($this->directory), 'type'))->toBe(['mail', 'request']);
});
