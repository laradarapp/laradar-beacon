<?php

declare(strict_types=1);

use Laradar\Beacon\SpoolUsage;

return [

    /*
     * Nothing is recorded or written unless this is true.
     */
    'enabled' => env('LARADAR_ENABLED', false),

    /*
     * The directory that laradar-watcher reads.
     */
    'spool' => storage_path('laradar'),

    /*
     * Recording pauses while the spool holds this many files, or this many bytes, until
     * laradar-watcher has made room.
     */
    'max_files' => (int) env('LARADAR_SPOOL_MAX_FILES', SpoolUsage::DEFAULT_MAX_FILES),
    'max_bytes' => (int) env('LARADAR_SPOOL_MAX_BYTES', SpoolUsage::DEFAULT_MAX_BYTES),

];
