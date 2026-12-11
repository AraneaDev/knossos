<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\RescanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;

use function PHPUnit\Framework\assertIsInt;
use function PHPUnit\Framework\assertNotSame;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * The pane's rescan: an incremental scan of an existing project inside an
 * allowed root, or a status saying why it did not run.
 */
final class RescanServiceTest extends KnossosTestCase
{
    private const FIXTURE = 'turn-brief';

    private string|false $allowedRoots = false;

    private string|false $rootsFile = false;

    /** The temp directory is allowed so the fixture copies are scannable; restored in tearDown. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->allowedRoots = getenv('KNOSSOS_ALLOWED_ROOTS');
        $this->rootsFile = getenv('KNOSSOS_ROOTS_FILE');
        putenv('KNOSSOS_ALLOWED_ROOTS=' . sys_get_temp_dir());
        putenv('KNOSSOS_ROOTS_FILE');
    }

    protected function tearDown(): void
    {
        putenv(is_string($this->allowedRoots) ? 'KNOSSOS_ALLOWED_ROOTS=' . $this->allowedRoots : 'KNOSSOS_ALLOWED_ROOTS');
        putenv(is_string($this->rootsFile) ? 'KNOSSOS_ROOTS_FILE=' . $this->rootsFile : 'KNOSSOS_ROOTS_FILE');
        parent::tearDown();
    }

    private function service(PDO $pdo, string $databasePath = ':memory:'): RescanService
    {
        return new RescanService($pdo, $databasePath, self::repositoryRoot());
    }

    private function scans(PDO $pdo): int
    {
        return (int) $pdo->query('SELECT COUNT(*) FROM scans')->fetchColumn();
    }

    /** A temp directory named so removeTempTree() will accept it. */
    private function temporaryDirectory(): string
    {
        $directory = self::scratchPath('knossos-stale');
        mkdir($directory, 0o777, true);

        return $directory;
    }

    /** A copy of the fixture nobody has scanned, and an empty graph database to scan it into. */
    private function unscannedFixture(): array
    {
        $root = self::scratchPath('knossos-stale');
        $this->copyTree(self::repositoryRoot() . '/tests/Fixtures/' . self::FIXTURE, $root);

        return [$this->freshTestDatabase(), $root];
    }

