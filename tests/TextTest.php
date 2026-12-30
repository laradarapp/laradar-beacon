<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laradar\Beacon\Text;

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
    'file' => ['file:///home/marker/x.php', 'file:///[redacted]'],
    'letters before the scheme' => ['1https://example.com/marker .http://b.test/marker', '1https://example.com/[redacted] .http://b.test/[redacted]'],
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
    'invalid bytes' => [fn () => str_repeat("\xB1", 1024 ** 2)],
]);
