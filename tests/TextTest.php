<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Laradar\Beacon\Redactor;
use Laradar\Beacon\Text;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyProcessTimedOutException;
use Symfony\Component\Process\Process;

it('leaves ordinary text alone', function (string $text): void {
    expect(Text::clean($text, 100))->toBe($text);
})->with([
    '',
    'Payment for Zoë delayed: 3/4 (see https:)',
    "Two\nlines",
]);

it('cuts on a character boundary', function (): void {
    expect(Text::clean('Zoë', 3))->toBe('Zo')
        ->and(Text::clean('Zoë', 4))->toBe('Zoë')
        ->and(Text::clean('ab😀', 5))->toBe('ab');
});

it('makes invalid bytes valid', function (): void {
    $text = Text::clean("bad\xB1 byte", 100);

    expect($text)->toStartWith('bad')->toEndWith(' byte')
        ->and(mb_check_encoding($text, 'UTF-8'))->toBeTrue();
});

it('keeps only the scheme and host of a url', function (string $text, string $clean): void {
    expect(Text::clean($text, 1000))->toBe($clean);
})->with([
    'path token' => ['GET https://example.com/reset/marker failed', 'GET https://example.com/[redacted] failed'],
    'query' => ['https://example.com?token=marker', 'https://example.com/[redacted]'],
    'fragment' => ['https://example.com#marker', 'https://example.com/[redacted]'],
    'user info and port' => ['https://marker:marker@example.com:8080/', 'https://example.com/[redacted]'],
    'at sign in the password' => ['https://marker:mar@ker@example.com', 'https://example.com/[redacted]'],
    'slash in the password' => ['https://marker:mar/ker@example.com', 'https:///[redacted]'],
    'cut in the password' => ['https://marker:marker...', 'https:///[redacted]'],
    'apostrophe in the path' => ["see 'https://example.com/a'marker' now", "see 'https://example.com/[redacted] now"],
    'quoted' => ['{"url":"https://example.com/marker"}', '{"url":"https://example.com/[redacted]"}'],
    'several' => ["http://a.test/marker\nhttps://[::1]:80/marker", "http://a.test/[redacted]\nhttps://[::1]/[redacted]"],
    'other scheme' => ['mysql://root:marker@db/shop', 'mysql://db/[redacted]'],
    'slashes escaped for json' => ['{"url":"https:\/\/marker:marker@example.com\/marker?marker"}', '{"url":"https:\/\/example.com/[redacted]"}'],
    'slashes escaped twice' => ['https:\\\\/\\\\/example.com\\\\/marker', 'https:\\\\/\\\\/example.com/[redacted]'],
    'file' => ['file:///home/marker/x.php', 'file:///[redacted]'],
    'letters before the scheme' => ['1https://example.com/marker .http://b.test/marker', '1https://example.com/[redacted] .http://b.test/[redacted]'],
]);

it('makes paths within the application relative', function (string $text, string $clean): void {
    $base = $this->useApplicationFiles([]);
    symlink($base, "{$this->directory}/current");
    $this->app->setBasePath("{$this->directory}/current");
    $given = "{$this->directory}/current";
    $resolved = realpath($base);

    foreach ([$given, $resolved] as $path) {
        $plain = str_replace('BASE', $path, $text);
        $escaped = str_replace('BASE', str_replace('/', '\/', $path), $text);

        expect(Text::clean($plain, 1000))->toBe($clean)
            ->and(Text::clean($escaped, 1000))->toBe($clean);
    }
})->with([
    'a fatal error of php' => [
        'Cannot redeclare function total() (previously declared in BASE/app/helpers.php:3)',
        'Cannot redeclare function total() (previously declared in app/helpers.php:3)',
    ],
    'a view error of laravel' => [
        'Undefined variable $order (View: BASE/resources/views/order.blade.php)',
        'Undefined variable $order (View: resources/views/order.blade.php)',
    ],
    'a stack trace' => [
        "#0 BASE/app/Orders.php(12): total()\n#1 BASE/vendor/laravel/framework/src/Illuminate/Routing/Route.php(261): {closure}()",
        "#0 app/Orders.php(12): total()\n#1 vendor/laravel/framework/src/Illuminate/Routing/Route.php(261): {closure}()",
    ],
    'before other characters' => ['BASE:3 (BASE) “BASE”, BASE… BASE', ':3 () “”, … '],
    'after other characters' => ["\e[31mBASE/a \\nBASE/b", "\e[31ma \\nb"],
    'the base path itself' => ['Cannot write to BASE. See "BASE".', 'Cannot write to . See "".'],
]);

