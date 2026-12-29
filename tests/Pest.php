<?php

declare(strict_types=1);

use Laradar\Beacon\Tests\TestCase;

pest()->extend(TestCase::class)->in(__DIR__);

/**
 * The content of a sample file from the format specification in tests/Formats.
 */
function formatFixture(string $name): string
{
    return file_get_contents(__DIR__."/Formats/fixtures/{$name}");
}

/**
 * One line of the sample chunk of request records, including its newline.
 */
function chunkLine(int $index): string
{
    return explode("\n", formatFixture('chunk-requests.ndjson'))[$index]."\n";
}
