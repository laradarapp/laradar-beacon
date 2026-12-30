<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Route;
use Laradar\Beacon\FaultLog;
use NunoMaduro\Collision\Adapters\Laravel\ExceptionHandler as CollisionHandler;

it('records what a wrapped exception handler reports', function (array $line, string $type): void {
    $base = consoleApplication($this->directory);
    console($base, ['jobs:queue', 'refuses'], ['COLLISION' => '1', 'LARADAR_ENABLED' => 'false'])->run();

    $process = console($base, $line, ['COLLISION' => '1', 'SCHEDULE' => 'refuses'])->run();

    $exceptions = recordsOf($this->directory, 'exception');

    // The arrow is Collision's.
    expect(str_contains($process->output(), '➜'))->toBe($type === 'command')
        ->and($exceptions)->toHaveCount(1)
        ->and($exceptions[0])->toMatchArray(['class' => 'DomainException', 'message' => 'Out of stock', 'handled' => false])
        ->and(array_column(recordsOf($this->directory, $type), 'execution_id', 'outcome'))->toBe(['failed' => $exceptions[0]['execution_id']]);
})->with([
    'a command' => [['orders:refuse'], 'command'],
    'a job' => [['queue:work', '--stop-when-empty', '--tries=1'], 'job_attempt'],
    'a scheduled task' => [['schedule:run'], 'scheduled_task'],
]);

it('records a fatal error that a wrapped exception handler reports', function (array $line, array $types): void {
    $base = consoleApplication($this->directory);
    console($base, ['jobs:queue', 'exhausts'], ['COLLISION' => '1', 'LARADAR_ENABLED' => 'false'])->run();

    console($base, $line, ['COLLISION' => '1'])->run();

    expect(array_values(array_diff(array_column(records($this->directory), 'type'), ['cache_event'])))->toBe($types)
        ->and(recordsOf($this->directory, 'exception')[0]['handled'])->toBeFalse()
        ->and(array_unique(array_column(records($this->directory), 'execution_id')))->toHaveCount(1);
})->with([
    'in a command' => [['orders:exhaust'], ['query', 'exception', 'log', 'command']],
    'in a job' => [['queue:work', '--stop-when-empty', '--tries=1'], ['query', 'exception', 'log', 'job_attempt']],
]);

it('notes a fatal error through a wrapped exception handler', function (): void {
    // A warning that is silenced while the error is reported hides it from error_get_last().
    $base = consoleApplication($this->directory);

    console($base, ['orders:exhaust'], ['COLLISION' => '1', 'WARN_WHEN_REPORTING' => '1'])->run();

    expect(recordsOf($this->directory, 'command'))->toHaveCount(1);
});

it('says so once when the exception handler cannot tell what it reports', function (): void {
    $this->app->instance(ExceptionHandler::class, new class implements ExceptionHandler
    {
        public function report(Throwable $e): void {}

        public function shouldReport(Throwable $e): bool
        {
            return true;
        }

        public function render($request, Throwable $e): never
        {
            throw $e;
        }

        public function renderForConsole($output, Throwable $e): void {}
    });
    $this->enableBeacon();
    app(ExceptionHandler::class);
    app(ExceptionHandler::class);

    expect($this->logLines())->toHaveCount(1)
        ->and($this->logLines()[0])->toContain(FaultLog::PREFIX.'The exception handler of the application does not say what it reports.');
});

it('records each report of an exception', function (): void {
    $this->enableBeacon();
    Route::get('/orders', function (): void {
        $exception = new DomainException('Out of stock');
        report($exception);
        report($exception);
    });

    $this->get('/orders')->assertOk();

    expect(recordsOf($this->directory, 'exception'))->toHaveCount(2);
});

it('listens to every handler, as Octane may make one for each request', function (): void {
    $this->enableBeacon();
    Route::get('/orders', fn () => throw new DomainException('Out of stock'));

    $this->get('/orders')->assertStatus(500);
    $this->app->forgetInstance(ExceptionHandler::class);
    $this->get('/orders')->assertStatus(500);

    expect(recordsOf($this->directory, 'exception'))->toHaveCount(2);
});

it('records an exception once when its handler is wrapped after it was asked', function (): void {
    $this->enableBeacon();
    $handler = app(ExceptionHandler::class);
    $this->app->singleton(ExceptionHandler::class, fn (): CollisionHandler => new CollisionHandler($this->app, $handler));
    Route::get('/orders', fn () => throw new DomainException('Out of stock'));

    $this->get('/orders')->assertStatus(500);

    expect(recordsOf($this->directory, 'exception'))->toHaveCount(1);
});
