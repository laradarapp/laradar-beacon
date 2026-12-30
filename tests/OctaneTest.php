<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Laradar\Beacon\LogRecorder;
use Laravel\Octane\Events\RequestReceived;

beforeEach(function (): void {
    useDatabase();
    $this->enableBeacon();
    Http::fake();
    $this->app->make('log');
    $this->app->make(Kernel::class);

    Route::get('/as/{user}', function (string $user): string {
        Auth::setUser((new User)->forceFill(['id' => $user, 'name' => "name of {$user}"]));
        DB::select("select '{$user}'");
        Http::get("https://{$user}.example.com/");
        Log::info("log of {$user}");

        return $user;
    });
    Route::get('/guest', fn () => DB::select("select 'guest'") ? 'guest' : '');
    Route::get('/log', fn () => Log::info('A line.') ?? 'log');
});

it('shares nothing between the requests of one process', function (): void {
    handleUnderOctane($this->app, '/as/alice');
    handleUnderOctane($this->app, '/as/bob');
    handleUnderOctane($this->app, '/guest');

    $executions = [];

    foreach (records($this->directory) as $record) {
        $executions[$record['execution_id']][] = $record;
    }

    [$alice, $bob, $guest] = array_values($executions);

    expect($executions)->toHaveCount(3)
        ->and(array_unique(array_column(records($this->directory), 'trace_id')))->toHaveCount(3)
        ->and(array_column($alice, 'type'))->toBe(['query', 'outgoing_request', 'log', 'request', 'user'])
        ->and(json_encode($alice))->toContain('alice')->not->toContain('bob')
        ->and(array_column($bob, 'type'))->toBe(['query', 'outgoing_request', 'log', 'request', 'user'])
        ->and(json_encode($bob))->toContain('bob')->not->toContain('alice')
        ->and(array_column($guest, 'type'))->toBe(['query', 'request'])
        ->and($guest[1])->not->toHaveKey('user');
});

it('leaves nothing of a request that never finished to the next', function (): void {
    handleUnderOctane($this->app, '/as/alice', terminate: false);
    handleUnderOctane($this->app, '/guest');

    expect(array_column(records($this->directory), 'type'))->toBe(['query', 'request'])
        ->and(spoolBytes($this->directory))->not->toContain('alice');
});

it('never gives a request the name of an earlier one', function (bool $terminate): void {
    handleUnderOctane($this->app, '/as/alice', $terminate);
    handleUnderOctane($this->app, '/log');

    $logs = recordsOf($this->directory, 'log');

    expect(end($logs)['execution_name'])->toBe('GET /log');
})->with(['finished' => true, 'never finished' => false]);

it('never gives a request the remembered names of an earlier one', function (bool $terminate): void {
    $listeners = array_map(
        fn (Closure $listener): ?object => (new ReflectionFunction($listener))->getClosureThis(),
        Event::getRawListeners()[MessageLogged::class],
    );
    $recorder = current(array_filter($listeners, fn (?object $object): bool => $object instanceof LogRecorder));
    $redactor = (new ReflectionProperty(LogRecorder::class, 'redactor'))->getValue($recorder);
    $seen = [];
    Route::get('/key/{name}', function (string $name) use ($redactor, &$seen): string {
        $before = rememberedNames($redactor);
        // An object is not kept until the end, so the name of its key is looked at now.
        Log::info('A line.', [$name => new stdClass]);
        $seen[] = [$before, rememberedNames($redactor)];

        return $name;
    });

    handleUnderOctane($this->app, '/key/alice', $terminate);
    handleUnderOctane($this->app, '/key/bob');

    expect($seen)->toBe([[[], ['alice' => false]], [[], ['bob' => false]]]);
})->with(['finished' => true, 'never finished' => false]);

it('registers its listeners once', function (): void {
    $listeners = fn (): array => array_map(
        fn (string $event): int => count(Event::getRawListeners()[$event]),
        [QueryExecuted::class, MessageLogged::class, RequestReceived::class],
    );
    $before = $listeners();

    for ($request = 0; $request < 20; $request++) {
        handleUnderOctane($this->app, '/as/alice');
    }

    expect($listeners())->toBe($before)
        ->and(array_count_values(array_column(records($this->directory), 'type')))
        ->toBe(['query' => 20, 'outgoing_request' => 20, 'log' => 20, 'request' => 20, 'user' => 20]);
});

/**
 * Handle a request as Octane does: with a copy of the application, but the same kernel and event dispatcher.
 */
function handleUnderOctane(Application $app, string $uri, bool $terminate = true): void
{
    $kernel = $app->make(Kernel::class);
    $sandbox = clone $app;
    $request = Request::create($uri);

    try {
        useApplication($sandbox);
        $sandbox->forgetInstance('auth');
        $kernel->setApplication($sandbox);
        $sandbox->make('router')->setContainer($sandbox);
        $sandbox->make('events')->dispatch(new RequestReceived($app, $sandbox, $request));

        $response = $kernel->handle($request);

        expect($response->getStatusCode())->toBe(200);

        if ($terminate) {
            $kernel->terminate($request, $response);
        }
    } finally {
        useApplication($app);
    }
}

function useApplication(Application $app): void
{
    $app->instance('app', $app);
    $app->instance(Container::class, $app);
    Container::setInstance($app);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
}
