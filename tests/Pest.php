<?php

declare(strict_types=1);

use Laradar\Beacon\SpoolUsage;
use Laradar\Beacon\SpoolWriter;
use Laradar\Beacon\Tests\TestCase;
use Symfony\Component\Finder\Finder;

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

/**
 * Every record in the spool.
 *
 * @return list<array<string, mixed>>
 */
function records(string $directory): array
{
    $lines = implode('', array_map(file_get_contents(...), glob("{$directory}/spool/ready/*.ndjson")));

    return $lines === '' ? [] : array_map(
        fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
        explode("\n", rtrim($lines, "\n")),
    );
}

/**
 * Everything in the spool, file names included, as raw bytes.
 */
function spoolBytes(string $directory): string
{
    $bytes = '';

    foreach (Finder::create()->files()->ignoreDotFiles(false)->in("{$directory}/spool") as $file) {
        $bytes .= $file->getFilename().$file->getContents();
    }

    return $bytes;
}
