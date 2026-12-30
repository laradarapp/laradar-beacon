<?php

declare(strict_types=1);

use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Console\QueuedCommand;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\RedisQueue;
use Illuminate\Queue\SqsQueue;
use Illuminate\Support\Facades\Queue;
use Laradar\Beacon\JobName;

it('names a job by its class', function (array $payload, string $name): void {
    expect(JobName::of($payload))->toBe($name);
})->with([
    'an object' => [['displayName' => 'marker', 'job' => 'Illuminate\Queue\CallQueuedHandler@call', 'data' => ['commandName' => 'App\Jobs\ChargeCustomer']], 'App\Jobs\ChargeCustomer'],
    'a class and method' => [['displayName' => 'marker', 'job' => 'App\Jobs\Charge@handle', 'data' => ['marker']], 'App\Jobs\Charge'],
    'a class with data that is no list' => [['job' => 'App\Jobs\Charge', 'data' => 'marker'], 'App\Jobs\Charge'],
    'an anonymous class' => [['job' => 'x', 'data' => ['commandName' => "App\Jobs\Job@anonymous\0/home/marker/x.php:3$0"]], 'App\Jobs\Job@anonymous'],
    'a listener' => [wrapped(CallQueuedListener::class, 'App\Listeners\SendReceipt'), 'App\Listeners\SendReceipt'],
    'a mailable' => [wrapped(SendQueuedMailable::class, 'App\Mail\ReceiptMail'), 'App\Mail\ReceiptMail'],
    'a notification' => [wrapped(SendQueuedNotifications::class, 'App\Notifications\PaymentReceived'), 'App\Notifications\PaymentReceived'],
    'a broadcast' => [wrapped(BroadcastEvent::class, 'App\Events\OrderPlaced'), 'App\Events\OrderPlaced'],
    'a closure' => [wrapped(CallQueuedClosure::class, 'Closure (OrderController.php:12)'), 'Closure (OrderController.php:12)'],
    'a closure with a name' => [wrapped(CallQueuedClosure::class, 'marker - Closure (OrderController.php:12)'), 'Closure (OrderController.php:12)'],
    'a closure of a cached route' => [wrapped(CallQueuedClosure::class, "Closure (marker'; }:3)"), 'Closure'],
    'a command' => [wrapped(QueuedCommand::class, 'orders:export marker --token=marker'), 'orders:export'],
    'a command by its class' => [wrapped(QueuedCommand::class, 'App\Console\Commands\Export'), 'artisan'],
    'no command' => [wrapped(QueuedCommand::class, '--token=marker'), 'artisan'],
    'nothing' => [[], ''],
]);

it('gives a queue one name, whoever asks', function (string $connection, mixed $queued, string $attempted, string $name): void {
    config(['queue.connections' => [
        'database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default'],
        ...array_map(fn (): array => ['driver' => 'made'], ['redis' => 1, 'sqs' => 1, 'suffixed' => 1]),
        'sync' => ['driver' => 'sync'],
    ]]);
    Queue::addConnector('made', fn () => new class implements ConnectorInterface
    {
        public function connect(array $config): QueueContract
        {
            return new RedisQueue(app('redis'), 'default');
        }
    });
    Queue::forward('old', 'new');

    if (in_array($connection, ['sqs', 'suffixed'], true)) {
        // Amazon's package is not installed, and is not needed for the names.
        $queue = (new ReflectionClass(SqsQueue::class))->newInstanceWithoutConstructor();
        (function () use ($connection): void {
            $this->default = 'default';
            $this->prefix = 'https://sqs.eu-west-1.amazonaws.com/123456789012';
            $this->suffix = $connection === 'suffixed' ? '-production' : '';
        })->call($queue);
        Queue::extend('made', fn () => new readonly class($queue) implements ConnectorInterface
        {
            public function __construct(private QueueContract $queue) {}

            public function connect(array $config): QueueContract
            {
                return $this->queue;
            }
        });
    }

    expect(JobName::queue($connection, $queued))->toBe($name)
        ->and(JobName::queue($connection, $attempted))->toBe($name);
})->with([
    'the default queue' => ['database', null, 'default', 'default'],
    'a named queue' => ['database', 'payments', 'payments', 'payments'],
    'a forwarded queue' => ['database', 'old', 'new', 'new'],
    'redis' => ['redis', null, 'default', 'default'],
    'sqs' => ['sqs', null, 'https://sqs.eu-west-1.amazonaws.com/123456789012/default', 'default'],
    'sqs by its address' => ['sqs', 'https://sqs.eu-west-1.amazonaws.com/123456789012/payments', 'https://sqs.eu-west-1.amazonaws.com/123456789012/payments', 'payments'],
    'sqs with a suffix' => ['suffixed', 'payments', 'https://sqs.eu-west-1.amazonaws.com/123456789012/payments-production', 'payments-production'],
    'sqs with a suffix, in order' => ['suffixed', 'payments.fifo', 'https://sqs.eu-west-1.amazonaws.com/123456789012/payments-production.fifo', 'payments-production.fifo'],
    'sync' => ['sync', 'sync', 'sync', 'sync'],
]);

/**
 * The payload of one of Laravel's own jobs.
 *
 * @return array<string, mixed>
 */
function wrapped(string $class, string $displayName): array
{
    return ['displayName' => $displayName, 'job' => 'Illuminate\Queue\CallQueuedHandler@call', 'data' => ['commandName' => $class]];
}
