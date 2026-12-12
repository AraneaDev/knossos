<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Support;

use Knossos\Tests\Phpunit\KnossosTestCase;

/** A directory standing in for the root of a machine, as {@see \Knossos\Scan\WorkerHeadroom} reads one. */
final class FakeMachine
{
    /** A machine with this much free memory and these cores. */
    public static function with(int $freeMb, string $cores = '0-7'): string
    {
        $root = KnossosTestCase::scratchPath('knossos-machine');
        self::write($root, '/proc/meminfo', sprintf("MemTotal: 1 kB\nMemAvailable:   %d kB\n", $freeMb * 1_024));
        self::write($root, '/proc/self/status', "Name:\tphp\nCpus_allowed_list:\t" . $cores . "\n");

        return $root;
    }

    /** Write one of its files. */
    public static function write(string $root, string $path, string $text): void
    {
        @mkdir(dirname($root . $path), 0700, true);
        file_put_contents($root . $path, $text);
    }
}
