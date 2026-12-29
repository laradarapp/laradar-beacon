<?php

declare(strict_types=1);

return [

    /*
     * Nothing is recorded or written unless this is true.
     */
    'enabled' => env('LARADAR_ENABLED', false),

    /*
     * The directory that laradar-watcher reads.
     */
    'spool' => storage_path('laradar'),

];
