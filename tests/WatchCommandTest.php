<?php

declare(strict_types=1);

use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

const WATCH_SETTINGS = ['LARADAR_ENABLED' => false, 'LARADAR_URL' => 'https://laradar.example', 'LARADAR_TOKEN' => 'ldr_marker'];

const WATCH_PROXY = 'http://user:p%40ss@proxy.example:3128';

const WATCH_AUTHORITY = '/etc/ssl/own authority.pem';

// What the watcher is given only when it is set: the variable, its key in the configuration, and a value.
dataset('optional settings', [
    'the proxy' => ['LARADAR_PROXY', 'proxy', WATCH_PROXY],
    'the certificates' => ['LARADAR_CA_FILE', 'ca_file', WATCH_AUTHORITY],
]);

// The arguments of the command, those of the watcher, and the functions that PHP lacks.
dataset('ways to run the watcher', [
    'in place of PHP' => [[], '', ''],
    'beside PHP' => [[], '', 'pcntl_exec'],
    'as a check' => [['--check'], 'check', ''],
]);

beforeEach(function (): void {
    $this->base = consoleApplication($this->directory);
    $this->binary = "{$this->directory}/watcher";
});

/**
 * Put a script in the place of laradar-watcher, which first writes down how it was started.
 */
function fakeWatcher(string $directory, string $script): void
{
    file_put_contents("{$directory}/watcher", <<<SH
        #!/bin/sh
        env >"{$directory}/environment"
        echo "\$*" >"{$directory}/arguments"
        echo "\$\$" >"{$directory}/pid.tmp"
        mv "{$directory}/pid.tmp" "{$directory}/pid"
        {$script}
        SH);
    chmod("{$directory}/watcher", 0o755);
}

/**
 * Start `laradar:watch` in that application, optionally in a PHP without some functions.
 *
 * @param  list<string>  $arguments
 * @param  array<string, string|false>  $environment
 */
function watch(string $base, array $arguments = [], array $environment = [], string $without = ''): InvokedProcess
{
    return Process::path($base)->timeout(30)->env([
        'APP_ENV' => 'production',
        'LOG_CHANNEL' => 'single',
        'APP_SECRET' => 'secret of the application',
        'LARADAR_WATCHER_BINARY' => dirname($base).'/watcher',
        ...WATCH_SETTINGS,
        ...$environment,
    ])->start([
        PHP_BINARY, '-d', 'display_errors=0', '-d', "disable_functions={$without}",
        "{$base}/artisan", 'laradar:watch', ...$arguments,
    ]);
}

/**
 * Cache the configuration of that application, with these settings.
 *
 * @param  array<string, string|false>  $environment
 */
function cacheConfiguration(string $base, array $environment): void
{
    // What the command builds the configuration from.
    file_put_contents("{$base}/bootstrap/app.php", <<<'CODE'
        <?php return Illuminate\Foundation\Application::configure(dirname(__DIR__))
            ->withProviders([Laradar\Beacon\BeaconServiceProvider::class])->withExceptions()->create();
        CODE);
    console($base, ['config:cache'], [...WATCH_SETTINGS, ...$environment])->run()->throw();
}

/**
 * @return array<string, string>
 */
function receivedEnvironment(string $directory): array
{
    return parse_ini_file("{$directory}/environment", scanner_mode: INI_SCANNER_RAW);
}

function awaitFile(string $path): string
{
    for ($waited = 0; $waited < 100 && ! is_file($path); $waited++) {
        usleep(100_000);
    }

    return trim(file_get_contents($path));
}

function printed(ProcessResult $result): string
{
    return $result->output().$result->errorOutput();
}

