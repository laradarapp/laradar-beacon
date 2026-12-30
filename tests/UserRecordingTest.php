<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    useDatabase();
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->timestamps();
    });
    User::unguard();
    User::query()->create(['id' => 1207, 'name' => 'Zoë Müller', 'email' => 'zoe@example.com']);
    config(['auth.providers.users.model' => User::class]);
    $this->enableBeacon();
});

afterEach(function (): void {
    User::reguard();
});

it('records the user who is signed in when the request ends', function (): void {
    Route::get('/login', function (): string {
        Auth::login(User::query()->findOrFail(1207));

        return 'welcome';
    })->middleware(StartSession::class);

    $this->get('/login')->assertOk();

    $request = recordsOf($this->directory, 'request')[0];
    $users = recordsOf($this->directory, 'user');

    expect($request['user'])->toBe('1207')
        ->and(array_map(gettype(...), $request))->toBe(specifiedTypes('request'))
        ->and($users)->toHaveCount(1)
        ->and($users[0])->toMatchArray([
            'timestamp' => $request['timestamp'] + $request['duration'],
            'id' => '1207',
            'name' => 'Zoë Müller',
            'username' => 'zoe@example.com',
        ])
        ->and(array_map(gettype(...), $users[0]))->toBe(specifiedTypes('user'));
});

it('records no user for a guest', function (): void {
    Route::get('/hello', fn () => Auth::check() ? 'member' : 'guest')->middleware(StartSession::class);

    $this->get('/hello')->assertOk()->assertSee('guest');

    expect(records($this->directory))->toHaveCount(1)
        ->and(records($this->directory)[0])->not->toHaveKey('user');
});

it('takes the username when there is no email, and only text', function (array $attributes, string $name, string $username): void {
    Route::get('/hello', function () use ($attributes): string {
        Auth::setUser(new GenericUser(['id' => 'abc', ...$attributes]));

        return 'hello';
    });

    $this->get('/hello')->assertOk();

    expect(recordsOf($this->directory, 'user')[0])->toMatchArray(['id' => 'abc', 'name' => $name, 'username' => $username])
        ->and($this->logLines())->toBe([]);
})->with([
    'username' => [['name' => 'Zoë', 'username' => 'zoe'], 'Zoë', 'zoe'],
    'nothing' => [[], '', ''],
    'not text' => [['name' => ['Zoë'], 'email' => new stdClass], '', ''],
]);

it('copes with a strict model that has no email', function (): void {
    Model::preventAccessingMissingAttributes();
    Route::get('/hello', fn () => Auth::setUser(User::query()->select('id')->findOrFail(1207)) ? 'hello' : '');

    try {
        $this->get('/hello')->assertOk();
    } finally {
        Model::preventAccessingMissingAttributes(false);
    }

    expect(recordsOf($this->directory, 'user')[0])->toMatchArray(['id' => '1207', 'name' => '', 'username' => ''])
        ->and($this->logLines())->toBe([]);
});

it('takes the attributes from the settings', function (): void {
    config(['laradar-beacon.user_name_attribute' => 'email', 'laradar-beacon.user_username_attribute' => 'id']);
    $this->enableBeacon();
    Route::get('/hello', fn () => Auth::setUser(User::query()->findOrFail(1207)) ? 'hello' : '');

    $this->get('/hello')->assertOk();

    // The package is on twice in this test, and the second time with the settings.
    expect(recordsOf($this->directory, 'user')[1])->toMatchArray(['id' => '1207', 'name' => 'zoe@example.com', 'username' => '1207']);
});

it('knows the user of the guard that the route uses', function (): void {
    Auth::viaRequest('header', fn (Request $request) => User::query()->find($request->header('X-User')));
    config(['auth.guards.api' => ['driver' => 'header']]);
    Route::get('/api', fn () => 'api')->middleware(Authenticate::using('api'));

    $this->get('/api', ['X-User' => '1207'])->assertOk();

    expect(recordsOf($this->directory, 'request')[0]['user'])->toBe('1207')
        ->and(recordsOf($this->directory, 'user'))->toHaveCount(1);
});

it('reads each attribute once, and records nothing that this does', function (): void {
    $reads = [];
    $user = new class extends User
    {
        public static Closure $read;

        public function getAuthIdentifier(): string
        {
            return DB::scalar("select '1207'");
        }

        public function getNameAttribute(): string
        {
            return (self::$read)('Zoë');
        }

        public function getEmailAttribute(): string
        {
            return (self::$read)('zoe@example.com');
        }
    };
    $user::$read = function (string $value) use (&$reads): string {
        $reads[] = $value;
        Log::info('Reading.');
        Cache::store('array')->get('reading');
        report(new DomainException('Reading.'));

        return DB::scalar('select ?', [$value]);
    };
    Route::get('/hello', function () use ($user): string {
        Auth::setUser($user);
        report(new DomainException('Out of stock'));

        return 'hello';
    });

    $this->get('/hello')->assertOk();

    // Laravel itself asks for the id when it logs the exception. That query is the application's.
    expect(array_column(records($this->directory), 'type'))->toBe(['exception', 'query', 'log', 'request', 'user'])
        ->and(recordsOf($this->directory, 'exception')[0])->toMatchArray(['message' => 'Out of stock', 'user' => '1207'])
        ->and(recordsOf($this->directory, 'user')[0])->toMatchArray(['id' => '1207', 'name' => 'Zoë', 'username' => 'zoe@example.com'])
        ->and($reads)->toBe(['Zoë', 'zoe@example.com']);
});

it('never makes a query of its own', function (bool $looksUpUser): void {
    Route::get('/hello', fn () => $looksUpUser ? Auth::user()->name : 'hello')->middleware(StartSession::class);
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $sessionKey = Auth::guard()->getName();

    $this->withSession([$sessionKey => 1207])->get('/hello')->assertOk();

    expect($queries)->toBe($looksUpUser ? 1 : 0)
        ->and(recordsOf($this->directory, 'user'))->toHaveCount($looksUpUser ? 1 : 0);
})->with([true, false]);
