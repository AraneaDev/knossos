<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Discovery;

use Knossos\Filesystem\RegularFileOpener;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The FFI opener calls libc's open(2) with O_NONBLOCK | O_CLOEXEC, whose
 * values differ by kernel, and on Linux by architecture: an OS or machine
 * whose values are not known must never be handed another's (it would open
 * with whatever those bits mean there), so it falls back to the helper, and
 * doctor names that cause rather than FFI. The Linux and Darwin values are
 * pinned here; testFlagsMatchThisHostsOpen checks them against the running
 * system, and the release's macOS tarball smoke runs doctor on Darwin.
 */
#[Group('discovery')]
final class RegularFileOpenerFlagsTest extends KnossosTestCase
{
    private ?string $directory = null;

    protected function tearDown(): void
    {
        if ($this->directory !== null) {
            $this->removeTempTree($this->directory);
        }
        parent::tearDown();
    }

    public function testLinuxFlags(): void
    {
        self::assertSame(0x800 | 0x80000, RegularFileOpener::openFlags('Linux', 'x86_64'));
        self::assertSame(0x800 | 0x80000, RegularFileOpener::openFlags('Linux', 'aarch64'));
    }

    public function testDarwinFlags(): void
    {
        self::assertSame(0x4 | 0x1000000, RegularFileOpener::openFlags('Darwin', 'arm64'));
        self::assertSame(0x4 | 0x1000000, RegularFileOpener::openFlags('Darwin', 'x86_64'));
    }

    public function testUnknownOsHasNoFlags(): void
    {
        self::assertNull(RegularFileOpener::openFlags('BSD', 'x86_64'));
    }

    /** MIPS, SPARC, Alpha and PA-RISC Linux number O_NONBLOCK and O_CLOEXEC their own way. */
    public function testLinuxArchesWithOtherValuesHaveNoFlags(): void
    {
        foreach (['mips64', 'mipsel', 'sparc64', 'alpha', 'parisc64', 'hppa'] as $machine) {
            self::assertNull(RegularFileOpener::openFlags('Linux', $machine), $machine);
        }
    }

    /** The pinned values against the running system's own, as Python's os module reads them from its headers. */
    public function testFlagsMatchThisHostsOpen(): void
    {
        $flags = RegularFileOpener::openFlags(PHP_OS_FAMILY, php_uname('m'));
        if ($flags === null) {
            self::markTestSkipped('No flag values are known for this system.');
        }
        $python = trim((string) @shell_exec("python3 -I -c 'import os; print(os.O_NONBLOCK | os.O_CLOEXEC)' 2>/dev/null"));
        if ($python === '') {
            self::markTestSkipped('python3 is not on PATH.');
        }

        self::assertSame((int) $python, $flags);
    }

    public function testDoctorIsToldAnUnknownSystemIsTheCause(): void
    {
        $reason = RegularFileOpener::whyHelper('BSD', 'x86_64');

        self::assertNotNull($reason);
        self::assertStringContainsString('not known', $reason);
        self::assertStringNotContainsString('ffi.enable', $reason);
    }

    public function testDoctorIsToldUnusableFfiIsTheCause(): void
    {
        self::assertStringContainsString('ffi.enable', (string) RegularFileOpener::whyHelper('Linux', 'x86_64', false));
        self::assertNull(RegularFileOpener::whyHelper('Linux', 'x86_64', true));
        self::assertNull(RegularFileOpener::whyHelper('Darwin', 'arm64', true));
    }

    public function testFfiHostOpensWithoutHelper(): void
    {
        if (!self::ffiUsable() || RegularFileOpener::openFlags(PHP_OS_FAMILY, php_uname('m')) === null) {
            self::markTestSkipped('FFI is unusable here, or this system has no known flag values.');
        }
        $this->directory = self::scratchPath('knossos-stale-opener-ffi');
        mkdir($this->directory, 0o700, true);
        file_put_contents($this->directory . '/a.txt', 'abc');

        self::assertFalse(RegularFileOpener::usesHelper());
        $handle = RegularFileOpener::open($this->directory . '/a.txt');
        self::assertIsResource($handle);
        self::assertSame('abc', stream_get_contents($handle));
        fclose($handle);
    }

    /** Whether this PHP can bind a libc function through FFI, asked directly rather than through the opener. */
    private static function ffiUsable(): bool
    {
        if (!class_exists('FFI')) {
            return false;
        }
        try {
            \FFI::cdef('int close(int fd);');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
