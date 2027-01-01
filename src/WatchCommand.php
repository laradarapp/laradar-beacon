<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;

use function function_exists;
use function is_resource;
use function is_scalar;
use function is_string;

/**
 * Runs laradar-watcher as the user of the application, with the settings of the application.
 *
 * The settings reach it as environment variables alone. The command line of a process can be read by every user
 * of the machine. It gets no other variables, because those of the application may hold more secrets.
 */
#[AsCommand(name: 'laradar:watch', description: 'Send what was recorded to Laradar, until stopped')]
final class WatchCommand extends Command
{
    /**
     * Runs the program, and stops it once the other end of descriptor 3 is closed. That happens when this process ends,
     * for whatever reason, so the program is never left behind and needs no signal handlers in PHP.
     */
    private const string SUPERVISE = <<<'SH'
        "$@" 3<&- &
        watcher=$!
        { read -r _ <&3; kill -TERM "$watcher"; } 2>/dev/null &
        guard=$!
        wait "$watcher"
        status=$?
        kill "$guard" 2>/dev/null
        exit "$status"
        SH;

    protected $signature = 'laradar:watch {--check : Test the address, the token and the spool, and end}';

    protected $description = 'Send what was recorded to Laradar, until stopped';

    public function handle(WatcherBinary $binary): int
    {
        try {
            $environment = [
                'LARADAR_URL' => $this->setting('url'),
                'LARADAR_TOKEN' => $this->setting('token'),
                'LARADAR_SPOOL' => config('laradar-beacon.spool'),
            ];

            // Optional, and missing in a configuration that was cached before an update. The watcher judges the value.
            foreach (['LARADAR_PROXY' => 'proxy', 'LARADAR_CA_FILE' => 'ca_file'] as $variable => $name) {
                $value = config("laradar-beacon.{$name}");

                if ($value !== null && ! is_scalar($value)) {
                    throw new RuntimeException("{$variable} is not text. Correct \"{$name}\" in the published configuration file, and if the configuration is cached, run \"php artisan optimize\" again.");
                }

                if ((string) $value !== '') {
                    $environment[$variable] = (string) $value;
                }
            }

            $path = $binary->path(config('laradar-beacon.watcher_binary'));

            // The watcher only waits for the spool. Before the first record there is none yet.
            $spool = new SpoolWriter($environment['LARADAR_SPOOL'], new SpoolUsage(
                $environment['LARADAR_SPOOL'],
                SpoolUsage::DEFAULT_MAX_FILES,
                SpoolUsage::DEFAULT_MAX_BYTES,
            ));
            $spool->prepare();

            if (! $this->option('check') && ! $spool->close()) {
                $this->warn("Every user of this machine can write to the spool {$environment['LARADAR_SPOOL']}, so its modes were left as they are. Once every user that writes to it is in one group, close it: sudo find '{$environment['LARADAR_SPOOL']}' -type d -exec chmod 2770 {} +");
            }
        } catch (RuntimeException $problem) {
            $this->error($problem->getMessage());

            return self::FAILURE;
        }

        if (config('laradar-beacon.enabled') !== true) {
            $this->warn('Recording is off in the configuration, so nothing new will be sent. To turn it on, set LARADAR_ENABLED=true in .env, and if the configuration is cached, run "php artisan optimize" again.');
        }

        if ($this->option('check')) {
            return $this->supervise([$path, 'check'], $environment);
        }

        // In place of this process, so that signals and the exit code pass between the watcher and whatever runs this.
        if (function_exists('pcntl_exec')) {
            @pcntl_exec($path, [], $environment);

            $this->error("Could not run {$path}: ".pcntl_strerror(pcntl_get_last_error()).'.');

            return self::FAILURE;
        }

        return $this->supervise([$path], $environment);
    }

    private function setting(string $name): string
    {
        $value = config("laradar-beacon.{$name}");

        if (! is_string($value) || $value === '') {
            throw new RuntimeException('LARADAR_'.strtoupper($name).' is not set. Set it in .env, and if the configuration is cached, run "php artisan optimize" again.');
        }

        return $value;
    }

    /**
     * Run a program beside this process, with the same output, and give its exit code.
     *
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     */
    private function supervise(array $command, array $environment): int
    {
        // A host may disable the function, which removes it.
        if (! function_exists('proc_open')) {
            $this->error('PHP may not start a program here: the function proc_open is disabled. Allow it for the command line, or run laradar-watcher as a service of its own.');

            return self::FAILURE;
        }

        $process = @proc_open(['/bin/sh', '-c', self::SUPERVISE, 'laradar:watch', ...$command], [3 => ['pipe', 'r']], $pipes, null, $environment);

        if (! is_resource($process)) {
            $this->error("Could not run {$command[0]}.");

            return self::FAILURE;
        }

        // proc_close() would close the pipe first, and with it stop the program.
        while (($status = proc_get_status($process))['running']) {
            usleep(100_000);
        }

        return $status['exitcode'];
    }
}
