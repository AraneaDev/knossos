<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scan;

use Knossos\Scan\ProjectScanService;
use Knossos\Scan\ScanFailureLog;
use Knossos\Scan\ScanOptions;
use Knossos\Scan\ScanProgress;
use Knossos\Scan\ScanSnapshotChangedException;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * A scan that meets a changed file starts over within the same run, so an edit
 * during a scan costs a second look rather than the whole scan.
 *
 * What must hold whatever happens in between: a graph that is published
 * describes the files as they were at the end, exactly as a scan of a tree
 * nobody touched would.
 */
final class ChangedFileRestartTest extends KnossosTestCase
{
    private const FILE = '/src/CheckoutService.php';

    #[Group('scan')]
    public function testAFileRewrittenOnceIsScannedAgainAndTheGraphDescribesTheNewContent(): void
    {
        $this->assertSurvives(static function (string $root): void {
            file_put_contents($root . self::FILE, "\nfinal class WrittenDuringTheScan {}\n", FILE_APPEND);
        }, 'WrittenDuringTheScan', true);
    }

    #[Group('scan')]
    public function testAFileRemovedDuringTheScanLeavesTheGraph(): void
    {
        $this->assertSurvives(static function (string $root): void {
            unlink($root . self::FILE);
        }, 'CheckoutService', false);
    }

    #[Group('scan')]
    public function testAFileThatKeepsChangingStopsTheScanAfterTwoRestarts(): void
    {
        $root = $this->fixtureCopy();
        try {
            $pdo = $this->freshTestDatabase();
            $service = new ProjectScanService($pdo, self::repositoryRoot(), [$root]);
            $service->scan($root);
            $before = self::graph($pdo);
            $writes = 0;
            $progress = self::afterTheWorkers(static function () use ($root, &$writes): void {
                file_put_contents($root . self::FILE, "\n// write " . ++$writes . "\n", FILE_APPEND);
            }, PHP_INT_MAX);
            $error = captureThrows(
                fn() => $service->scan($root, new ScanOptions(progress: $progress)),
                ScanSnapshotChangedException::class,
            );

            assertContains('src/CheckoutService.php', $error->getMessage());
            assertSame(3, $writes);
            assertSame($before, self::graph($pdo));
            // One scan was asked for, so one failure is on record.
            assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM scans WHERE status = 'failed'")->fetchColumn());
            assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM scans WHERE status = 'running'")->fetchColumn());
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** A restart that ended well is no failure, but how often it happens has to be countable. */
    #[Group('scan')]
    public function testARestartIsKeptApartFromTheFailures(): void
    {
        $root = $this->fixtureCopy();
        $data = self::scratchPath('knossos-restart-log');
        mkdir($data);
        try {
            $service = new ProjectScanService($this->freshTestDatabase(), self::repositoryRoot(), [$root], failures: ScanFailureLog::forDatabase($data . '/knossos.sqlite'));
            $progress = self::afterTheWorkers(static function () use ($root): void {
                file_put_contents($root . self::FILE, "\n// once\n", FILE_APPEND);
            }, 1);
            $service->scan($root, new ScanOptions(startedBy: 'turn', progress: $progress));

            $this->assertFileDoesNotExist($data . '/scan-failures.jsonl');
            $lines = file($data . '/scan-restarts.jsonl', FILE_IGNORE_NEW_LINES);
            $this->assertIsArray($lines);
            $this->assertCount(1, $lines);
            $restart = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
            assertSame([$root, 'turn', 1], [$restart['root'], $restart['started_by'], $restart['restart']]);
            assertContains('src/CheckoutService.php', $restart['message']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('scan')]
    public function testAScanNothingInterruptsReportsNoRestart(): void
    {
        $root = $this->fixtureCopy();
        try {
            $result = (new ProjectScanService($this->freshTestDatabase(), self::repositoryRoot(), [$root]))->scan($root);
            assertSame(false, isset($result->data['restarts']));
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * Change the tree once, after the workers returned, on a first scan and on
     * a rescan, and compare the graph with that of a scan of the final files.
     *
     * @param \Closure(string): void $change
     */
    private function assertSurvives(\Closure $change, string $class, bool $present): void
    {
        foreach ([false, true] as $rescan) {
            $root = $this->fixtureCopy();
            try {
                $pdo = $this->freshTestDatabase();
                $service = new ProjectScanService($pdo, self::repositoryRoot(), [$root]);
                if ($rescan) {
                    $service->scan($root);
                }
                $result = $service->scan($root, new ScanOptions(progress: self::afterTheWorkers(static fn() => $change($root), 1)));

                $clean = $this->freshTestDatabase();
                (new ProjectScanService($clean, self::repositoryRoot(), [$root]))->scan($root);
                assertSame(self::graph($clean), self::graph($pdo));
                assertSame(1, $result->data['restarts']);
                $named = $pdo->prepare("SELECT COUNT(*) FROM nodes WHERE kind = 'class' AND display_name = ?");
                $named->execute([$class]);
                assertSame($present, (int) $named->fetchColumn() > 0);
            } finally {
                $this->removeTempTree($root);
            }
        }
    }

    /**
     * Progress that makes the change when the workers have returned and their
     * reads are about to be checked, `$times` times at most.
     *
     * @param \Closure(): void $change
     */
    private static function afterTheWorkers(\Closure $change, int $times): ScanProgress
    {
        return new ScanProgress(static function (string $line) use ($change, &$times): void {
            if (str_contains($line, 'reconcile') && $times-- > 0) {
                $change();
            }
        });
    }

    /** @return array{list<string>, list<string>} */
    private static function graph(PDO $pdo): array
    {
        $rows = static fn(string $sql): array => array_map('strval', $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));

        return [
            $rows("SELECT id || ' ' || kind || ' ' || canonical_name || ' ' || COALESCE(start_line, 0) FROM nodes ORDER BY 1"),
            $rows("SELECT source_id || ' ' || kind || ' ' || target_id FROM edges ORDER BY 1"),
        ];
    }

    private function fixtureCopy(): string
    {
        $root = self::scratchPath('knossos-stale');
        $this->copyTree(self::repositoryRoot() . '/tests/Fixtures/mixed', $root);

        return $root;
    }
}
