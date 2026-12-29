<?php

declare(strict_types=1);

namespace Laradar\Beacon\Tests;

use Illuminate\Filesystem\Filesystem;
use Laradar\Beacon\BeaconServiceProvider;
use Orchestra\Testbench\TestCase as Testbench;

abstract class TestCase extends Testbench
{
    /**
     * A new, empty directory that belongs to this test alone.
     */
    protected string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/laradar-beacon-'.bin2hex(random_bytes(8));
        mkdir($this->directory);

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        Fakes::reset();
        array_map(rmdir(...), $this->faultMarkers("{$this->directory}/spool"));
        (new Filesystem)->deleteDirectory($this->directory);
    }

    protected function getPackageProviders($app): array
    {
        return [BeaconServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('laradar-beacon.spool', "{$this->directory}/spool");
        $app['config']->set('logging.default', 'single');
        $app['config']->set('logging.channels.single.path', "{$this->directory}/laravel.log");
    }

    /**
     * Boot the package again as an application that has turned it on would.
     */
    protected function enableBeacon(): void
    {
        config(['laradar-beacon.enabled' => true]);

        $this->app->register(BeaconServiceProvider::class, force: true);
    }

    /**
     * The directories that remember in which minute a problem with this spool was last logged.
     *
     * @return list<string>
     */
    protected function faultMarkers(string $spool): array
    {
        return glob(sys_get_temp_dir().'/laradar-beacon-'.hash('xxh128', $spool).'-*');
    }

    /**
     * The lines of the application's log.
     *
     * @return list<string>
     */
    protected function logLines(): array
    {
        return @file("{$this->directory}/laravel.log") ?: [];
    }
}
