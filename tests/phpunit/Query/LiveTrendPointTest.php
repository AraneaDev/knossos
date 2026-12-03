<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\SnapshotMetricsCache;
use Knossos\Scan\ProjectScanService;
use Knossos\Store\ProjectRepository;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * The active snapshot's trend point is kept for its scan: the live tables it
 * is counted from change only in the transaction that moves the project's
 * active scan id, so a kept point answers while that id is the same and
 * never after another scan.
 */
final class LiveTrendPointTest extends KnossosTestCase
{
    /** Figures no graph has, to tell a kept point from a computed one. */
    private const SENTINEL = '{"counts":{"components":-1,"relationships":-1,"roles":-1,"boundaries":-1,"diagnostics":-1},"metrics":{"cycles":-1,"max_degree":-1,"error_diagnostics":-1,"warning_diagnostics":-1,"unreferenced_candidates":-1}}';

    /** @return array<string, mixed> the trend's active point */
    private static function activePoint(PDO $pdo, string $project): array
    {
        $series = ArchitectureQueryService::forDatabase($pdo)->services()->gateQueries->architectureTrends($project, 5)->data['series'];

        return array_values(array_filter($series, static fn(array $point): bool => $point['active'] === true))[0];
    }

    /**
     * @return array{0: PDO, 1: string, 2: string} the database, the project and its active scan
     */
    private function activeFixture(): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);

        return [$pdo, $ids['project'], $ids['scan']];
    }

    #[Group('query')]
    public function testTheActivePointIsKeptForItsScanAndReadBack(): void
    {
        [$pdo, $project, $scan] = $this->activeFixture();
        $computed = self::activePoint($pdo, $project);
        assertSame([$scan], $pdo->query('SELECT scan_id FROM live_snapshot_metrics')->fetchAll(PDO::FETCH_COLUMN));
        assertSame(['counts' => $computed['counts'], 'metrics' => $computed['metrics']], (new SnapshotMetricsCache($pdo))->live($project, $scan));

        // Read back, not computed again: what the row holds is what the trend says.
        $pdo->exec("UPDATE live_snapshot_metrics SET payload_json = '" . self::SENTINEL . "'");
        assertSame(-1, self::activePoint($pdo, $project)['counts']['components']);
    }

    #[Group('query')]
    public function testAnotherScanLeavesTheKeptPointUnanswered(): void
    {
        [$pdo, $project, $scan] = $this->activeFixture();
        self::activePoint($pdo, $project);
        $pdo->exec("UPDATE live_snapshot_metrics SET payload_json = '" . self::SENTINEL . "'");
        $next = StableId::scan($project, 'live-next');
        $repository = new \Knossos\Store\SqliteGraphRepository($pdo);
        $repository->createScan($next, $project, 'incremental', hash('sha256', 'scanner-next'));
        $repository->completeScan($project, $next);

        assertSame(null, (new SnapshotMetricsCache($pdo))->live($project, $scan));
        assertSame(null, (new SnapshotMetricsCache($pdo))->live($project, $next));
        $point = self::activePoint($pdo, $project);
        assertSame($next, $point['scan_id']);
        assertSame(2, $point['counts']['components']);
        // The new scan's figures replace the old row.
        assertSame([$next], $pdo->query('SELECT scan_id FROM live_snapshot_metrics')->fetchAll(PDO::FETCH_COLUMN));
    }

    #[Group('query')]
    public function testAKeptPointAnswersOnlyForItsCodeAndWhileItsScanIsActive(): void
    {
        [$pdo, $project, $scan] = $this->activeFixture();
        $cache = new SnapshotMetricsCache($pdo);
        $figures = ['counts' => ['components' => 1], 'metrics' => ['cycles' => 0]];

        // Stored only for the active scan: a scan that is not active keeps nothing.
        $cache->putLive($project, 'scan_not_active', $figures);
        assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM live_snapshot_metrics')->fetchColumn());
        $cache->putLive($project, $scan, $figures);
        assertSame($figures, $cache->live($project, $scan));
        assertSame(null, (new SnapshotMetricsCache($pdo, 'other code'))->live($project, $scan));
        assertSame(null, $cache->live('another-project', $scan));
        $pdo->exec("UPDATE live_snapshot_metrics SET payload_json = '{\"counts\":1}'");
        assertSame(null, $cache->live($project, $scan));
        $pdo->exec("UPDATE live_snapshot_metrics SET payload_json = 'not json'");
        assertSame(null, $cache->live($project, $scan));
    }

    #[Group('query')]
    public function testRemovingTheProjectRemovesItsKeptPoint(): void
    {
        [$pdo, $project] = $this->activeFixture();
        self::activePoint($pdo, $project);
        $pdo->beginTransaction();
        (new ProjectRepository($pdo))->remove($project);
        $pdo->commit();

        assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM live_snapshot_metrics')->fetchColumn());
    }

    /**
     * The writers that change the database without moving the active scan
     * (a scan that found nothing changed, an annotation) leave the live
     * tables the point is counted from as they were: the kept point still
     * equals one computed afresh.
     */
    #[Group('query')]
    public function testWritersThatKeepTheActiveScanLeaveTheKeptPointTrue(): void
    {
        [$pdo, $project, $root] = $this->scanTempFixture('turn-brief');
        try {
            $kept = self::activePoint($pdo, $project);
            $scan = $kept['scan_id'];

            $rescan = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);
            assertSame('no_change', $rescan->data['fast_path']);
            $component = (string) $pdo->query("SELECT canonical_name FROM nodes WHERE kind = 'class' LIMIT 1")->fetchColumn();
            ArchitectureQueryService::forDatabase($pdo)->services()->annotationQueries->upsertAnnotation($project, $component, 'note', 'kept on purpose', execute: true);

            assertSame($scan, (new ProjectRepository($pdo))->activeScanOf($project));
            assertSame(true, (new SnapshotMetricsCache($pdo))->live($project, $scan) !== null);
            $pdo->exec('DELETE FROM live_snapshot_metrics');
            $fresh = self::activePoint($pdo, $project);
            assertSame([$kept['counts'], $kept['metrics']], [$fresh['counts'], $fresh['metrics']]);
        } finally {
            $this->removeTempTree($root);
        }
    }
}
