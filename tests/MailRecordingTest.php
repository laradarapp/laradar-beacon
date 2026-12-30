<?php

declare(strict_types=1);

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as Notifications;
use Illuminate\Support\Facades\Route;
use Laradar\Beacon\Tests\Fakes;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

final class ReceiptMail extends Mailable
{
    public function build(): self
    {
        return $this->subject('marker subject')->html('<p>marker body</p>')->attachData('marker attachment', 'marker.txt');
    }
}

final class ReceiptNotification extends Notification
{
    /**
     * @return list<string>
     */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        return (new MailMessage)->subject('marker subject')->line('marker body');
    }
}

/** Takes a quarter of a second, and fails when it is told to. */
final class SlowTransport extends AbstractTransport
{
    public static bool $isBroken = false;

    public function __toString(): string
    {
        return 'slow';
    }

    protected function doSend(SentMessage $message): void
    {
        Fakes::$elapsed += 250_000_000;

        if (self::$isBroken) {
            throw new DomainException('Refused');
        }
    }
}

beforeEach(function (): void {
    SlowTransport::$isBroken = false;
    $this->enableBeacon();
    Mail::extend('slow', fn (): SlowTransport => new SlowTransport);
    config(['mail.default' => 'slow', 'mail.mailers.slow' => ['transport' => 'slow'], 'mail.from' => ['address' => 'marker@example.com', 'name' => 'marker']]);
});

it('records each message by the class that made it', function (): void {
    Route::get('/orders', function (): void {
        Mail::to('marker@example.org')->send(new ReceiptMail);
        Notifications::route('mail', 'marker@example.org')->notify(new ReceiptNotification);
        Mail::raw('marker body', fn ($message) => $message->to('marker@example.org')->subject('marker subject'));
        Mail::to('marker@example.org')->send(new class extends Mailable
        {
            public function build(): self
            {
                return $this->html('marker body');
            }
        });
    });

    $this->get('/orders')->assertOk();

    $mail = recordsOf($this->directory, 'mail');

    expect(array_column($mail, 'class'))->toBe(['ReceiptMail', 'ReceiptNotification', '', Mailable::class.'@anonymous'])
        ->and(array_map(gettype(...), $mail[0]))->toBe(specifiedTypes('mail'))
        ->and($mail[0]['duration'])->toBeGreaterThanOrEqual(250_000)->toBeLessThan(2_000_000)
        ->and($mail[0]['timestamp'])->toBeLessThan((int) (microtime(true) * 1_000_000) - 250_000)
        ->and($mail[0]['execution_id'])->toBe(recordsOf($this->directory, 'request')[0]['execution_id'])
        ->and(spoolBytes($this->directory))->not->toContain('marker');
});

it('records nothing of a message that was not sent', function (): void {
    Route::get('/orders', function (): void {
        $isCancelled = true;
        Event::listen(MessageSending::class, function () use (&$isCancelled): ?bool {
            return $isCancelled ? false : null;
        });

        Mail::to('marker@example.org')->send(new ReceiptMail);
        $isCancelled = false;

        SlowTransport::$isBroken = true;
        rescue(fn () => Mail::to('marker@example.org')->send(new ReceiptMail), report: false);
        SlowTransport::$isBroken = false;

        Fakes::$elapsed += 3_000_000_000;
        Mail::to('marker@example.org')->send(new ReceiptMail);
    });

    $this->get('/orders')->assertOk();

    $mail = recordsOf($this->directory, 'mail');

    expect($mail)->toHaveCount(1)
        // Not from the start of those before it.
        ->and($mail[0]['duration'])->toBeLessThan(2_000_000);
});

it('records nothing of a message whose start it did not see', function (): void {
    // As when an earlier listener answers, after which Laravel asks no others.
    Route::get('/orders', function (): void {
        $sent = Mail::raw('A message.', fn ($message) => $message->to('zoe@example.com'));

        event(new MessageSent($sent, ['message' => new stdClass]));
    });

    $this->get('/orders')->assertOk();

    expect(recordsOf($this->directory, 'mail'))->toHaveCount(1)
        ->and($this->logLines())->toBe([]);
});

it('records no mail when that is ignored', function (): void {
    $this->restartBeacon(['ignore' => 'mail']);
    config(['mail.default' => 'array']);
    Route::get('/orders', fn () => Mail::to('marker@example.org')->send(new ReceiptMail) ? 'sent' : 'not sent');

    $this->get('/orders')->assertOk()->assertSee('sent');

    expect(array_column(records($this->directory), 'type'))->toBe(['request']);
});
