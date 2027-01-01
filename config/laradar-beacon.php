<?php

declare(strict_types=1);

use Laradar\Beacon\BeaconServiceProvider;
use Laradar\Beacon\SpoolUsage;

return [

    /*
     * Nothing is recorded or written unless this is true. While LARADAR_ENABLED is not set or empty, it is once there
     * is a token. Anything but true, 1, false and 0 is a mistake, which counts as false.
     */
    'enabled' => BeaconServiceProvider::isEnabled(env('LARADAR_ENABLED'), env('LARADAR_TOKEN')),

    /*
     * The address of the Laradar server and the token of the environment, for `php artisan laradar:watch` alone.
     */
    'url' => env('LARADAR_URL'),
    'token' => env('LARADAR_TOKEN'),

    /*
     * The HTTP proxy through which this host reaches the Laradar server, for the same command. Without it, the
     * connection is direct. It may hold a password.
     */
    'proxy' => env('LARADAR_PROXY'),

    /*
     * The full path of a PEM file with the certificate of your own authority, for the same command. It is trusted in
     * addition to the public ones. Only needed if no public authority signed the certificate of the Laradar server.
     */
    'ca_file' => env('LARADAR_CA_FILE'),

    /*
     * The full path of a laradar-watcher that you installed yourself. Without it, the command downloads one.
     */
    'watcher_binary' => env('LARADAR_WATCHER_BINARY'),

    /*
     * The directory that laradar-watcher reads.
     */
    'spool' => storage_path('laradar'),

    /*
     * Recording pauses while the spool holds this many files, or this many bytes, until
     * laradar-watcher has made room. Anything but a plain number gives the default.
     */
    'max_files' => SpoolUsage::limit(env('LARADAR_SPOOL_MAX_FILES'), SpoolUsage::DEFAULT_MAX_FILES),
    'max_bytes' => SpoolUsage::limit(env('LARADAR_SPOOL_MAX_BYTES'), SpoolUsage::DEFAULT_MAX_BYTES),

    /*
     * The lowest level of log lines that are recorded.
     */
    'log_level' => env('LARADAR_LOG_LEVEL', 'debug'),

    /*
     * Record types that are never recorded, separated by commas: request, query, outgoing_request,
     * exception, cache_event, log, user, queued_job, job_attempt, command, scheduled_task, mail and
     * notification. What happens in a request, job, command or task is recorded even if that itself is not.
     */
    'ignore' => env('LARADAR_IGNORE', ''),

    /*
     * The share of requests, queued jobs, commands and scheduled tasks that are recorded, each from 0 to 1.
     * Of the others nothing at all is recorded, exceptions included. Anything else counts as 1.
     */
    'sample_requests' => env('LARADAR_SAMPLE_REQUESTS', 1),
    'sample_jobs' => env('LARADAR_SAMPLE_JOBS', 1),
    'sample_commands' => env('LARADAR_SAMPLE_COMMANDS', 1),
    'sample_scheduled_tasks' => env('LARADAR_SAMPLE_SCHEDULED_TASKS', 1),

    /*
     * What this server is called in Laradar. Without a name it is the name of the host.
     */
    'server_name' => env('LARADAR_SERVER_NAME'),

    /*
     * More names of secret keys, separated by commas. In the context of a log line, the value of every key
     * whose name contains one of them is replaced. Common names such as password and token always count.
     */
    'redact' => env('LARADAR_REDACT', ''),

    /*
     * The attributes of the user model that hold the name and the username. Without the second one,
     * the username is the email attribute or else the username attribute.
     */
    'user_name_attribute' => env('LARADAR_USER_NAME_ATTRIBUTE', 'name'),
    'user_username_attribute' => env('LARADAR_USER_USERNAME_ATTRIBUTE', ''),

];
