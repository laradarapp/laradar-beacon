<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;
use Laradar\Beacon\SpoolFile;
use Laradar\Beacon\SpoolUsage;
use Laradar\Beacon\SpoolWriter;
use Laradar\Beacon\Tests\ShortWriteStream;

it('writes the lines unchanged to one chunk in ready', function (): void {
    $lines = formatFixture('chunk-requests.ndjson');

    spoolWriter("{$this->directory}/spool")->write($lines);

    $chunks = glob("{$this->directory}/spool/ready/*");

    expect($chunks)->toHaveCount(1)
        ->and(file_get_contents($chunks[0]))->toBe($lines)
        ->and(glob("{$this->directory}/spool/tmp/*"))->toBe([]);
});

it('names every chunk with a new uuid version 7', function (): void {
    $writer = spoolWriter("{$this->directory}/spool");

    $writer->write("{}\n");
    $writer->write("{}\n");

    $names = array_map(basename(...), glob("{$this->directory}/spool/ready/*"));

    expect($names)->toHaveCount(2)
        ->each->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\.ndjson$/');
});

it('keeps the spool out of git', function (): void {
    spoolWriter("{$this->directory}/spool")->write("{}\n");

    expect(trim(file_get_contents("{$this->directory}/spool/.gitignore")))->toBe('*');
});

it('makes every directory for its group alone, writable and setgid, whatever the umask', function (): void {
    $umask = umask(0o022);

    try {
        spoolWriter("{$this->directory}/spool")->write("{}\n");
    } finally {
        umask($umask);
    }

    foreach (['spool', 'spool/tmp', 'spool/ready'] as $directory) {
        expect(fileperms("{$this->directory}/{$directory}") & 0o7777)->toBe(0o2770);
    }
});

it('makes every chunk readable by the group whatever the umask', function (int $umask): void {
    $previous = umask($umask);

    try {
        spoolWriter("{$this->directory}/spool")->write("{}\n");
    } finally {
        umask($previous);
    }

    expect(fileperms(glob("{$this->directory}/spool/ready/*")[0]) & 0o7777)->toBe(0o640);
})->with(['usual' => 0o022, 'strict' => 0o077]);

it('gives a file its mode before there is anything in it', function (): void {
    mkdir("{$this->directory}/tmp");
    mkdir("{$this->directory}/ready");
    $umask = umask(0);
    stream_wrapper_register(ShortWriteStream::SCHEME, ShortWriteStream::class);

    try {
        // This stream refuses chmod(), so nothing may have been written to it.
        ShortWriteStream::$written = 0;
        SpoolFile::create(ShortWriteStream::SCHEME."://{$this->directory}/tmp/file", "{}\n");
    } finally {
        stream_wrapper_unregister(ShortWriteStream::SCHEME);
        umask($umask);
    }

    expect(ShortWriteStream::$written)->toBe(0);
});

it('writes nothing through what is already at the path of a new file', function (): void {
    mkdir("{$this->directory}/spool");
    symlink("{$this->directory}/outside", "{$this->directory}/spool/.gitignore");
    touch("{$this->directory}/file");

    spoolWriter("{$this->directory}/spool")->write("{}\n");

    expect("{$this->directory}/outside")->not->toBeFile()
        ->and(glob("{$this->directory}/spool/ready/*"))->toHaveCount(1)
        ->and(SpoolFile::create("{$this->directory}/file", 'content'))->toBeFalse()
        ->and(file_get_contents("{$this->directory}/file"))->toBe('');
});

it('takes from other users what an older version let them do', function (): void {
    $spool = "{$this->directory}/spool";
    $writer = spoolWriter($spool);
    $writer->prepare();
    mkdir("{$spool}/batches");
    $modes = ['' => 0o775, '/tmp' => 0o755, '/ready' => 0o2775, '/batches' => 0o770];

    foreach ($modes as $directory => $mode) {
        chmod($spool.$directory, $mode);
    }

    expect($writer->close())->toBeTrue();
    clearstatcache();

    expect(array_map(fn (string $directory): int => fileperms($spool.$directory) & 0o777, array_keys($modes)))
        ->toBe([0o770, 0o750, 0o770, 0o770]);
});

it('changes no mode of a spool that other users write to', function (int ...$modes): void {
    $spool = "{$this->directory}/spool";
    $writer = spoolWriter($spool);
    $writer->prepare();
    mkdir("{$spool}/batches");
    $directories = [$spool, "{$spool}/tmp", "{$spool}/ready", "{$spool}/batches"];
    array_map(chmod(...), $directories, $modes);

    // Such a user could no longer enter the spool, and would lose every record.
    expect($writer->close())->toBeFalse();
    clearstatcache();

    expect(array_map(fn (string $directory): int => fileperms($directory) & 0o777, $directories))->toBe($modes);
})->with([
    'tmp and ready' => [0o755, 0o777, 0o777, 0o755],
    'the spool itself' => [0o777, 0o775, 0o775, 0o775],
    'batches' => [0o775, 0o775, 0o775, 0o777],
]);

it('changes no mode when other users write to what a link leads to', function (): void {
    $spool = "{$this->directory}/spool";
    $writer = spoolWriter($spool);
    $writer->prepare();
    chmod($spool, 0o755);
    mkdir("{$this->directory}/other");
    chmod("{$this->directory}/other", 0o777);
    rmdir("{$spool}/tmp");
    symlink("{$this->directory}/other", "{$spool}/tmp");

    expect($writer->close())->toBeFalse();
    clearstatcache();

    expect(fileperms($spool) & 0o777)->toBe(0o755);
});