    #[Group('query')]
    public function testTheFirstRescanOfAnExactlyAllowedRootCreatesTheProject(): void
    {
        [$pdo, $root] = $this->unscannedFixture();
        try {
            $real = (string) realpath($root);
            putenv('KNOSSOS_ALLOWED_ROOTS=' . $real . '/');
            $result = $this->service($pdo)->rescan($root);

            assertSame('ok', $result['status']);
            assertSame($real, $result['project_root']);
            assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM projects')->fetchColumn());
            assertSame($result['snapshot_id'], (string) $pdo->query('SELECT active_scan_id FROM projects')->fetchColumn());
            assertSame('full', (string) $pdo->query('SELECT mode FROM scans')->fetchColumn());
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testAPathInsideAnAllowedRootWithNoProjectStaysUnscanned(): void
    {
        [$pdo, $root] = $this->unscannedFixture();
        try {
            putenv('KNOSSOS_ALLOWED_ROOTS=' . realpath($root));
            $result = $this->service($pdo)->rescan($root . '/src');

            assertSame('unscanned', $result['status']);
            assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM projects')->fetchColumn());
            assertSame(0, $this->scans($pdo));
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testAnUnscannedPathOutsideTheAllowedRootsIsRefusedNotScanned(): void
    {
        [$pdo, $root] = $this->unscannedFixture();
        $data = $this->temporaryDirectory();
        try {
            putenv('KNOSSOS_ALLOWED_ROOTS=/nonexistent-root');
            $result = $this->service($pdo, $data . '/knossos.sqlite')->rescan($root);

            assertSame('not-allowed', $result['status']);
            assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM projects')->fetchColumn());
            assertSame(0, $this->scans($pdo));
        } finally {
            $this->removeTempTree($root);
            $this->removeTempTree($data);
        }
    }

    #[Group('query')]
    public function testAnEditedProjectIsRescannedIntoANewSnapshot(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $before = (string) $pdo->query('SELECT active_scan_id FROM projects')->fetchColumn();
            $file = $root . '/src/Core/Greeter.php';
            file_put_contents($file, file_get_contents($file) . "\n// touched\n");
            $result = $this->service($pdo)->rescan($root . '/src');

            assertSame('ok', $result['status']);
            assertSame(realpath($root . '/src'), $result['path']);
            assertSame(realpath($root), $result['project_root']);
            assertSame((string) $pdo->query('SELECT id FROM projects')->fetchColumn(), $result['project_id']);
            assertNotSame($before, $result['snapshot_id']);
            assertSame($result['snapshot_id'], (string) $pdo->query('SELECT active_scan_id FROM projects')->fetchColumn());
            assertIsInt($result['scanned_at']);
            assertIsInt($result['scan_ms']);
            assertSame(null, $result['reason']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testAPathNoProjectContainsIsUnscannedAndNothingIsWritten(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        $elsewhere = $this->temporaryDirectory();
        try {
            $scans = $this->scans($pdo);
            $result = $this->service($pdo)->rescan($elsewhere);
            assertSame('unscanned', $result['status']);
            assertSame(realpath($elsewhere), $result['path']);
            assertSame(null, $result['project_id']);
            assertSame($scans, $this->scans($pdo));
            assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM projects')->fetchColumn());
        } finally {
            $this->removeTempTree($root);
            $this->removeTempTree($elsewhere);
        }
    }

    #[Group('query')]
    public function testAPathOutsideTheAllowedRootsIsRefusedWithoutScanning(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        $data = $this->temporaryDirectory();
        try {
            putenv('KNOSSOS_ALLOWED_ROOTS=/nonexistent-root');
            $scans = $this->scans($pdo);
            $result = $this->service($pdo, $data . '/knossos.sqlite')->rescan($root);
            assertSame('not-allowed', $result['status']);
            assertSame($data . '/roots.json', $result['roots_file']);
            assertSame(realpath($root), $result['refused_root']);
            assertSame(null, $result['snapshot_id']);
            assertSame($scans, $this->scans($pdo));
        } finally {
            $this->removeTempTree($root);
            $this->removeTempTree($data);
        }
    }

    /** The path itself may be allowed while the ancestor root that would be scanned is not. */
    #[Group('query')]
    public function testAnAncestorProjectRootOutsideTheAllowedRootsIsRefused(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $real = (string) realpath($root);
            putenv('KNOSSOS_ALLOWED_ROOTS=' . $real . '/src');
            $scans = $this->scans($pdo);
            $result = $this->service($pdo)->rescan($real . '/src/Core');
            assertSame('not-allowed', $result['status']);
            assertSame($real, $result['refused_root']);
            assertSame($scans, $this->scans($pdo));
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testAPathThatIsNotThereIsMissing(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $result = $this->service($pdo)->rescan($root . '/no-such-directory');
            assertSame('missing', $result['status']);
            assertSame(null, $result['project_id']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testAScanThatThrowsIsScanFailedWithItsReason(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $file = $root . '/src/Core/Greeter.php';
            file_put_contents($file, file_get_contents($file) . "\n// touched\n");
            // No scanner workers under this installation root, so the scan cannot run.
            $result = (new RescanService($pdo, ':memory:', $root . '/no-installation'))->rescan($root);
            assertSame('scan-failed', $result['status']);
            assertSame(realpath($root), $result['project_root']);
            assertSame(true, is_string($result['reason']) && $result['reason'] !== '');
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** An installation whose PHP worker kills itself, so a scan sees a worker an outside signal ended. */
    private function installationWithKilledWorker(): string
    {
        $installation = self::scratchPath('knossos-stale');
        mkdir($installation . '/workers/php/bin', 0o777, true);
        file_put_contents($installation . '/workers/php/bin/worker', "<?php\nposix_kill(posix_getpid(), SIGKILL);\n");

        return $installation;
    }

    #[Group('query')]
    public function testAKilledWorkerIsScanFailedWithTheWordingAndItsClass(): void
    {
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('posix is required to kill a worker.');
        }
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        $installation = $this->installationWithKilledWorker();
        try {
            $file = $root . '/src/Core/Greeter.php';
            file_put_contents($file, file_get_contents($file) . "\n// touched\n");
            $result = (new RescanService($pdo, ':memory:', $installation))->rescan($root);
            assertSame('scan-failed', $result['status']);
            assertSame('killed', $result['failure_class']);
            assertSame('Stopped by the system, probably low on memory', $result['reason']);
            assertSame(null, $result['degraded_reason']);
        } finally {
            $this->removeTempTree($root);
            $this->removeTempTree($installation);
        }
    }

    #[Group('query')]
    public function testAFirstScanWhoseWorkerWasKilledIsOkButSaysItIsDegraded(): void
    {
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('posix is required to kill a worker.');
        }
        [$pdo, $root] = $this->unscannedFixture();
        $installation = $this->installationWithKilledWorker();
        try {
            putenv('KNOSSOS_ALLOWED_ROOTS=' . (string) realpath($root) . '/');
            $result = (new RescanService($pdo, ':memory:', $installation))->rescan($root);
            assertSame('ok', $result['status']);
            assertSame('Stopped by the system, probably low on memory', $result['degraded_reason']);
            assertSame(null, $result['failure_class']);
        } finally {
            $this->removeTempTree($root);
            $this->removeTempTree($installation);
        }
    }

    #[Group('query')]
    public function testAFirstScanWhoseWorkerFailedWithoutASignalIsOkButSaysWhy(): void
    {
        [$pdo, $root] = $this->unscannedFixture();
        $installation = self::scratchPath('knossos-stale');
        mkdir($installation . '/workers/php/bin', 0o777, true);
        // Exits on its own before it answers: no signal, and still a language the graph lacks.
        file_put_contents($installation . '/workers/php/bin/worker', "<?php\nexit(3);\n");
        try {
            putenv('KNOSSOS_ALLOWED_ROOTS=' . (string) realpath($root) . '/');
            $result = (new RescanService($pdo, ':memory:', $installation))->rescan($root);
            assertSame('ok', $result['status']);
            assertSame(null, $result['signal']);
            assertSame(true, is_string($result['degraded_reason']) && str_starts_with($result['degraded_reason'], 'php scanner failed: '));
        } finally {
            $this->removeTempTree($root);
            $this->removeTempTree($installation);
        }
    }

    #[Group('query')]
    public function testAScanThatFailsOtherwiseIsClassedOther(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $file = $root . '/src/Core/Greeter.php';
            file_put_contents($file, file_get_contents($file) . "\n// touched\n");
            $result = (new RescanService($pdo, ':memory:', $root . '/no-installation'))->rescan($root);
            assertSame('scan-failed', $result['status']);
            assertSame(true, in_array($result['failure_class'], ['worker', 'other'], true));
            assertSame(null, $result['degraded_reason']);
        } finally {
            $this->removeTempTree($root);
        }
    }
}
