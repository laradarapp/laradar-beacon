<?php

declare(strict_types=1);

use Laradar\Beacon\SpoolWriter;
use Laradar\Beacon\Tests\ShortWriteStream;

it('writes the lines unchanged to one chunk in ready', function (): void {
    $lines = formatFixture('chunk-requests.ndjson');

    (new SpoolWriter("{$this->directory}/spool"))->write($lines);

    $chunks = glob("{$this->directory}/spool/ready/*");

    expect($chunks)->toHaveCount(1)
        ->and(file_get_contents($chunks[0]))->toBe($lines)
        ->and(glob("{$this->directory}/spool/tmp/*"))->toBe([]);
});

it('names every chunk with a new uuid version 7', function (): void {
    $writer = new SpoolWriter("{$this->directory}/spool");

    $writer->write("{}\n");
    $writer->write("{}\n");

    $names = array_map(basename(...), glob("{$this->directory}/spool/ready/*"));

    expect($names)->toHaveCount(2)
        ->each->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\.ndjson$/');
});

it('keeps the spool out of git', function (): void {
    (new SpoolWriter("{$this->directory}/spool"))->write("{}\n");

    expect(trim(file_get_contents("{$this->directory}/spool/.gitignore")))->toBe('*');
});

it('makes every directory group-writable and setgid whatever the umask', function (): void {
    $umask = umask(0o022);

    try {
        (new SpoolWriter("{$this->directory}/spool"))->write("{}\n");
    } finally {
        umask($umask);
    }

    foreach (['spool', 'spool/tmp', 'spool/ready'] as $directory) {
        expect(fileperms("{$this->directory}/{$directory}") & 0o7777)->toBe(0o2775);
    }
});

it('makes every chunk readable by the group whatever the umask', function (int $umask): void {
    $previous = umask($umask);

    try {
        (new SpoolWriter("{$this->directory}/spool"))->write("{}\n");
    } finally {
        umask($previous);
    }

    expect(fileperms(glob("{$this->directory}/spool/ready/*")[0]) & 0o7777)->toBe(0o640);
})->with(['usual' => 0o022, 'strict' => 0o077]);

it('leaves nothing behind when the mode of a chunk cannot be set', function (): void {
    mkdir("{$this->directory}/tmp");
    mkdir("{$this->directory}/ready");
    stream_wrapper_register(ShortWriteStream::SCHEME, ShortWriteStream::class);

    try {
        // Short enough to be stored whole, but the stream does not support chmod().
        $write = fn () => (new SpoolWriter(ShortWriteStream::SCHEME."://{$this->directory}"))->write("{}\n");

        expect($write)->toThrow(RuntimeException::class, 'Could not write a chunk');
    } finally {
        stream_wrapper_unregister(ShortWriteStream::SCHEME);
    }

    expect(glob("{$this->directory}/tmp/*"))->toBe([])
        ->and(glob("{$this->directory}/ready/*"))->toBe([]);
});

it('leaves nothing behind after a short write', function (): void {
    mkdir("{$this->directory}/tmp");
    mkdir("{$this->directory}/ready");
    stream_wrapper_register(ShortWriteStream::SCHEME, ShortWriteStream::class);

    try {
        $write = fn () => (new SpoolWriter(ShortWriteStream::SCHEME."://{$this->directory}"))
            ->write(formatFixture('chunk-requests.ndjson'));

        expect($write)->toThrow(RuntimeException::class, 'Could not write a chunk');
    } finally {
        stream_wrapper_unregister(ShortWriteStream::SCHEME);
    }

    expect(glob("{$this->directory}/tmp/*"))->toBe([])
        ->and(glob("{$this->directory}/ready/*"))->toBe([]);
});

it('leaves nothing behind when the chunk cannot be moved to ready', function (): void {
    mkdir("{$this->directory}/spool");
    touch("{$this->directory}/spool/ready");
    mkdir("{$this->directory}/spool/tmp");

    expect(fn () => (new SpoolWriter("{$this->directory}/spool"))->write("{}\n"))
        ->toThrow(RuntimeException::class);

    expect(glob("{$this->directory}/spool/tmp/*"))->toBe([]);
});

it('throws when the spool cannot be created', function (): void {
    touch("{$this->directory}/spool");

    expect(fn () => (new SpoolWriter("{$this->directory}/spool"))->write("{}\n"))
        ->toThrow(RuntimeException::class, 'Could not create spool');
});
