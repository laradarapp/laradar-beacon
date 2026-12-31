<?php

declare(strict_types=1);

/*
 * PHP looks for a function in the caller's namespace first, so the package calls these.
 */

namespace Laradar\Beacon;

use Closure;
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

function gethostname(): string|false
{
    return Fakes::$hostName instanceof Closure ? (Fakes::$hostName)() : \gethostname();
}

/**
 * Only what builds the frames of an exception calls this one.
 *
 * @param  array<mixed>  $array
 * @return array<mixed>
 */
function array_slice(array $array, int $offset, int $length): array
{
    if (Fakes::$trace !== null) {
        (Fakes::$trace)();
    }

    return \array_slice($array, $offset, $length);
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
