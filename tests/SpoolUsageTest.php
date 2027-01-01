<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Laradar\Beacon\SpoolUsage;
use Laradar\Beacon\Tests\Fakes;

beforeEach(function (): void {
    $this->spool = "{$this->directory}/spool";

    foreach (['', '/tmp', '/ready', '/batches'] as $directory) {
        mkdir($this->spool.$directory);
    }
});

it('counts files in ready and batches towards the file limit', function (): void {
    fillSpool("{$this->spool}/ready", files: 2, bytes: 1);
    fillSpool("{$this->spool}/batches", files: 2, bytes: 1);

    expect(measured($this->spool, maxFiles: 4))->toBe('files')
        ->and(measured($this->spool, maxFiles: 5))->toBeNull();
});

it('counts files in ready and batches towards the size limit', function (): void {
    fillSpool("{$this->spool}/ready", files: 2, bytes: 100);
    fillSpool("{$this->spool}/batches", files: 1, bytes: 50);

    expect(measured($this->spool, maxBytes: 250))->toBe('bytes')
        ->and(measured($this->spool, maxBytes: 251))->toBeNull();
});

it('estimates the size of a large spool from a sample', function (): void {
    fillSpool("{$this->spool}/ready", files: 10_320, bytes: 100);

    expect(measured($this->spool, maxBytes: 1_032_000))->toBe('bytes')
        ->and(measured($this->spool, maxBytes: 1_032_001))->toBeNull()
        ->and(measured($this->spool, maxFiles: 10_320))->toBe('files')
        ->and(measured($this->spool, maxFiles: 10_321))->toBeNull();
});

it('treats a missing directory as empty', function (): void {
    rmdir("{$this->spool}/batches");

    expect(measured($this->spool, maxFiles: 1))->toBeNull()
        ->and(file_get_contents("{$this->spool}/usage"))->toBe("ok\n");
});

it('reads anything but a limit as no limit', function (?string $content): void {
    if ($content !== null) {
        file_put_contents("{$this->spool}/usage", $content);
    }

    expect((new SpoolUsage($this->spool, 1, 1))->reached())->toBeNull();
})->with(['missing' => null, 'empty' => '', 'ok' => "ok\n", 'unknown' => "inodes\n"]);

it('reads nothing but a file, and replaces what was in its place', function (string $kind): void {
    $usage = "{$this->spool}/usage";
    file_put_contents("{$this->directory}/outside", "files\n");
    // Reading a pipe would never end.
    $kind === 'a pipe' ? posix_mkfifo($usage, 0o600) : symlink("{$this->directory}/outside", $usage);
    fillSpool("{$this->spool}/ready", files: 1, bytes: 1);

    expect((new SpoolUsage($this->spool, 1, 1))->reached())->toBeNull();

    Fakes::$time = time() + 120;
    (new SpoolUsage($this->spool, 1, PHP_INT_MAX))->measure();

    expect(is_file($usage) && ! is_link($usage))->toBeTrue()
        ->and(file_get_contents($usage))->toBe("files\n")
        ->and(file_get_contents("{$this->directory}/outside"))->toBe("files\n");
})->with(['a pipe', 'a link']);

it('measures again after a minute', function (int $age, bool $measured): void {
    Fakes::$time = 1798539300;
    fillSpool("{$this->spool}/ready", files: 1, bytes: 1);
    file_put_contents("{$this->spool}/usage", "ok\n");
    touch("{$this->spool}/usage", Fakes::$time - $age);

    $usage = new SpoolUsage($this->spool, maxFiles: 1, maxBytes: PHP_INT_MAX);
    $usage->measure();

    expect($usage->reached())->toBe($measured ? 'files' : null);
})->with([
    'just now' => [0, false],
    '59 seconds' => [59, false],
    '60 seconds' => [60, true],
    '59 seconds ahead' => [-59, false],
    '60 seconds ahead' => [-60, true],
]);

it('writes the result for the group to read and leaves nothing in tmp', function (): void {
    $umask = umask(0o077);

    try {
        (new SpoolUsage($this->spool, 1, 1))->measure();
    } finally {
        umask($umask);
    }

    expect(fileperms("{$this->spool}/usage") & 0o7777)->toBe(0o640)
        ->and(glob("{$this->spool}/tmp/*"))->toBe([]);
});

it('repeats the previous result while it counts', function (string $previous): void {
    file_put_contents("{$this->spool}/usage", "{$previous}\n");
    ageUsage($this->spool);
    $claims = [];
    Fakes::$listing = function () use (&$claims): void {
        clearstatcache();
        $claims[] = [file_get_contents("{$this->spool}/usage"), filemtime("{$this->spool}/usage") > time() - 30];
    };

    (new SpoolUsage($this->spool, PHP_INT_MAX, PHP_INT_MAX))->measure();

    expect($claims)->toBe([["{$previous}\n", true], ["{$previous}\n", true]])
        ->and(file_get_contents("{$this->spool}/usage"))->toBe("ok\n");
})->with(['ok', 'files', 'bytes']);

it('counts once a minute whatever the clock of the file server', function (int $hostClock): void {
    Fakes::$time = time() + $hostClock;
    $counts = 0;
    Fakes::$listing = function () use (&$counts): void {
        $counts++;
    };

    foreach (range(1, 5) as $ignored) {
        (new SpoolUsage($this->spool, PHP_INT_MAX, PHP_INT_MAX))->measure();
    }

    expect($counts)->toBe(2);
})->with(['file server ahead' => -65, 'file server behind' => 65]);

