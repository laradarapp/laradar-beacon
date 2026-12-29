<?php

declare(strict_types=1);

use Laradar\Beacon\SpoolUsage;
use Laradar\Beacon\SpoolWriter;
use Laradar\Beacon\Tests\TestCase;

require_once __DIR__.'/functions.php';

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

/**
 * A writer for the spool at this path, with the default limits unless others are given.
 */
function spoolWriter(
    string $path,
    int $maxFiles = SpoolUsage::DEFAULT_MAX_FILES,
    int $maxBytes = SpoolUsage::DEFAULT_MAX_BYTES,
): SpoolWriter {
    return new SpoolWriter($path, new SpoolUsage($path, $maxFiles, $maxBytes));
}

/**
 * Let the last measurement of the spool be two minutes ago.
 */
function ageUsage(string $spool): void
{
    touch("{$spool}/usage", time() - 120);
}
