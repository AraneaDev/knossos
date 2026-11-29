<?php

declare(strict_types=1);

namespace Knossos\Filesystem;

/**
 * Opens a regular file without allowing a concurrent FIFO replacement to hang
 * the process in open(2).
 *
 * PHP's file wrapper does not expose O_NONBLOCK for filesystem opens, and
 * stream_set_blocking() is too late because fopen() has already happened. On
 * Linux and macOS, FFI supplies the libc open call and the resulting
 * descriptor is wrapped as a PHP stream. Without a usable FFI (which
 * `knossos doctor` reports as an error), or on an OS whose flag values are
 * not known here, a short-lived PHP helper opens each file instead, its open
 * bounded while the parent drains its output; that costs a process per file.
 */
final class RegularFileOpener
{
    private const OPEN_DEADLINE_NS = 250_000_000;

    /**
     * How long a helper late for a path that is still a regular file is
     * waited for in all. Only a FIFO blocks the helper's open; a regular file
     * that has not answered yet is a helper slow to start on a loaded machine.
     */
    private const LATE_HELPER_CAP_NS = 10_000_000_000;

    private static bool $ffiAttempted = false;
    private static ?object $libc = null;

    /**
     * Open a regular file, or return null for a missing, replaced, or refused
     * path. The returned resource is positioned at the beginning of the file.
     * With a cap, the helper path holds at most $maxBytes + 1 bytes, so a caller
     * comparing against the cap still detects an oversized file.
     *
     * @return resource|null
     */
    public static function open(string $path, ?int $maxBytes = null): mixed
    {
        clearstatcache(true, $path);
        if (!self::isRegular(@stat($path))) {
            return null;
        }

        $handle = self::openWithFfi($path);
        $handle ??= self::openWithHelper($path, self::OPEN_DEADLINE_NS, $maxBytes);
        if (!is_resource($handle)) {
            return null;
        }

        if (!self::isRegular(fstat($handle))) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /**
     * Determine whether a stat result identifies a regular file.
     *
     * @param array<array-key, int>|false $stat
     */
    private static function isRegular(array|false $stat): bool
    {
        return is_array($stat) && (($stat['mode'] ?? 0) & 0o170000) === 0o100000;
    }

    /**
     * Open a path with non-blocking libc flags when FFI is usable and this OS's flags are known.
     *
     * @return resource|null
     */
    private static function openWithFfi(string $path): mixed
    {
        $flags = self::openFlags(PHP_OS_FAMILY, php_uname('m'));
        $libc = $flags === null ? null : self::libc();
        if ($libc === null || $flags === null) {
            return null;
        }

        $descriptor = $libc->open($path, $flags);
        if (!is_int($descriptor) || $descriptor < 0) {
            return null;
        }

        $handle = @fopen('php://fd/' . $descriptor, 'rb');
        if (!is_resource($handle)) {
            $libc->close($descriptor);

            return null;
        }

        // php://fd duplicates the descriptor for the PHP stream but does not
        // take ownership of the descriptor returned by libc. Leaving the
        // original open leaked one descriptor per distinct file; a discovery
        // pass over a medium repository then placed the worker pipes above
        // PHP's FD_SETSIZE and every stream_select() failed with WORKER_IO_FAILED.
        $libc->close($descriptor);

        return $handle;
    }

    /**
     * O_NONBLOCK | O_CLOEXEC as open(2) takes them on an OS family (PHP_OS_FAMILY)
     * and machine (`uname -m`); null where they are not known, so no system is
     * handed another's bits. Linux's are the generic ones; MIPS, SPARC, Alpha
     * and PA-RISC number them their own way.
     */
    public static function openFlags(string $osFamily, string $machine): ?int
    {
        return match (true) {
            $osFamily === 'Linux' => preg_match('/^(mips|sparc|alpha|parisc|hppa)/', $machine) === 1 ? null : 0x800 | 0x80000,
            $osFamily === 'Darwin' => 0x4 | 0x1000000,
            default => null,
        };
    }

    /**
     * Why files open through a helper process on a system, in words for doctor;
     * null when they open through FFI. Each argument left out is this host's:
     * its OS family, its machine, and whether its PHP can bind libc through FFI.
     */
    public static function whyHelper(?string $osFamily = null, ?string $machine = null, ?bool $ffiUsable = null): ?string
    {
        $osFamily ??= PHP_OS_FAMILY;
        $machine ??= php_uname('m');
        if (self::openFlags($osFamily, $machine) === null) {
            return "open(2) flag values for {$osFamily} on {$machine} are not known here, so every file read starts a helper process; run Knossos in container mode";
        }
        if (!($ffiUsable ?? self::libc() !== null)) {
            return 'FFI is unusable, so every file read starts a helper process; load ext-ffi and allow FFI::cdef (ffi.enable=true)';
        }

        return null;
    }

    /** Whether this host opens files through a helper process instead of libc via FFI. */
    public static function usesHelper(): bool
    {
        return self::whyHelper() !== null;
    }

    /**
     * Resolve the open/close FFI binding once, if this PHP build permits it. No
     * library is named: the symbols resolve from the running process, which
     * links libc on glibc, musl and macOS alike.
     */
    private static function libc(): ?object
    {
        if (self::$ffiAttempted) {
            return self::$libc;
        }
        self::$ffiAttempted = true;
        if (!class_exists('FFI')) {
            return null;
        }

        try {
            self::$libc = \FFI::cdef(
                'int open(const char *pathname, int flags, ...); int close(int fd);',
            );
        } catch (\Throwable) {
            self::$libc = null;
        }

        return self::$libc;
    }

    /**
     * Open and copy a path in a bounded helper process when FFI is unavailable.
     *
     * @return resource|null
     */
    private static function openWithHelper(string $path, int $deadlineNs = self::OPEN_DEADLINE_NS, ?int $maxBytes = null): mixed
    {
        $helper = <<<'PHP'
$handle = @fopen($argv[1] ?? '', 'rb');
if (!is_resource($handle) || !is_array($stat = @fstat($handle)) || (($stat['mode'] ?? 0) & 0o170000) !== 0o100000) {
    exit(1);
}
$limit = ($argv[2] ?? '') === '' ? -1 : ((int) $argv[2]) + 1;
if (@fwrite(STDOUT, "\x01") !== 1 || @stream_copy_to_stream($handle, STDOUT, $limit) === false) {
    exit(2);
}
PHP;
        $pipes = [];
        $process = @proc_open(
            [PHP_BINARY, '-r', $helper, $path, $maxBytes === null ? '' : (string) $maxBytes],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (!is_resource($process) || !isset($pipes[1]) || !is_resource($pipes[1])) {
            return null;
        }

        $output = $pipes[1];
        stream_set_blocking($output, false);
        $temporary = fopen('php://temp', 'w+b');
        $header = false;
        $started = hrtime(true);
        $deadline = $started + $deadlineNs;
        $failed = false;
        while (true) {
            if (!$header && hrtime(true) >= $deadline) {
                clearstatcache(true, $path);
                if (!self::isRegular(@stat($path)) || hrtime(true) - $started >= self::LATE_HELPER_CAP_NS) {
                    $failed = true;
                    break;
                }
                $deadline = hrtime(true) + self::OPEN_DEADLINE_NS;
            }

            $read = [$output];
            $write = [];
            $except = [];
            $wait = $header ? 50_000_000 : min(50_000_000, max(1, $deadline - hrtime(true)));
            $selected = @stream_select($read, $write, $except, intdiv($wait, 1_000_000_000), intdiv($wait % 1_000_000_000, 1_000));
            if ($selected === false) {
                $failed = true;
                break;
            }
            if ($selected > 0) {
                $chunk = fread($output, 65_536);
                if ($chunk === false) {
                    $failed = true;
                    break;
                }
                if ($chunk !== '') {
                    if (!$header) {
                        $header = $chunk[0] === "\x01";
                        $chunk = substr($chunk, 1);
                        if (!$header) {
                            $failed = true;
                            break;
                        }
                    }
                    if ($chunk !== '' && fwrite($temporary, $chunk) === false) {
                        $failed = true;
                        break;
                    }
                }
            }
            if (feof($output)) {
                break;
            }
        }

        if ($failed || !$header) {
            @proc_terminate($process, 9);
            fclose($output);
            @proc_close($process);
            fclose($temporary);

            return null;
        }

        fclose($output);
        $status = @proc_close($process);
        if ($status !== 0) {
            fclose($temporary);

            return null;
        }
        rewind($temporary);

        return $temporary;
    }
}
