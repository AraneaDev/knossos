<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Runtime;

use Knossos\Filesystem\RegularFileOpener;
use Knossos\Runtime\DoctorService;
use Knossos\Store\SqliteConnection;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The `filesystem.opener` check of `knossos doctor`. A helper process per
 * file makes every scan take minutes, so a host whose files would open that
 * way fails doctor (and with it a native install), and the check says why:
 * an unusable FFI, or a system whose open(2) flags are not known.
 */
#[Group('doctor-service')]
final class DoctorFileOpenerCheckTest extends KnossosTestCase
{
    public function testDoctorFailsWhenFilesWouldOpenThroughTheHelper(): void
    {
        $root = self::scratchPath('knossos-doctor-opener');
        mkdir($root, 0o700, true);
        try {
            $result = (new DoctorService(SqliteConnection::open(':memory:'), $root, ':memory:'))->run();
        } finally {
            rmdir($root);
        }
        $checks = array_values(array_filter($result['checks'], static fn(array $check): bool => $check['name'] === 'filesystem.opener'));
        self::assertCount(1, $checks);

        $reason = RegularFileOpener::whyHelper();
        self::assertSame($reason === null ? 'ok' : 'error', $checks[0]['status']);
        self::assertSame($reason ?? 'ffi', $checks[0]['detail']);
        self::assertFalse($result['ok'] && $reason !== null, 'a helper-per-file host must fail doctor');
    }
}