it('does not change what a link in the spool leads to', function (): void {
    $writer = spoolWriter("{$this->directory}/spool");
    $writer->prepare();
    mkdir("{$this->directory}/other");
    chmod("{$this->directory}/other", 0o755);
    symlink("{$this->directory}/other", "{$this->directory}/spool/batches");

    $writer->close();
    clearstatcache();

    expect(fileperms("{$this->directory}/other") & 0o777)->toBe(0o755);
});

it('leaves nothing behind when the mode of a chunk cannot be set', function (): void {
    mkdir("{$this->directory}/tmp");
    mkdir("{$this->directory}/ready");
    stream_wrapper_register(ShortWriteStream::SCHEME, ShortWriteStream::class);

    try {
        // Short enough to be stored whole, but the stream does not support chmod().
        $write = fn () => spoolWriter(ShortWriteStream::SCHEME."://{$this->directory}")->write("{}\n");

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
        $write = fn () => spoolWriter(ShortWriteStream::SCHEME."://{$this->directory}")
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

    expect(fn () => spoolWriter("{$this->directory}/spool")->write("{}\n"))
        ->toThrow(RuntimeException::class);

    expect(glob("{$this->directory}/spool/tmp/*"))->toBe([]);
});

it('throws when the spool cannot be created', function (): void {
    touch("{$this->directory}/spool");

    expect(fn () => spoolWriter("{$this->directory}/spool")->write("{}\n"))
        ->toThrow(RuntimeException::class, 'Could not create spool');
});

it('stops at the file limit and resumes when there is room', function (): void {
    $spool = "{$this->directory}/spool";
    $writer = spoolWriter($spool, maxFiles: 3);

    foreach (range(1, 3) as $ignored) {
        $writer->write("{}\n");
    }

    $writer->measure();

    expect(fn () => $writer->write("{}\n"))->toThrow(RuntimeException::class, 'limit of 3 files (LARADAR_SPOOL_MAX_FILES)')
        ->and(glob("{$spool}/ready/*"))->toHaveCount(3)
        ->and(glob("{$spool}/tmp/*"))->toBe([]);

    unlink(glob("{$spool}/ready/*")[0]);
    ageUsage($spool);
    $writer->measure();
    $writer->write("{}\n");

    expect(glob("{$spool}/ready/*"))->toHaveCount(3);
});

it('stops at the size limit and resumes when there is room', function (): void {
    $spool = "{$this->directory}/spool";
    $writer = spoolWriter($spool, maxBytes: 6);

    $writer->write("{}\n");
    $writer->write("{}\n");
    $writer->measure();

    expect(fn () => $writer->write("{}\n"))->toThrow(RuntimeException::class, 'limit of 6 bytes (LARADAR_SPOOL_MAX_BYTES)')
        ->and(glob("{$spool}/ready/*"))->toHaveCount(2)
        ->and(glob("{$spool}/tmp/*"))->toBe([]);

    unlink(glob("{$spool}/ready/*")[0]);
    ageUsage($spool);
    $writer->measure();
    $writer->write("{}\n");

    expect(glob("{$spool}/ready/*"))->toHaveCount(2);
});

it('stops while the disk has too little free space', function (): void {
    $spool = "{$this->directory}/spool";
    $usage = new SpoolUsage($spool, SpoolUsage::DEFAULT_MAX_FILES, SpoolUsage::DEFAULT_MAX_BYTES);

    spoolWriter($spool)->write("{}\n");

    expect(fn () => (new SpoolWriter($spool, $usage, PHP_INT_MAX))->write("{}\n"))
        ->toThrow(RuntimeException::class, 'bytes free')
        ->and(glob("{$spool}/ready/*"))->toHaveCount(1)
        ->and(glob("{$spool}/tmp/*"))->toBe([]);

    (new SpoolWriter($spool, $usage, 0))->write("{}\n");

    expect(glob("{$spool}/ready/*"))->toHaveCount(2);
});

it('never measures the spool while writing', function (): void {
    $spool = "{$this->directory}/spool";
    $writer = spoolWriter($spool, maxFiles: 1);

    $writer->write("{}\n");

    expect("{$spool}/usage")->not->toBeFile();

    file_put_contents("{$spool}/usage", "ok\n");
    ageUsage($spool);
    $checkedAt = filemtime("{$spool}/usage");
    $writer->write("{}\n");
    clearstatcache();

    expect(filemtime("{$spool}/usage"))->toBe($checkedAt)
        ->and(file_get_contents("{$spool}/usage"))->toBe("ok\n");
});

it('writes when the host has disabled the function that reads free space', function (): void {
    $spool = "{$this->directory}/spool";

    $result = Process::run([
        PHP_BINARY, '-d', 'disable_functions=disk_free_space', __DIR__.'/two-users.php', 'write', $spool, '022', '1',
    ]);

    expect($result->output().$result->errorOutput())->toBe('')
        ->and($result->exitCode())->toBe(0)
        ->and(glob("{$spool}/ready/*"))->toHaveCount(1);
});

it('keeps to the limit when batches cannot be read', function (): void {
    $spool = "{$this->directory}/spool";
    $writer = spoolWriter($spool, maxFiles: 3);

    foreach (range(1, 3) as $ignored) {
        $writer->write("{}\n");
    }

    touch("{$spool}/batches");

    expect(fn () => $writer->measure())->toThrow(RuntimeException::class, 'Could not read')
        ->and(fn () => $writer->write("{}\n"))->toThrow(RuntimeException::class, 'limit of 3 files')
        ->and(glob("{$spool}/ready/*"))->toHaveCount(3);
});
