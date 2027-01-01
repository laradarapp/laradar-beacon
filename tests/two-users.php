<?php

declare(strict_types=1);

/*
 * One action of tests/two-users.sh, run as one of its system users:
 *
 *     php two-users.php write <spool> <umask> <chunks> [<file limit>]
 *     php two-users.php log <spool> <unix time>
 *     php two-users.php close <spool>
 */

use Illuminate\Support\Facades\Log;
use Laradar\Beacon\FaultLog;
use Laradar\Beacon\SpoolUsage;
use Laradar\Beacon\SpoolWriter;
use Laradar\Beacon\Tests\Fakes;
use Psr\Log\AbstractLogger;

require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/functions.php';

[, $action, $spool] = $argv;

if ($action === 'log') {
    Fakes::$time = (int) $argv[3];
    Log::swap(new class extends AbstractLogger
    {
        public function log($level, string|Stringable $message, array $context = []): void
        {
            echo $message, "\n";
        }
    });

    (new FaultLog($spool))->report(new RuntimeException('A problem.'));

    exit(0);
}

if ($action === 'close') {
    $usage = new SpoolUsage($spool, SpoolUsage::DEFAULT_MAX_FILES, SpoolUsage::DEFAULT_MAX_BYTES);
    echo (new SpoolWriter($spool, $usage))->close() ? 'closed' : 'left open', "\n";

    exit(0);
}

umask((int) octdec($argv[3]));

$usage = new SpoolUsage($spool, (int) ($argv[5] ?? SpoolUsage::DEFAULT_MAX_FILES), SpoolUsage::DEFAULT_MAX_BYTES);
$writer = new SpoolWriter($spool, $usage);

try {
    for ($chunk = 0; $chunk < (int) $argv[4]; $chunk++) {
        $writer->measure();
        $writer->write("{}\n");
    }
} catch (RuntimeException $fault) {
    echo $fault->getMessage(), "\n";

    exit(1);
}