it('leaves other paths alone', function (): void {
    $base = $this->useApplicationFiles([]);

    $text = "{$base}2/x {$base}-old/x {$base}.old/x {$base}é/x {$base}2 /usr/x";

    expect(Text::clean($text, 1000))->toBe($text);

    $this->app->setBasePath('/');

    expect(Text::clean('a/b /usr/x', 1000))->toBe('a/b /usr/x');
});

it('drops values from the text of a driver', function (string $text, string $clean): void {
    expect(Text::clean($text))->toBe($clean)
        ->and(Text::identifier($text))->toBe($clean);
})->with([
    'postgresql' => [
        "ERROR:  duplicate key value violates unique constraint \"users_email_unique\"\nDETAIL:  Key (email)=(marker) already exists.",
        "ERROR:  duplicate key value violates unique constraint \"users_email_unique\"\nDETAIL:",
    ],
    'mysql' => ["Import: Duplicate entry 'marker' for key 'users.email'", 'Import: Duplicate entry'],
    'not a value' => ['Duplicate entry found', 'Duplicate entry found'],
]);

it('drops the body of a response', function (string $text, string $clean): void {
    expect(Text::clean($text))->toBe($clean)
        ->and(Text::identifier($text))->toBe($clean);
})->with([
    'usual words' => ['resulted in a `401 Unauthorized` response: marker', 'resulted in a `401 Unauthorized` response:'],
    'small letters' => ['resulted in a `401 no` response: marker', 'resulted in a `401 no` response:'],
    'no body' => ['resulted in a `404 Not Found` response', 'resulted in a `404 Not Found` response'],
    'other words' => ['resulted in a `401 a`marker` response: marker', 'resulted in a `401'],
    'words cut short' => ["resulted in a `401 marker\nmarker", 'resulted in a `401'],
]);

it('drops the path that was asked for', function (string $text, string $clean): void {
    expect(Text::clean($text))->toBe($clean)
        ->and(Text::identifier($text))->toBe($clean);
})->with([
    'unknown, one segment' => ['The route marker could not be found.', 'The route [redacted] could not be found.'],
    'unknown' => ['Failed: The route nope/marker could not be found. Sorry.', 'Failed: The route [redacted] could not be found. Sorry.'],
    'wrong method' => [
        'The GET method is not supported for route reset/marker. Supported methods: POST.',
        'The GET method is not supported for route [redacted]. Supported methods: POST.',
    ],
    'wrong method, one segment' => [
        'The GET method is not supported for route marker. Supported methods: POST.',
        'The GET method is not supported for route [redacted]. Supported methods: POST.',
    ],
    'both' => [
        'The route a could not be found. The route b could not be found.',
        'The route [redacted] could not be found. The route [redacted] could not be found.',
    ],
    'cut short' => ['The route marker could not', 'The route [redacted] could not'],
    'another sentence' => ['The route is closed.', 'The route is closed.'],
]);

it('drops what the database says about an error', function (string $text, string $clean): void {
    expect(Text::clean($text, 1000))->toBe($clean);
})->with([
    'postgresql detail' => [
        "Import failed: SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key\nDETAIL:  Key (email)=(marker) already exists.",
        'Import failed: SQLSTATE[23505]',
    ],
    'no connection' => ['SQLSTATE[HY000] [2002] marker', 'SQLSTATE[HY000]'],
    'cut within the code' => ['SQLSTATE[HY0', 'SQLSTATE['],
    'only what laravel adds' => ['Array to string conversion (Connection: pgsql, SQL: select marker)', 'Array to string conversion'],
    'a value with a bracket and a newline' => ["Oops (Connection: pgsql, SQL: insert (marker)\n marker) marker", 'Oops'],
]);

