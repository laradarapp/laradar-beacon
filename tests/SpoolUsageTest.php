<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Laradar\Beacon\SpoolUsage;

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

it('measures again after a minute', function (int $age, bool $measured): void {
    $now = Carbon::createFromTimestampUTC(1798539300);
    Carbon::setTestNow($now);
    fillSpool("{$this->spool}/ready", files: 1, bytes: 1);
    file_put_contents("{$this->spool}/usage", "ok\n");
    touch("{$this->spool}/usage", $now->getTimestamp() - $age);

    $usage = new SpoolUsage($this->spool, maxFiles: 1, maxBytes: PHP_INT_MAX);
    $usage->measure();

    expect($usage->reached())->toBe($measured ? 'files' : null);
})->with([
    'just now' => [0, false],
    '59 seconds' => [59, false],
    '60 seconds' => [60, true],
    'in the future' => [-3600, true],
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

    // The count fails, so what the claim wrote is still there.
    rmdir("{$this->spool}/batches");
    touch("{$this->spool}/batches");

    expect(fn () => (new SpoolUsage($this->spool, PHP_INT_MAX, PHP_INT_MAX))->measure())
        ->toThrow(RuntimeException::class, 'Could not read');

    clearstatcache();

    expect(file_get_contents("{$this->spool}/usage"))->toBe("{$previous}\n")
        ->and(filemtime("{$this->spool}/usage"))->toBeGreaterThan(time() - 30)
        ->and(glob("{$this->spool}/tmp/*"))->toBe([]);
})->with(['ok', 'files', 'bytes']);

it('does not try again for a minute when it cannot claim the check', function (): void {
    $now = Carbon::createFromTimestampUTC(1798539300);
    Carbon::setTestNow($now);
    $usage = new SpoolUsage($this->spool, PHP_INT_MAX, PHP_INT_MAX);
    rmdir("{$this->spool}/tmp");

    expect(fn () => $usage->measure())->toThrow(RuntimeException::class, 'Could not replace the usage file');

    mkdir("{$this->spool}/tmp");
    Carbon::setTestNow($now->addSeconds(59));
    $usage->measure();

    expect("{$this->spool}/usage")->not->toBeFile();

    Carbon::setTestNow($now->addSecond());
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
