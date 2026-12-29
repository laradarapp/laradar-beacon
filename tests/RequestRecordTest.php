<?php

declare(strict_types=1);

use Laradar\Beacon\RequestRecord;

it('writes a matched request exactly as the format specifies', function (): void {
    $record = new RequestRecord(
        timestamp: 1798539300123456,
        traceId: '01a2c14b-cd1b-7625-abea-c33c370e717e',
        executionId: '01a2c14b-cd1b-7017-8a33-862186644faa',
        duration: 48213,
        method: 'GET',
        domain: '',
        path: '/products/{product}',
        status: 200,
    );

    expect($record->toLine())->toBe(chunkLine(0));
});

it('writes an unmatched request exactly as the format specifies', function (): void {
    $record = new RequestRecord(
        timestamp: 1798539302623456,
        traceId: '01a2c14b-d6df-7f02-9a16-b5a8cdec9adc',
        executionId: '01a2c14b-d6df-74ad-a584-6f35da0f32ea',
        duration: 3904,
        method: 'GET',
        domain: '',
        path: '',
        status: 404,
    );

    expect($record->toLine())->toBe(chunkLine(2));
});

function chunkLine(int $index): string
{
    return explode("\n", formatFixture('chunk-requests.ndjson'))[$index]."\n";
}