it('rebuilds the message of a query error', function (Closure $wrap): void {
    $driver = new PDOException("SQLSTATE[23505]: Unique violation: 7 ERROR\nDETAIL:  Key (email)=(marker) already exists.");
    $driver->errorInfo = ['23505', 7, 'marker'];
    $error = new QueryException('pgsql', 'insert into "users" ("email") values (?)', ['marker'], $driver);

    expect(Text::message($wrap($error), 1000))->toBe('SQLSTATE[23505] insert into "users" ("email") values (?)')
        ->and(Text::message($wrap($error), 20))->toBe('SQLSTATE[23505] inse');
})->with([
    'itself' => [fn (QueryException $error) => $error],
    'wrapped' => [fn (QueryException $error) => new RuntimeException($error->getMessage(), previous: $error)],
    'wrapped twice' => [fn (QueryException $error) => new LogicException('marker', previous: new RuntimeException('marker', previous: $error))],
]);

it('says nothing of what was typed for a command', function (Closure $wrap): void {
    $error = $wrap(new CommandNotFoundException('Command "orders:marker" is not defined.'));

    expect(Text::message($error, 100))->toBe('The command could not be run as it was called.');
})->with([
    'itself' => [fn (Throwable $error) => $error],
    'as the cause' => [fn (Throwable $error) => new LogicException('Failed: '.$error->getMessage(), previous: new DomainException('marker', previous: $error))],
]);

it('rebuilds the message of a job that ran out of attempts or time', function (string $class, string $ending): void {
    $payload = json_encode(['displayName' => 'marker', 'job' => 'x', 'data' => ['commandName' => 'App\Jobs\Import']]);
    $error = $class::forJob(new SyncJob(app(), $payload, 'sync', 'sync'));

    expect($error->getMessage())->toContain('marker')
        ->and(Text::message($error, 100))->toBe('App\Jobs\Import'.$ending)
        ->and(Text::message(new LogicException($error->getMessage(), previous: $error), 100))->toBe('App\Jobs\Import'.$ending)
        ->and(Text::message(new $class('marker'), 100))->toBe('A job'.$ending);
})->with([
    [MaxAttemptsExceededException::class, ' has been attempted too many times.'],
    [TimeoutExceededException::class, ' has timed out.'],
]);

it('names a scheduled command that failed, and nothing else of its line', function (string $text, string $clean): void {
    expect(Text::clean($text, 1000))->toBe($clean)
        ->and(Text::identifier($text, 1000))->toBe($clean);
})->with([
    'as Laravel says it' => ["Scheduled command ['/usr/bin/php' 'artisan' orders:export 'marker' --token='marker'] failed with exit code [3].", 'Scheduled command [orders:export] failed with exit code [3].'],
    'within other text' => ["DomainException: Scheduled command [backup marker] failed with exit code [3]. in run.php\n#0", "DomainException: Scheduled command [backup] failed with exit code [3]. in run.php\n#0"],
    'an address in the line' => ['Scheduled command [curl https://example.com/marker] failed with exit code [3].', 'Scheduled command [curl] failed with exit code [3].'],
    'brackets in the line' => ['Scheduled command [backup [marker] failed marker] failed with exit code [3].', 'Scheduled command [backup] failed with exit code [3].'],
    'without the ending' => ['Scheduled command [php artisan orders:export mark', 'Scheduled command [orders:export'],
    'two of them' => ['Scheduled command [a marker] failed with exit code [1]. Scheduled command [b marker] failed with exit code [2].', 'Scheduled command [a] failed with exit code [2].'],
]);

it('rebuilds the message of a process that ran out of time, however long its command line', function (): void {
    $timeout = new SymfonyProcessTimedOutException(
        new Process(['sleep', str_repeat('marker ', 20_000)], timeout: 5),
        SymfonyProcessTimedOutException::TYPE_GENERAL,
    );
    $message = 'The process "sleep" exceeded the timeout of 5 seconds.';

    expect(Text::message($timeout, 8192))->toBe($message)
        ->and(Text::message(new ProcessTimedOutException($timeout, new ProcessResult($timeout->getProcess())), 8192))->toBe($message);
});