it('runs the watcher with the settings of the application, and nothing else of it', function (array $arguments, string $received, string $without): void {
    fakeWatcher($this->directory, 'echo "from the watcher"; exit 7');

    $result = watch($this->base, $arguments, without: $without)->wait();
    $environment = receivedEnvironment($this->directory);

    expect($result->exitCode())->toBe(7)
        ->and(printed($result))->toBe("from the watcher\n")
        ->and(trim(file_get_contents("{$this->directory}/arguments")))->toBe($received)
        ->and($environment)->toMatchArray([
            'LARADAR_URL' => 'https://laradar.example',
            'LARADAR_TOKEN' => 'ldr_marker',
            'LARADAR_SPOOL' => "{$this->base}/storage/laradar",
        ])
        ->and($environment)->not->toHaveKeys(['APP_SECRET', 'APP_ENV']);
})->with('ways to run the watcher');

it('gives the watcher an optional setting in its environment alone', function (string $variable, string $key, string $value, array $arguments, string $received, string $without): void {
    fakeWatcher($this->directory, 'echo "from the watcher"');

    $result = watch($this->base, $arguments, [$variable => $value], $without)->wait()->throw();

    expect(receivedEnvironment($this->directory))->toMatchArray([$variable => $value])
        ->and(trim(file_get_contents("{$this->directory}/arguments")))->toBe($received)
        ->and(printed($result))->toBe("from the watcher\n");
})->with('optional settings')->with('ways to run the watcher');

it('gives the watcher no optional setting that is not set', function (string $variable, string $key, string $value, string|false $unset): void {
    fakeWatcher($this->directory, '');

    watch($this->base, environment: [
        $variable => $unset, 'HTTPS_PROXY' => WATCH_PROXY, 'https_proxy' => WATCH_PROXY, 'ALL_PROXY' => WATCH_PROXY,
    ])->wait()->throw();

    expect(receivedEnvironment($this->directory))
        ->toHaveKey('LARADAR_URL')
        ->not->toHaveKey($variable)
        ->not->toContain(WATCH_PROXY);
})->with('optional settings')->with(['not set' => false, 'empty' => '']);

it('says when an optional setting is not text', function (string $variable, string $key, string $value): void {
    fakeWatcher($this->directory, '');
    mkdir("{$this->base}/config");
    file_put_contents("{$this->base}/config/laradar-beacon.php", "<?php return ['{$key}' => ['{$value}']];");

    $result = watch($this->base)->wait();

    expect($result->exitCode())->toBe(1)
        ->and(printed($result))->toStartWith("{$variable} is not text. Correct \"{$key}\" in")->not->toContain($value)
        ->and(substr_count(printed($result), "\n"))->toBe(1)
        ->and("{$this->directory}/pid")->not->toBeFile();
})->with('optional settings');

it('replaces the process, so that a signal reaches the watcher itself', function (): void {
    fakeWatcher($this->directory, 'trap "exit 0" TERM; while :; do sleep 0.1; done');

    $process = watch($this->base);

    expect((int) awaitFile("{$this->directory}/pid"))->toBe($process->id());

    $process->signal(SIGTERM);

    expect($process->wait()->exitCode())->toBe(0);
});

it('leaves no watcher behind when PHP is stopped', function (int $signal): void {
    fakeWatcher($this->directory, "trap 'echo stopped >\"{$this->directory}/stopped\"; exit 0' TERM; while :; do sleep 0.1; done");

    $process = watch($this->base, without: 'pcntl_exec');
    $watcher = (int) awaitFile("{$this->directory}/pid");

    expect($watcher)->not->toBe($process->id())
        ->and(posix_kill($watcher, 0))->toBeTrue();

    posix_kill($process->id(), $signal);

    expect(awaitFile("{$this->directory}/stopped"))->toBe('stopped');

    for ($waited = 0; $waited < 50 && posix_kill($watcher, 0); $waited++) {
        usleep(100_000);
    }

    expect(posix_kill($watcher, 0))->toBeFalse();
})->with(['told to stop' => SIGTERM, 'killed' => SIGKILL]);

