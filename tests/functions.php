<?php

declare(strict_types=1);

/*
 * PHP looks for a function in the caller's namespace first, so the package calls these.
 */

namespace Laradar\Beacon;

use Laradar\Beacon\Tests\Fakes;

function time(): int
{
    return Fakes::$time ?? \time();
}

function microtime(bool $asFloat): string|float
{
    if (Fakes::$clock !== null) {
        (Fakes::$clock)();
    }

    return \microtime($asFloat);
}

function hrtime(bool $asNumber): int
{
    return \hrtime(true) + Fakes::$elapsed;
}

/** @return resource|false */
function opendir(string $directory)
{
    if (Fakes::$listing !== null) {
        (Fakes::$listing)($directory);
    }

    return \opendir($directory);
}

/*
 * Octane is not a dependency, so its event is declared here.
 */

namespace Laravel\Octane\Events;

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

final readonly class RequestReceived
{
    public function __construct(
        public Application $app,
        public Application $sandbox,
        public Request $request,
    ) {}
}