it('takes no longer for a text that repeats what a rule looks for', function (string $start, string $repeated): void {
    $text = $start.substr(str_repeat($repeated, 31 * 1024), 0, 31 * 1024).' /';
    $redactor = new Redactor;

    // The best of several, because other work of the machine only ever adds to it.
    $milliseconds = fn (Closure $clean): float => min(array_map(function () use ($clean): float {
        $startedAt = hrtime(true);
        $clean();

        return (hrtime(true) - $startedAt) / 1_000_000;
    }, range(1, 3)));

    expect($milliseconds(fn () => Text::clean($text, 8192)))->toBeLessThan(20.0)
        ->and($milliseconds(fn () => $redactor->redact(['text' => $text])))->toBeLessThan(20.0)
        // Nor does the rule give up, which would leave nothing.
        ->and(Text::clean($text))->not->toBe('');
})->with([
    'a command' => ['', 'The command "'],
    'a command in JSON' => ['', 'The command \\"'],
    'a command without its quote' => ['', 'The command '],
    'a command with backslashes' => ['The command "', '\\'],
    'a process' => ['', 'The process "'],
    'a process with backslashes' => ['The process "', '\\'],
    'the end of a process' => ['The process "', '" exceeded the timeout of 1'],
    'a scheduled command' => ['', 'Scheduled command ['],
    'the end of a scheduled command' => ['Scheduled command [', '] failed with exit code '],
    'arguments' => ['', 'No arguments expected for "'],
    'too many arguments' => ['', 'Too many arguments to "a" command, '],
    'a route' => ['', 'The route a could not '],
    'a route of one word' => ['The route ', 'a'],
    'a method' => ['', 'method is not supported for route '],
    'a response' => ['', 'HTTP request returned status code 1'],
    'a response of Guzzle' => ['', 'resulted in a '],
    'a closure' => ['', 'laravel-serializable-closure'],
    'a database error' => ['', 'SQLSTATE'],
    'a duplicate' => ['', 'Duplicate entry'],
    'a detail' => ['', 'DETAIL'],
    'a connection' => ['', ' (Connection'],
    'schemes' => ['', 'http:'],
    'a scheme' => ['', 'a'],
    'addresses' => ['', 'http://a@'],
    'credentials' => ['http://', 'a@'],
    'an address in JSON' => ['http:', '\\'],
    'paths' => ['', '\\/'],
    'names' => ['', 'The '],
]);

it('cuts what is long or only looks like the message of a process', function (string $text, string $clean): void {
    expect(Text::clean($text, 8192))->toBe($clean);
})->with([
    'a command line that was cut' => ['The command "false '.str_repeat('marker ', 20_000), 'The command "false'],
    'a process that was cut' => ['The process "sleep '.str_repeat('marker ', 20_000), 'The process "sleep'],
    'an output that repeats the ending' => ['The command "false marker" failed. Output: marker" failed. marker', 'The command "false" failed.'],
    'another sentence' => ['The command "orders:export" does not exist.', 'The command "orders:export" does not exist.'],
]);

it('keeps the backslashes before the ending of a process message', function (): void {
    expect(Text::clean('{"message":"The command \\"false marker\\" failed. Output"}'))->toBe('{"message":"The command \\"false\\" failed.');
});

