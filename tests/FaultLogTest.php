<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Laradar\Beacon\FaultLog;
use Laradar\Beacon\Recorder;
use Laradar\Beacon\Tests\Fakes;

beforeEach(function (): void {
    $this->spool = "{$this->directory}/spool";
    Fakes::$time = strtotime('2026-12-29 12:00:10');
    mkdir("{$this->directory}/storage/framework", recursive: true);
    $this->app->useStoragePath("{$this->directory}/storage");
});

it('logs once a minute for every process that uses the spool', function (): void {
    (new FaultLog($this->spool))->report(spoolFault($this->spool));
    (new FaultLog($this->spool))->report(spoolFault($this->spool));

    expect($this->logLines())->toHaveCount(1);

    Fakes::$time = strtotime('2026-12-29 12:01:00');
    (new FaultLog($this->spool))->report(spoolFault($this->spool));

    expect($this->logLines())->toHaveCount(2);
});

it('counts the minutes in utc', function (): void {
    (new FaultLog($this->spool))->report(spoolFault($this->spool));

    $timezone = date_default_timezone_get();
    date_default_timezone_set('Asia/Kathmandu');

    try {
        (new FaultLog($this->spool))->report(spoolFault($this->spool));
    } finally {
        date_default_timezone_set($timezone);
    }

    expect($this->logLines())->toHaveCount(1);
});

it('keeps only the newest marker of its own spool', function (): void {
    $other = "{$this->directory}/other";
    (new FaultLog($other))->report(spoolFault($other));
    (new FaultLog($this->spool))->report(spoolFault($this->spool));

    Fakes::$time = strtotime('2026-12-29 12:01:00');
    (new FaultLog($this->spool))->report(spoolFault($this->spool));

    $others = $this->faultMarkers($other);
    array_map(rmdir(...), $others);

    expect($others)->toHaveCount(1)
        ->and($this->faultMarkers($this->spool))->toHaveCount(1)
        ->and($this->faultMarkers($this->spool)[0])->toEndWith('-202612291201');
});

it('ignores a clock that the application has frozen', function (): void {
    Carbon::setTestNow('2026-12-29 12:00:10');
    (new FaultLog($this->spool))->report(spoolFault($this->spool));

    Fakes::$time += 60;
    (new FaultLog($this->spool))->report(spoolFault($this->spool));

    expect($this->logLines())->toHaveCount(2);
});

it('creates nothing where a planted link points', function (): void {
    $marker = faultMarker($this->spool, '202612291200');
    symlink("{$this->directory}/down", $marker);

    try {
        (new FaultLog($this->spool))->report(spoolFault($this->spool));

        expect(is_link($marker))->toBeTrue()
            ->and(file_exists("{$this->directory}/down"))->toBeFalse();
    } finally {
        unlink($marker);
    }
});

it('logs once a minute although something else has the name of the marker', function (string $kind): void {
    foreach (['202612291200', '202612291201'] as $minute) {
        $marker = faultMarker($this->spool, $minute);
        $kind === 'a file' ? touch($marker) : symlink($this->directory, $marker);

        try {
            (new FaultLog($this->spool))->report(spoolFault($this->spool));
            (new FaultLog($this->spool))->report(spoolFault($this->spool));
        } finally {
            unlink($marker);
        }

        Fakes::$time += 60;
    }

    expect($this->logLines())->toHaveCount(2)
        ->and(scandir("{$this->directory}/storage/framework"))->toBe(['.', '..', basename($marker)]);
})->with(['a file', 'a link to a directory of this user']);

it('does not take the directory of another user for its marker', function (): void {
    // The root directory belongs to root, and no test can make one for somebody else.
    $isOwn = new ReflectionMethod(FaultLog::class, 'isOwn');

    expect($isOwn->invoke(new FaultLog($this->spool), '/'))->toBeFalse()
        ->and($isOwn->invoke(new FaultLog($this->spool), $this->directory))->toBeTrue();
})->skip(fn (): bool => posix_getuid() === 0, 'The root directory is that of root.');

it('deletes nothing but empty markers', function (): void {
    mkdir("{$this->directory}/victim");
    touch("{$this->directory}/file");
    $toDirectory = faultMarker($this->spool, '202612291156');
    $toFile = faultMarker($this->spool, '202612291157');
    $filled = faultMarker($this->spool, '202612291158');
    $foreign = faultMarker($this->spool, '2026');
    symlink("{$this->directory}/victim", $toDirectory);
    symlink("{$this->directory}/file", $toFile);
    mkdir($filled);
    touch("{$filled}/content");
    mkdir($foreign);
    mkdir(faultMarker($this->spool, '202612291159'));

    try {
        (new FaultLog($this->spool))->report(spoolFault($this->spool));

        expect($this->logLines())->toHaveCount(1)
            ->and("{$this->directory}/victim")->toBeDirectory()
            ->and("{$this->directory}/file")->toBeFile()
            ->and("{$filled}/content")->toBeFile()
            ->and($foreign)->toBeDirectory()
            ->and(faultMarker($this->spool, '202612291159'))->not->toBeDirectory();
    } finally {
        unlink($toDirectory);
        unlink($toFile);
        unlink("{$filled}/content");
    }
});

it('logs the message of the package itself', function (): void {
    (new FaultLog($this->spool))->report(spoolFault($this->spool));

    expect($this->logLines()[0])->toContain('Could not create spool');
});

it('logs only the class of any other fault', function (Throwable $fault, string $class): void {
    (new FaultLog($this->spool))->report($fault);

    expect($this->logLines())->toHaveCount(1)
        ->and($this->logLines()[0])->toContain("Laradar could not record: {$class}")->not->toContain('marker');
})->with([
    'another class' => [fn () => new LogicException('marker'), 'LogicException'],
    'thrown elsewhere' => [fn () => new RuntimeException('marker'), 'RuntimeException'],
    'anonymous' => [fn () => new class('marker') extends RuntimeException {}, 'RuntimeException@anonymous'],
]);

it('logs only the class of a fault that php raises in the package', function (): void {
    try {
        Recorder::encode(['path' => "/marker\xB1"]);
    } catch (JsonException $fault) {
        (new FaultLog($this->spool))->report($fault);
    }

    expect($this->logLines())->toHaveCount(1)
        ->and($this->logLines()[0])->toContain('JsonException')->not->toContain('Malformed');
});

/**
 * The path of the marker that remembers a minute for this spool.
 */
function faultMarker(string $spool, string $minute): string
{
    return sys_get_temp_dir().'/laradar-beacon-'.hash('xxh128', $spool).'-'.posix_geteuid()."-{$minute}";
}

/**
 * A fault that the package throws itself.
 */
function spoolFault(string $spool): RuntimeException
{
    if (! file_exists($spool)) {
        touch($spool);
    }

    try {
        spoolWriter($spool)->write("{}\n");
    } catch (RuntimeException $fault) {
        return $fault;
    }

    throw new LogicException('The spool works.');
}
