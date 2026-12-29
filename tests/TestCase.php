<?php

declare(strict_types=1);

namespace Laradar\Beacon\Tests;

use Illuminate\Filesystem\Filesystem;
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

        (new Filesystem)->deleteDirectory($this->directory);
    }
}
