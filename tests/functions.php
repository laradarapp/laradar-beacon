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

/** @return resource|false */
function opendir(string $directory)
{
    if (Fakes::$listing !== null) {
        (Fakes::$listing)($directory);
    }

    return \opendir($directory);
}
