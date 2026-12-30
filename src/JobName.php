<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Console\QueuedCommand;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\Queue;

use function in_array;
use function is_array;
use function is_callable;
use function is_string;
use function preg_match;
use function str_contains;
use function strcspn;
use function strrchr;
use function substr;

/**
 * What a job and its queue are called. Those who queue a job and those who run it know both by different names,
 * and get the same ones here.
 */
final readonly class JobName
{
    private const int MAX_CLASS_BYTES = 512;

    private const int MAX_QUEUE_BYTES = 255;

    /**
     * Laravel's own jobs around something of the application, whose class is then the payload's display name.
     */
    private const array WRAPPERS = [
        CallQueuedListener::class, SendQueuedMailable::class, SendQueuedNotifications::class, BroadcastEvent::class,
        CallQueuedClosure::class, QueuedCommand::class,
    ];

    /**
     * The class of the job in a payload.
     *
     * The display name of any other job may be the application's own text, so it is not used.
     *
     * @param  array<mixed>  $payload
     */
    public static function of(array $payload): string
    {
        $data = $payload['data'] ?? null;
        $class = is_array($data) ? $data['commandName'] ?? null : null;

        if (! is_string($class)) {
            // A job that is not an object is a class and the method to call.
            $class = self::before('@', self::text($payload['job'] ?? null));
        }

        if (in_array($class, self::WRAPPERS, true)) {
            $displayName = self::text($payload['displayName'] ?? null);

            $class = match ($class) {
                CallQueuedClosure::class => self::closure($displayName),
                QueuedCommand::class => CommandName::inLine($displayName),
                default => $displayName === '' ? $class : $displayName,
            };
        }

        // The name of an anonymous class goes on with its file.
        return Text::identifier(self::before("\0", $class), self::MAX_CLASS_BYTES);
    }

    /**
     * The queue by its short name.
     *
     * @param  mixed  $queue  Null for the default queue, and an address on SQS
     */
    public static function queue(string $connection, mixed $queue): string
    {
        $manager = Queue::connection($connection);

        // Knows the default queue, queues forwarded to another and the suffix of SQS. The sync queue has none of that.
        $name = self::text(is_callable([$manager, 'getQueue']) ? $manager->getQueue($queue) : $queue);

        if (str_contains($name, '://')) {
            $name = substr((string) strrchr($name, '/'), 1);
        } elseif (str_starts_with($name, 'queues:')) {
            $name = substr($name, 7);
        }

        return Text::identifier($name, self::MAX_QUEUE_BYTES);
    }

    /**
     * Without the name that the application may have given it. The file of a closure from a cached route is its source code.
     */
    private static function closure(string $displayName): string
    {
        return preg_match('/Closure \([\w.\-]+\.php:\d+\)\z/', $displayName, $closure) === 1 ? $closure[0] : 'Closure';
    }

    private static function before(string $end, string $text): string
    {
        return substr($text, 0, strcspn($text, $end));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
