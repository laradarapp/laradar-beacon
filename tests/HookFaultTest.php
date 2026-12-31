<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Mail\Message;
use Illuminate\Mail\SentMessage;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule;
use Laradar\Beacon\FaultLog;
use Laradar\Beacon\Tests\Fakes;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

it('leaves the application alone when a hook fails', function (Closure $action): void {
    $outcome = function () use ($action): array {
        useDatabase();
        config(['cache.default' => 'array']);
        Http::fake(['*' => Http::failedConnection()]);
        Route::get('/action', fn () => $action() ?? 'done');

        @unlink("{$this->directory}/laravel.log");
        $response = $this->get('/action');

        return [
            $response->getStatusCode(),
            $response->getContent(),
            // Without the time and the trace, and without what the package says about itself.
            array_map(fn (string $line): string => substr($line, 22), array_values(preg_grep(
                '/^\[(?!.*'.preg_quote(FaultLog::PREFIX, '/').')/',
                $this->logLines(),
            ))),
        ];
    };

    $without = $outcome();

    $this->refreshApplication();
    $this->enableBeacon();
    Fakes::$clock = fn () => throw new LogicException('The clock is broken.');
    $with = $outcome();

    expect(preg_grep('/'.preg_quote(FaultLog::PREFIX, '/').'LogicException/', $this->logLines()))->toHaveCount(1)
        ->and($with)->toBe($without)
        // What did not fail is still recorded.
        ->and(array_column(recordsOf($this->directory, 'request'), 'path'))->toBe(['/action']);
})->with([
    'query' => [fn () => DB::select('select 1 as "a"')],
    'outgoing request' => [fn () => rescue(fn () => Http::get('https://example.com/'), fn (Throwable $exception) => $exception::class, report: false)],
    'unhandled exception' => [fn () => throw new DomainException('Out of stock')],
    'handled exception' => [fn () => report(new DomainException('Out of stock'))],
    'cache event' => [fn () => Cache::get('products', 'none')],
    'log' => [fn () => Log::warning('A line.')],
    'mail' => [function (): string {
        config(['mail.default' => 'array']);

        return Mail::raw('A message.', fn (Message $message) => $message->to('zoe@example.com')) instanceof SentMessage ? 'sent' : 'not sent';
    }],
    'notification' => [function (): string {
        config(['mail.default' => 'array']);
        $sent = '';
        Event::listen(NotificationSent::class, function (NotificationSent $event) use (&$sent): void {
            $sent = $event->channel;
        });
        Notification::route('mail', 'zoe@example.com')->notifyNow(new class extends BaseNotification
        {
            public function via(): string
            {
                return 'mail';
            }

            public function toMail(): MailMessage
            {
                return (new MailMessage)->line('A message.');
            }
        });

        return $sent;
    }],
]);

it('leaves work outside a request alone when a hook fails', function (Closure $work): void {
    // A fault is logged once a minute, so the minute must not change in between.
    Fakes::$time = time();

    $outcome = function (?Closure $clock = null) use ($work): mixed {
        useDatabaseQueue();
        $kernel = useConsoleKernel();
        Fakes::$clock = $clock;

        return $work($kernel);
    };

    $without = $outcome();

    $this->refreshApplication();
    $this->enableBeacon();

    expect($outcome(fn () => throw new LogicException('The clock is broken.')))->toBe($without)
        ->and(preg_grep('/'.preg_quote(FaultLog::PREFIX, '/').'LogicException/', $this->logLines()))->toHaveCount(1);
})->with([
    'command' => [function (ConsoleKernel $kernel): array {
        Artisan::command('orders:export', fn () => $this->info('Exported') ?? 3);

        return [$kernel->handle(new StringInput('orders:export'), $output = new BufferedOutput), $output->fetch()];
    }],
    'job' => [function (): array {
        Queue::push(fn () => throw new DomainException('Out of stock'));
        app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0, maxTries: 1));

        return [DB::table('jobs')->count(), DB::table('failed_jobs')->count()];
    }],
    'scheduled task' => [function (ConsoleKernel $kernel): array {
        config(['cache.default' => 'array']);
        $ran = [];

        foreach (['first', 'second'] as $name) {
            Schedule::call(function () use (&$ran, $name): void {
                $ran[] = $name;

                throw new DomainException('Out of stock');
            })->everyMinute()->name($name);
        }

        return [$kernel->handle(new StringInput('schedule:run'), new BufferedOutput), $ran];
    }],
]);

it('leaves the application alone when the user cannot be read', function (Closure $user, array $types): void {
    $this->enableBeacon();
    Route::get('/hello', function () use ($user): string {
        Auth::setUser($user());

        return 'hello';
    });

    $this->get('/hello')->assertOk()->assertSee('hello');

    expect(array_column(records($this->directory), 'type'))->toBe($types)
        ->and($this->logLines())->toHaveCount(1)
        ->and($this->logLines()[0])->toContain(FaultLog::PREFIX.'LogicException');
})->with([
    'the name' => [fn () => new class(['id' => 1]) extends GenericUser
    {
        public function __isset($key): bool
        {
            throw new LogicException;
        }
    }, ['request']],
    'the id' => [fn () => new class([]) extends GenericUser
    {
        public function getAuthIdentifier(): never
        {
            throw new LogicException;
        }
    }, ['request']],
]);

it('leaves the output alone when the shutdown function fails', function (): void {
    $without = endFatally($this->directory, '/declared-twice/7', enabled: false, environment: ['BREAK_CLOCK' => '1']);
    $with = endFatally($this->directory, '/declared-twice/7', environment: ['BREAK_CLOCK' => '1']);
    $log = file_get_contents("{$this->directory}/application/storage/logs/laravel.log");
    rename("{$this->directory}/application/storage/laradar", "{$this->directory}/spool");
    array_map(rmdir(...), $this->faultMarkers("{$this->directory}/application/storage/laradar"));

    expect($with)->toContain('Server Error')->toBe($without)
        ->and($log)->toContain(FaultLog::PREFIX.'LogicException')
        ->and(array_column(records($this->directory), 'type'))->toBe(['query', 'exception', 'log']);
});
