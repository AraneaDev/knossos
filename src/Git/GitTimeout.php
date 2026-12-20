<?php

declare(strict_types=1);

namespace Knossos\Git;

use RuntimeException;

/** A spent subprocess allowance is incomplete evidence, never a clean working tree. */
final class GitTimeout extends RuntimeException
{
    /** No new command can start unless at least one whole millisecond remains. */
    public static function remaining(int $deadline, int $now): int
    {
        $ms = intdiv($deadline - $now, 1_000_000);
        if ($ms < 1) {
            throw new self('Git query timed out.');
        }
        return $ms;
    }
}