it('says which setting is missing', function (string $variable): void {
    fakeWatcher($this->directory, '');

    foreach ([false, ''] as $missing) {
        $result = watch($this->base, environment: [$variable => $missing])->wait();

        expect($result->exitCode())->toBe(1)
            ->and(printed($result))->toContain("{$variable} is not set.")->not->toContain('ldr_marker')
            ->and("{$this->directory}/pid")->not->toBeFile();
    }
})->with(['LARADAR_URL', 'LARADAR_TOKEN']);

it('says when the program cannot be run', function (): void {
    file_put_contents($this->binary, "\0not a program");
    chmod($this->binary, 0o755);

    $result = watch($this->base)->wait();

    expect($result->exitCode())->toBe(1)
        ->and(printed($result))->toContain("Could not run {$this->binary}: ")->not->toContain('ldr_marker');
});

it('uses the cached configuration', function (): void {
    fakeWatcher($this->directory, '');
    cacheConfiguration($this->base, [
        'LARADAR_WATCHER_BINARY' => $this->binary, 'LARADAR_PROXY' => WATCH_PROXY, 'LARADAR_CA_FILE' => WATCH_AUTHORITY,
    ]);

    watch($this->base, environment: [
        'LARADAR_URL' => 'https://new.example', 'LARADAR_TOKEN' => 'new', 'LARADAR_WATCHER_BINARY' => '/missing',
        'LARADAR_PROXY' => 'http://new.example:1', 'LARADAR_CA_FILE' => '/new.pem',
    ])->wait()->throw();

    expect(receivedEnvironment($this->directory))->toMatchArray([
        'LARADAR_URL' => 'https://laradar.example', 'LARADAR_TOKEN' => 'ldr_marker', 'LARADAR_PROXY' => WATCH_PROXY, 'LARADAR_CA_FILE' => WATCH_AUTHORITY,
    ]);
});

it('runs with a configuration that was cached before there was an optional setting', function (string $variable, string $key, string $value): void {
    fakeWatcher($this->directory, '');
    cacheConfiguration($this->base, ['LARADAR_WATCHER_BINARY' => $this->binary]);

    $cache = "{$this->base}/bootstrap/cache/config.php";
    $configuration = require $cache;
    expect($configuration['laradar-beacon'])->toHaveKey($key);
    unset($configuration['laradar-beacon'][$key]);
    file_put_contents($cache, '<?php return '.var_export($configuration, true).';');

    $result = watch($this->base, environment: [$variable => $value])->wait()->throw();

    expect(printed($result))->toBe('')
        ->and(receivedEnvironment($this->directory))->toHaveKey('LARADAR_URL')->not->toHaveKey($variable);
})->with('optional settings');

// Beside PHP, because a process that is replaced never gets to write a record, whatever the package decides.
it('is not recorded, although commands are', function (): void {
    fakeWatcher($this->directory, '');

    watch($this->base, without: 'pcntl_exec')->wait()->throw();

    expect(records($this->directory))->toBe([]);

    console($this->base, ['orders:export'])->run()->throw();

    expect(array_column(recordsOf($this->directory, 'command'), 'name'))->toBe(['orders:export']);
});

it('creates the spool before the watcher looks for it', function (array $arguments): void {
    fakeWatcher($this->directory, 'ls -A "$LARADAR_SPOOL"');

    $result = watch($this->base, $arguments)->wait()->throw();
    $spool = "{$this->base}/storage/laradar";

    expect(explode("\n", trim(printed($result))))->toBe(['.gitignore', 'ready', 'tmp']);

    foreach (['', '/ready', '/tmp'] as $directory) {
        expect(fileperms($spool.$directory) & 0o777)->toBe(0o770);
    }
})->with(['the worker' => [[]], 'a check' => [['--check']]]);

