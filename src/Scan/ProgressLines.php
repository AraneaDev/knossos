<?php

declare(strict_types=1);

namespace Knossos\Scan;

use Closure;

/** Where progress events go: one a line, flushed as it is written, so a reader sees each as it happens. */
final class ProgressLines
{
    /**
     * What writes one event, without its newline, to `$stream`.
     *
     * @param resource $stream
     * @return Closure(string): void
     */
    public static function to($stream): Closure
    {
        return static function (string $line) use ($stream): void {
            fwrite($stream, $line . "\n");
            fflush($stream);
        };
    }
}
