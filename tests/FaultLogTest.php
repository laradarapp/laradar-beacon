<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Laradar\Beacon\FaultLog;
use Laradar\Beacon\RequestRecord;

beforeEach(function (): void {
    $this->spool = "{$this->directory}/spool";
    Carbon::setTestNow('2026-12-29 12:00:10');
});

it('logs once a minute for every process that uses the spool', function (): void {
    (new FaultLog($this->spool))->report(spoolFault($this->spool));
    (new FaultLog($this->spool))->report(spoolFault($this->spool));

    expect($this->logLines())->toHaveCount(1);

    Carbon::setTestNow('2026-12-29 12:01:00');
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

    Carbon::setTestNow('2026-12-29 12:01:00');
    (new FaultLog($this->spool))->report(spoolFault($this->spool));

    $others = $this->faultMarkers($other);
    array_map(unlink(...), $others);

    expect($others)->toHaveCount(1)
        ->and($this->faultMarkers($this->spool))->toHaveCount(1)
        ->and($this->faultMarkers($this->spool)[0])->toEndWith('-202612291201');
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
    $record = new RequestRecord(1, 'trace', 'execution', 1, 'GET', '', "/marker\xB1", 200);

    try {
        $record->toLine();
    } catch (JsonException $fault) {
        (new FaultLog($this->spool))->report($fault);
    }

    expect($this->logLines())->toHaveCount(1)
        ->and($this->logLines()[0])->toContain('JsonException')->not->toContain('Malformed');
});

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