it('closes an existing spool to other users, unless it only checks', function (array $arguments, int $mode): void {
    fakeWatcher($this->directory, '');
    $spool = "{$this->base}/storage/laradar";

    foreach (['', '/ready', '/tmp', '/batches'] as $directory) {
        mkdir($spool.$directory);
        chmod($spool.$directory, 0o775);
    }

    watch($this->base, $arguments)->wait()->throw();
    clearstatcache();

    foreach (['', '/ready', '/tmp', '/batches'] as $directory) {
        expect(fileperms($spool.$directory) & 0o777)->toBe($mode);
    }
})->with(['the worker' => [[], 0o770], 'a check' => [['--check'], 0o775]]);

it('leaves a spool open that other users write to, and says how to close it', function (): void {
    fakeWatcher($this->directory, '');
    $spool = "{$this->base}/storage/laradar";

    foreach (['' => 0o755, '/ready' => 0o777, '/tmp' => 0o777] as $directory => $mode) {
        mkdir($spool.$directory);
        chmod($spool.$directory, $mode);
    }

    $result = watch($this->base)->wait()->throw();
    clearstatcache();

    expect(fileperms($spool) & 0o777)->toBe(0o755)
        ->and(substr_count($result->output().$result->errorOutput(), "sudo find '{$spool}' -type d -exec chmod 2770 {} +"))->toBe(1);
});

it('says so when it cannot create the spool', function (): void {
    fakeWatcher($this->directory, '');
    file_put_contents("{$this->base}/storage/laradar", '');

    $result = watch($this->base)->wait();

    expect($result->exitCode())->toBe(1)
        ->and(printed($result))->toBe("Could not create laradar in {$this->base}/storage.\n")
        ->and("{$this->directory}/pid")->not->toBeFile();
});

it('says that recording is off, and runs all the same', function (array $arguments, array $environment, ?string $configuration): void {
    fakeWatcher($this->directory, 'exit 7');

    if ($configuration !== null) {
        mkdir("{$this->base}/config");
        file_put_contents("{$this->base}/config/laradar-beacon.php", "<?php return ['enabled' => {$configuration}];");
    }

    $result = watch($this->base, $arguments, $environment)->wait();

    expect($result->exitCode())->toBe(7)
        ->and(printed($result))->toStartWith('Recording is off in the configuration')->toContain('set LARADAR_ENABLED=true')
        ->and(substr_count(printed($result), "\n"))->toBe(1);
})->with(['the worker' => [[]], 'a check' => [['--check']]])->with([
    'turned off' => [['LARADAR_ENABLED' => 'false'], null],
    'an older copy of the configuration file' => [[], "env('LARADAR_ENABLED', false)"],
]);

it('says when PHP may not start a program', function (array $arguments, string $without): void {
    fakeWatcher($this->directory, '');

    $result = watch($this->base, $arguments, without: $without)->wait();

    expect($result->exitCode())->toBe(1)
        ->and(printed($result))->toContain('the function proc_open is disabled')
        ->and("{$this->directory}/pid")->not->toBeFile();
})->with([
    'the worker' => [[], 'pcntl_exec,proc_open'],
    'a check' => [['--check'], 'proc_open'],
]);

it('records with a token alone, unless it is turned off', function (array $environment, int $commands): void {
    console($this->base, ['orders:export'], ['LARADAR_ENABLED' => false, ...$environment])->run()->throw();

    expect(recordsOf($this->directory, 'command'))->toHaveCount($commands);
})->with([
    'nothing set' => [[], 0],
    'a token' => [['LARADAR_TOKEN' => 'ldr_marker'], 1],
    'an empty token' => [['LARADAR_TOKEN' => ''], 0],
    'a token, and an empty line' => [['LARADAR_TOKEN' => 'ldr_marker', 'LARADAR_ENABLED' => ''], 1],
    'a token, but turned off' => [['LARADAR_TOKEN' => 'ldr_marker', 'LARADAR_ENABLED' => 'false'], 0],
    'turned on without a token' => [['LARADAR_ENABLED' => 'true'], 1],
]);
