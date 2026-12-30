<?php

declare(strict_types=1);

it('records a request that ends in a fatal error', function (string $uri, string $path, string $message): void {
    $output = endFatally($this->directory, $uri);
    $spool = "{$this->directory}/application/storage/laradar";
    rename($spool, "{$this->directory}/spool");

    $records = records($this->directory);

    expect(array_column($records, 'type'))->toBe(['query', 'exception', 'log', 'request'])
        ->and($records[1])->toMatchArray(['handled' => false])
        ->and($records[1]['message'])->toContain($message)
        ->and($records[3])->toMatchArray(['method' => 'GET', 'path' => $path, 'status' => 500])
        ->and($records[3]['duration'])->toBeGreaterThan(0)
        ->and(array_unique(array_column($records, 'execution_id')))->toHaveCount(1)
        ->and($output)->toContain('Server Error')->toBe(endFatally($this->directory, $uri, enabled: false))
        ->and(spoolBytes($this->directory))->not->toContain(basename($this->directory))
        ->and($spool)->not->toBeDirectory();
})->with([
    'a function declared twice' => ['/declared-twice/7', '/declared-twice/{item}', 'Cannot redeclare'],
    'out of memory at once' => ['/out-of-memory/at-once', '/out-of-memory/{item}', 'Allowed memory size'],
    'out of memory little by little' => ['/out-of-memory/little-by-little', '/out-of-memory/{item}', 'Allowed memory size'],
]);

it('records a request that ran out of memory whatever took it', function (int $bytes): void {
    endFatally($this->directory, "/small-pieces/{$bytes}");
    rename("{$this->directory}/application/storage/laradar", "{$this->directory}/spool");

    expect(array_column(records($this->directory), 'type'))->toBe(['query', 'exception', 'log', 'request']);
})->with([44, 91, 274, 575, 1207, 2537]);

it('records without a larger reserve when Laravel has none to replace', function (): void {
    $output = endFatally($this->directory, '/hello', environment: ['WITHOUT_RESERVE' => 'true']);
    rename("{$this->directory}/application/storage/laradar", "{$this->directory}/spool");

    expect($output)->toBe('hello')
        ->and(array_column(records($this->directory), 'type'))->toBe(['request']);
});

it('writes all that waits after a fatal error, in small parts', function (): void {
    endFatally($this->directory, '/many-queries/7');
    rename("{$this->directory}/application/storage/laradar", "{$this->directory}/spool");

    expect(array_column(recordsOf($this->directory, 'query'), 'sql'))->toBe(array_map(fn (int $query): string => "select {$query}", range(0, 399)))
        ->and(array_map(filesize(...), glob("{$this->directory}/spool/ready/*")))->each->toBeLessThan(32_768)
        ->and(recordsOf($this->directory, 'exception'))->toHaveCount(1)
        ->and(recordsOf($this->directory, 'request'))->toHaveCount(1);
});

it('runs no code of the application to read the user', function (string $attribute, string $name): void {
    endFatally($this->directory, '/declared-twice/7', environment: [
        'SIGNED_IN' => 'resolved',
        'LARADAR_USER_NAME_ATTRIBUTE' => $attribute,
    ]);
    rename("{$this->directory}/application/storage/laradar", "{$this->directory}/spool");

    expect(recordsOf($this->directory, 'user')[0])->toMatchArray(['id' => '1207', 'name' => $name, 'username' => 'zoe@example.com'])
        ->and(recordsOf($this->directory, 'query'))->toHaveCount(1);
})->with([
    'stored' => ['name', 'Zoë'],
    'worked out' => ['nickname', ''],
]);

it('records a request once when reading the user ends it', function (): void {
    $output = endFatally($this->directory, '/hello', environment: [
        'SIGNED_IN' => 'resolved',
        'LARADAR_USER_NAME_ATTRIBUTE' => 'endless',
    ]);
    rename("{$this->directory}/application/storage/laradar", "{$this->directory}/spool");

    $records = records($this->directory);

    expect($output)->toStartWith('hello')
        ->and(array_column($records, 'type'))->toBe(['request', 'exception', 'log', 'user'])
        ->and($records[0])->toMatchArray(['status' => 200, 'user' => '1207'])
        ->and($records[1]['message'])->toContain('Allowed memory size')
        ->and($records[3])->toMatchArray(['id' => '1207', 'name' => '', 'username' => 'zoe@example.com'])
        ->and(array_unique(array_column($records, 'execution_id')))->toHaveCount(1);
});

it('records the user only when the application had looked it up', function (string $signedIn, array $types, ?string $user): void {
    endFatally($this->directory, '/declared-twice/7', environment: ['SIGNED_IN' => $signedIn, 'SESSION_DRIVER' => 'array']);
    rename("{$this->directory}/application/storage/laradar", "{$this->directory}/spool");

    $records = records($this->directory);

    expect(array_column($records, 'type'))->toBe($types)
        ->and($records[3]['user'] ?? null)->toBe($user)
        ->and($records[1]['user'] ?? null)->toBe($user);
})->with([
    'looked up' => ['resolved', ['query', 'exception', 'log', 'request', 'user'], '1207'],
    'only a session' => ['session', ['query', 'exception', 'log', 'request'], null],
]);
