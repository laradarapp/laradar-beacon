<?php

declare(strict_types=1);

use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

const WATCH_SETTINGS = ['LARADAR_ENABLED' => false, 'LARADAR_URL' => 'https://laradar.example', 'LARADAR_TOKEN' => 'ldr_marker'];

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
 * Start `laradar:watch` in that application, optionally without the function that replaces the process.
 *
 * @param  list<string>  $arguments
 * @param  array<string, string|false>  $environment
 */
function watch(string $base, array $arguments = [], array $environment = [], bool $canReplace = true): InvokedProcess
{
    return Process::path($base)->timeout(30)->env([
        'APP_ENV' => 'production',
        'LOG_CHANNEL' => 'single',
        'APP_SECRET' => 'secret of the application',
        'LARADAR_WATCHER_BINARY' => dirname($base).'/watcher',
        ...WATCH_SETTINGS,
        ...$environment,
    ])->start([
        PHP_BINARY, '-d', 'display_errors=0', ...($canReplace ? [] : ['-d', 'disable_functions=pcntl_exec']),
        "{$base}/artisan", 'laradar:watch', ...$arguments,
    ]);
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

it('runs the watcher with the settings of the application, and nothing else of it', function (array $arguments, string $received, bool $canReplace): void {
    fakeWatcher($this->directory, 'echo "from the watcher"; exit 7');

    $result = watch($this->base, $arguments, canReplace: $canReplace)->wait();
    $environment = parse_ini_file("{$this->directory}/environment", scanner_mode: INI_SCANNER_RAW);

    expect($result->exitCode())->toBe(7)
        ->and(printed($result))->toBe("from the watcher\n")
        ->and(trim(file_get_contents("{$this->directory}/arguments")))->toBe($received)
        ->and($environment)->toMatchArray([
            'LARADAR_URL' => 'https://laradar.example',
            'LARADAR_TOKEN' => 'ldr_marker',
            'LARADAR_SPOOL' => "{$this->base}/storage/laradar",
        ])
        ->and($environment)->not->toHaveKeys(['APP_SECRET', 'APP_ENV']);
})->with([
    'in place of PHP' => [[], '', true],
    'beside PHP' => [[], '', false],
    'as a check' => [['--check'], 'check', true],
]);

it('replaces the process, so that a signal reaches the watcher itself', function (): void {
    fakeWatcher($this->directory, 'trap "exit 0" TERM; while :; do sleep 0.1; done');

    $process = watch($this->base);

    expect((int) awaitFile("{$this->directory}/pid"))->toBe($process->id());

    $process->signal(SIGTERM);

    expect($process->wait()->exitCode())->toBe(0);
});

it('leaves no watcher behind when PHP is stopped', function (int $signal): void {
    fakeWatcher($this->directory, "trap 'echo stopped >\"{$this->directory}/stopped\"; exit 0' TERM; while :; do sleep 0.1; done");

    $process = watch($this->base, canReplace: false);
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
    // What the command builds the configuration from.
    file_put_contents("{$this->base}/bootstrap/app.php", <<<'CODE'
        <?php return Illuminate\Foundation\Application::configure(dirname(__DIR__))
            ->withProviders([Laradar\Beacon\BeaconServiceProvider::class])->withExceptions()->create();
        CODE);
    console($this->base, ['config:cache'], [
        ...WATCH_SETTINGS, 'LARADAR_WATCHER_BINARY' => $this->binary,
    ])->run()->throw();

    watch($this->base, environment: ['LARADAR_URL' => 'https://new.example', 'LARADAR_TOKEN' => 'new', 'LARADAR_WATCHER_BINARY' => '/missing'])->wait()->throw();

    expect(parse_ini_file("{$this->directory}/environment", scanner_mode: INI_SCANNER_RAW))
        ->toMatchArray(['LARADAR_URL' => 'https://laradar.example', 'LARADAR_TOKEN' => 'ldr_marker']);
});

it('is not recorded while it runs, although commands are', function (bool $canReplace): void {
    fakeWatcher($this->directory, '');

    watch($this->base, environment: ['LARADAR_ENABLED' => 'true'], canReplace: $canReplace)->wait()->throw();

    expect("{$this->directory}/spool")->not->toBeDirectory();

    console($this->base, ['orders:export'])->run()->throw();

    expect(array_column(recordsOf($this->directory, 'command'), 'name'))->toBe(['orders:export']);
})->with([true, false]);

it('records with a token alone, unless it is turned off', function (array $environment, int $commands): void {
    console($this->base, ['orders:export'], ['LARADAR_ENABLED' => false, ...$environment])->run()->throw();

    expect(recordsOf($this->directory, 'command'))->toHaveCount($commands);
})->with([
    'nothing set' => [[], 0],
    'a token' => [['LARADAR_TOKEN' => 'ldr_marker'], 1],
    'an empty token' => [['LARADAR_TOKEN' => ''], 0],
    'a token, but turned off' => [['LARADAR_TOKEN' => 'ldr_marker', 'LARADAR_ENABLED' => 'false'], 0],
    'turned on without a token' => [['LARADAR_ENABLED' => 'true'], 1],
]);
