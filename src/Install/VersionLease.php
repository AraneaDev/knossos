<?php

declare(strict_types=1);

namespace Knossos\Install;

/**
 * Says which installed versions a process is still running from.
 *
 * PHP loads a class the first time it is used, so a server started from
 * `versions/X` needs that directory for as long as it lives. An update that
 * deleted it left the running server failing on the next class it had not
 * loaded yet. Each process of an installed release therefore holds a shared
 * lock on a file in its version directory, and an update deletes a version
 * only when it can lock that file alone. The system drops the lock however
 * the process ends, so nothing is left to clean up.
 */
final class VersionLease
{
    private const FILE = '.in-use';

    /** @var resource|null the lock file, open for as long as this process lives */
    private static $held = null;

    private function __construct() {}

    /**
     * Marks the release at `$installationRoot` as in use by this process.
     * Does nothing for a checkout, and nothing where the directory cannot be
     * written: a command never fails over this.
     */
    public static function hold(string $installationRoot): void
    {
        if (self::$held !== null || basename(dirname($installationRoot)) !== 'versions') {
            return;
        }
        $handle = @fopen($installationRoot . '/' . self::FILE, 'c');
        if ($handle !== false && flock($handle, LOCK_SH | LOCK_NB)) {
            self::$held = $handle;
        }
    }

    /** Whether some process runs from the version in `$directory`. */
    public static function isHeld(string $directory): bool
    {
        $handle = @fopen($directory . '/' . self::FILE, 'r');
        if ($handle === false) {
            return false;
        }
        $free = flock($handle, LOCK_EX | LOCK_NB);
        fclose($handle);

        return !$free;
    }
}