it('ignores a clock that the application has frozen', function (): void {
    Carbon::setTestNow('2020-01-01 00:00:00');
    fillSpool("{$this->spool}/ready", files: 1, bytes: 1);

    expect(measured($this->spool, maxFiles: 2))->toBeNull();

    fillSpool("{$this->spool}/batches", files: 1, bytes: 1);
    $usage = new SpoolUsage($this->spool, 2, PHP_INT_MAX);
    $usage->measure();

    expect($usage->reached())->toBeNull();

    ageUsage($this->spool);
    $usage->measure();

    expect($usage->reached())->toBe('files');
});

it('counts what it can when a directory cannot be read', function (string $unreadable, string $readable): void {
    rmdir("{$this->spool}/{$unreadable}");
    touch("{$this->spool}/{$unreadable}");
    fillSpool("{$this->spool}/{$readable}", files: 3, bytes: 1);
    $usage = new SpoolUsage($this->spool, 3, PHP_INT_MAX);

    expect(fn () => $usage->measure())->toThrow(RuntimeException::class, "Could not read {$this->spool}/{$unreadable}")
        ->and($usage->reached())->toBe('files')
        ->and(file_get_contents("{$this->spool}/usage"))->toBe("files\n");
})->with([['batches', 'ready'], ['ready', 'batches']]);

it('relies on its own count when it cannot replace the usage file', function (string $stuck, int $files, ?string $reached): void {
    fillSpool("{$this->spool}/ready", $files, bytes: 1);
    file_put_contents("{$this->spool}/usage", "{$stuck}\n");
    ageUsage($this->spool);
    $usage = new SpoolUsage($this->spool, 3, PHP_INT_MAX);
    chmod($this->spool, 0o555);

    try {
        expect(fn () => $usage->measure())->toThrow(RuntimeException::class, 'Could not replace the usage file')
            ->and($usage->reached())->toBe($reached)
            ->and(file_get_contents("{$this->spool}/usage"))->toBe("{$stuck}\n")
            ->and(glob("{$this->spool}/tmp/*"))->toBe([]);

        // The same process counts again only after a minute.
        $usage->measure();
        expect($usage->reached())->toBe($reached);

        fillSpool("{$this->spool}/ready", 3, bytes: 1);
        Fakes::$time = time() + 60;
        expect(fn () => $usage->measure())->toThrow(RuntimeException::class)
            ->and($usage->reached())->toBe('files');
    } finally {
        chmod($this->spool, 0o755);
    }
})->with([
    'stuck at ok in a full spool' => ['ok', 3, 'files'],
    'stuck at a limit in an empty spool' => ['files', 0, null],
])->skip(fn (): bool => posix_getuid() === 0, 'Root may write to any directory.');

it('relies on its own count when it cannot store the result after its claim', function (): void {
    fillSpool("{$this->spool}/ready", files: 3, bytes: 1);
    Fakes::$listing = fn () => @rmdir("{$this->spool}/tmp");
    $usage = new SpoolUsage($this->spool, 3, PHP_INT_MAX);

    expect(fn () => $usage->measure())->toThrow(RuntimeException::class, 'Could not replace the usage file')
        ->and($usage->reached())->toBe('files')
        ->and(file_get_contents("{$this->spool}/usage"))->toBe("ok\n");
});

it('trusts the usage file again once it can be replaced', function (): void {
    mkdir("{$this->spool}/usage");
    touch("{$this->spool}/usage", time() - 120);
    fillSpool("{$this->spool}/ready", files: 1, bytes: 1);
    $usage = new SpoolUsage($this->spool, 1, PHP_INT_MAX);

    expect(fn () => $usage->measure())->toThrow(RuntimeException::class)
        ->and($usage->reached())->toBe('files');

    rmdir("{$this->spool}/usage");
    unlink("{$this->spool}/ready/0");
    Fakes::$time = time() + 60;
    $usage->measure();

    expect($usage->reached())->toBeNull()
        ->and(file_get_contents("{$this->spool}/usage"))->toBe("ok\n");
});

it('neither counts nor tries again for a minute when nothing can be written', function (): void {
    Fakes::$time = 1798539300;
    $counts = 0;
    Fakes::$listing = function () use (&$counts): void {
        $counts++;
    };
    $usage = new SpoolUsage($this->spool, PHP_INT_MAX, PHP_INT_MAX);
    rmdir("{$this->spool}/tmp");

    expect(fn () => $usage->measure())->toThrow(RuntimeException::class, 'Could not write to')
        ->and($counts)->toBe(0);

    mkdir("{$this->spool}/tmp");
    Fakes::$time += 59;
    $usage->measure();

    expect("{$this->spool}/usage")->not->toBeFile();

    Fakes::$time++;
    $usage->measure();

    expect("{$this->spool}/usage")->toBeFile();
});

/**
 * The limit reached according to a new measurement.
 */
function measured(string $spool, int $maxFiles = PHP_INT_MAX, int $maxBytes = PHP_INT_MAX): ?string
{
    @unlink("{$spool}/usage");
    $usage = new SpoolUsage($spool, $maxFiles, $maxBytes);
    $usage->measure();

    return $usage->reached();
}

function fillSpool(string $directory, int $files, int $bytes): void
{
    for ($file = 0; $file < $files; $file++) {
        file_put_contents("{$directory}/{$file}", str_repeat('x', $bytes));
    }
}
