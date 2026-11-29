<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Discovery;

use Knossos\Filesystem\RegularFileOpener;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The FFI opener calls libc's open(2) with O_NONBLOCK | O_CLOEXEC, whose
 * values differ by kernel: Linux and macOS each have their own, and an OS
 * with neither known must never be handed Linux's (it would open with
 * whatever those bits mean there), so it falls back to the helper.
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
        self::assertSame(0x800 | 0x80000, RegularFileOpener::openFlags('Linux'));
    }

    public function testDarwinFlags(): void
    {
        self::assertSame(0x4 | 0x1000000, RegularFileOpener::openFlags('Darwin'));
    }

    public function testUnknownOsHasNoFlags(): void
    {
        self::assertNull(RegularFileOpener::openFlags('BSD'));
    }

    public function testFfiHostOpensWithoutHelper(): void
    {
        if (!class_exists('FFI')) {
            self::markTestSkipped('FFI is not loaded in this PHP.');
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
}
