<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel as ConsoleKernelContract;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Process;
use Laradar\Beacon\Redactor;
use Laradar\Beacon\SpoolUsage;
use Laradar\Beacon\SpoolWriter;
use Laradar\Beacon\Tests\TestCase;
use Symfony\Component\Finder\Finder;

require_once __DIR__.'/functions.php';

/** The tables of Laravel's database queue, for SQLite. */
const QUEUE_TABLES = <<<'SQL'
    create table jobs (id integer primary key autoincrement, queue text, payload text, attempts integer, reserved_at integer, available_at integer, created_at integer);
    create table failed_jobs (id integer primary key autoincrement, uuid text, connection text, queue text, payload text, exception text, failed_at text);
    SQL;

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
 * Every record of one type in the spool.
 *
 * @return list<array<string, mixed>>
 */
function recordsOf(string $directory, string $type): array
{
    return array_values(array_filter(records($directory), fn (array $record): bool => $record['type'] === $type));
}

/**
 * The names of a type's fields and the PHP type of each, from the first sample in the chunks of the format specification.
 *
 * @return array<string, string>
 */
function specifiedTypes(string $type): array
{
    foreach (explode("\n", formatFixture('chunk-all-types.ndjson').formatFixture('chunk-background.ndjson')) as $line) {
        $record = (array) json_decode($line);

        if ($record['type'] === $type) {
            return array_map(gettype(...), $record);
        }
    }
}

/**
 * Use an empty SQLite database in memory as the application's only database.
 */
function useDatabase(): void
{
    config(['database.default' => 'memory', 'database.connections.memory' => ['driver' => 'sqlite', 'database' => ':memory:']]);
}

/**
 * The same, and queue jobs in it.
 */
function useDatabaseQueue(): void
{
    useDatabase();
    config(['queue.default' => 'database', 'queue.connections.database.connection' => null, 'queue.failed.database' => 'memory']);

    DB::unprepared(QUEUE_TABLES);
}

/**
 * The trace id in the payload of a queued job.
 */
function tracedId(string $payload): string
{
    return unserialize(json_decode($payload, true)['illuminate:log:context']['hidden']['laradar_trace_id']);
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

/**
 * Handle one request in a process of its own. Gives what that process printed.
 *
 * @param  array<string, string>  $environment
 */
function endFatally(string $directory, string $uri, bool $enabled = true, array $environment = [], string $memoryLimit = '128M'): string
{
    $base = "{$directory}/application";

    foreach (['bootstrap/cache', 'storage/logs', 'storage/framework/views'] as $path) {
        (new Filesystem)->ensureDirectoryExists("{$base}/{$path}");
    }

    file_put_contents("{$base}/declared-twice.php", "<?php\n\nfunction declared_twice() {}\nfunction declared_twice() {}\n");

    return Process::env([
        'APP_ENV' => 'production',
        'APP_DEBUG' => 'false',
        'APP_RUNNING_IN_CONSOLE' => 'false',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => ':memory:',
        'LOG_CHANNEL' => 'single',
        'LARADAR_ENABLED' => $enabled ? 'true' : 'false',
        ...$environment,
    ])->run([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-d', "memory_limit={$memoryLimit}", __DIR__.'/fatal.php', $base, $uri])->output();
}

/**
 * Make the application of tests/console.php, whose spool is then the test's own.
 */
function consoleApplication(string $directory): string
{
    $base = "{$directory}/application";

    foreach (['bootstrap/cache', 'storage/logs', 'storage/framework/views', 'storage/framework/cache/data'] as $path) {
        (new Filesystem)->ensureDirectoryExists("{$base}/{$path}");
    }

    (new PDO("sqlite:{$base}/database.sqlite"))->exec(QUEUE_TABLES);
    file_put_contents("{$base}/artisan", '<?php require '.var_export(__DIR__.'/console.php', true).';');
    symlink("{$base}/storage/laradar", "{$directory}/spool");

    return $base;
}

/**
 * Wait for this many records of a type, which another process writes.
 *
 * @return list<array<string, mixed>>
 */
function awaitRecords(string $directory, string $type, int $count): array
{
    for ($waited = 0; $waited < 300 && count(recordsOf($directory, $type)) < $count; $waited++) {
        usleep(100_000);
    }

    return recordsOf($directory, $type);
}

/**
 * A process that runs one command line of that application.
 *
 * @param  list<string>  $arguments
 * @param  array<string, string>  $environment
 */
function console(string $base, array $arguments, array $environment = []): PendingProcess
{
    return Process::path($base)->timeout(60)->env([
        'APP_ENV' => 'production',
        'APP_DEBUG' => 'false',
        'CACHE_STORE' => 'file',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => "{$base}/database.sqlite",
        'LOG_CHANNEL' => 'single',
        'QUEUE_CONNECTION' => 'database',
        'LARADAR_ENABLED' => 'true',
        ...$environment,
    ])->command([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', "{$base}/artisan", ...$arguments]);
}

/**
 * Run commands as the `artisan` file does, with the events that Laravel leaves out in unit tests.
 */
function useConsoleKernel(): ConsoleKernel
{
    $kernel = (new ConsoleKernel(app(), app('events')))->rerouteSymfonyCommandEvents();
    app()->instance(ConsoleKernelContract::class, $kernel);
    Facade::clearResolvedInstance(ConsoleKernelContract::class);

    return $kernel;
}

/**
 * The names of context keys that a redactor remembers, and whether each is secret.
 *
 * @return array<string, bool>
 */
function rememberedNames(Redactor $redactor): array
{
    return (new ReflectionProperty($redactor, 'remembered'))->getValue($redactor);
}