it('keeps the values of an array bound by mistake out of a copied message', function (): void {
    try {
        config(['database.connections.memory' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::connection('memory')->select('select ? as "a", ? as "b"', [['marker'], "marker) \n marker"]);
    } catch (QueryException $error) {
        // Copied below.
    }

    expect($error->getMessage())->toContain('marker')->not->toContain('SQLSTATE[')
        ->and(Text::clean("Import: {$error->getMessage()} marker", 1000))->toBe('Import: Array to string conversion')
        ->and(Text::message($error, 1000))->toBe('SQLSTATE[0] select ? as "a", ? as "b"');
});

it('takes a megabyte of text', function (string $text): void {
    $startedAt = hrtime(true);
    $clean = Text::clean($text, 8192);

    expect(strlen($clean))->toBeLessThanOrEqual(8192)
        ->and($clean)->not->toContain('marker')
        ->and(hrtime(true) - $startedAt)->toBeLessThan(500_000_000);
})->with([
    'one word' => [fn () => str_repeat('a', 1024 ** 2).' https://example.com/marker'],
    'one url' => [fn () => 'https://example.com/'.str_repeat('marker', 200_000)],
    'one password' => [fn () => 'https://'.str_repeat('marker:@', 130_000)],
    'many urls' => [fn () => str_repeat('https://example.com/marker ', 40_000)],
    'a database error' => [fn () => 'SQLSTATE[23505]'.str_repeat("marker\n", 150_000)],
    'many routes' => [fn () => str_repeat('The route ', 100_000)],
    'many backslashes' => [fn () => '/'.str_repeat('\\', 1024 ** 2)],
    'invalid bytes' => [fn () => str_repeat("\xB1", 1024 ** 2)],
]);

it('makes an identifier safe', function (string $pattern, string $clean): void {
    expect(Text::identifier($pattern, 40))->toBe($clean);
})->with([
    'a url' => ['/go/https://marker@example.com/marker', '/go/https://example.com/[redacted]'],
    'a database error' => ['/SQLSTATE[23505] marker', '/SQLSTATE[23505]'],
    'too long' => ['/'.str_repeat('é', 30), '/'.str_repeat('é', 19)],
    'invalid bytes' => ["/a\xFF", '/a?'],
]);

it('keeps what looks like the base path in an identifier', function (): void {
    $this->app->setBasePath('/app');

    expect(Text::identifier('a/app/b /app/c', 100))->toBe('a/app/b /app/c')
        // In free text, nothing tells this from a path that follows a colour code or an escaped newline.
        ->and(Text::clean('/usr/app/x /app2/y', 100))->toBe('/usrx /app2/y');
});

it('takes one line of the message of a failed response', function (): void {
    $response = new ClientResponse(new Response(401, body: 'marker'));
    $exception = new class($response) extends RequestException
    {
        protected function prepareMessage(ClientResponse $response): string
        {
            return "Payment refused\n{$response->body()}";
        }
    };

    expect(Text::message($exception, 1000))->toBe('Payment refused');
});

it('takes ten megabytes of text without delay', function (string $text): void {
    $startedAt = hrtime(true);

    expect(Text::clean($text, 8192))->not->toContain('marker')
        ->and(Text::identifier($text, 32_768))->not->toContain('marker')
        ->and(hrtime(true) - $startedAt)->toBeLessThan(100_000_000);
})->with([
    'many urls' => [fn () => str_repeat('https://example.com/marker ', 400_000)],
    'invalid bytes' => [fn () => str_repeat("\xB1/", 5 * 1024 ** 2)],
    'many capitals' => [fn () => str_repeat('The route is closed. ', 500_000)],
]);

it('keeps to the rules where a very long text is cut', function (string $value): void {
    // The rules make this so much shorter that the end of what they were given is recorded.
    $start = str_repeat('https://example.com/'.str_repeat('x', 9000).' ', 7);

    foreach (range(65_536 - strlen($start) - strlen($value), 65_536 - strlen($start)) as $padding) {
        $text = $start.str_repeat(' ', $padding).$value.str_repeat(' ', 1024 ** 2);

        expect(trim(str_replace('https://example.com/[redacted]', '', Text::clean($text, 8192))))->not->toContain('marker');
    }
})->with([
    'a requested path' => ['The route marker/marker could not be found'],
    'a url' => ['https://marker:marker@example.com/marker'],
    'a value' => ["Duplicate entry 'marker'"],
    'a code' => ['SQLSTATE[23505] marker'],
]);

it('fills a field although the rules make a very long text shorter', function (): void {
    $text = str_repeat('https://example.com/'.str_repeat('x', 1000).' ', 60).str_repeat('The end. ', 100_000);

    expect(Text::clean($text, 8192))->toContain('The end.')
        ->and(Text::identifier(str_repeat('word ', 100_000), 32_768))->toHaveLength(32_768);
});
