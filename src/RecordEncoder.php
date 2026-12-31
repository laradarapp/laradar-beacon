<?php

declare(strict_types=1);

namespace Laradar\Beacon;

/**
 * Encodes its records only when they are written, which for most requests is after the response.
 *
 * Until then a record is an array of plain values alone: nothing that can change, or that keeps an object of the
 * application alive. Making it safe is up to the encoder, and may wait as well, unless the outcome could be another one
 * by then. An array takes less than half the time of an object.
 */
interface RecordEncoder
{
    /**
     * The record as a line of a chunk, including its newline.
     *
     * @param  array<int, mixed>  $record  As it was given to Recorder::keep(): this encoder, and what it needs
     * @param  string  $caller  What the line ends with to say which execution made it, for Recorder::line()
     */
    public function line(array $record, string $traceId, string $executionId, string $caller): string;
}
