<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scan;

use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/** A scan that rewrote the graph leaves the query planner statistics for it; one that changed nothing does not. */
#[Group('scan')]
final class PlannerStatisticsScanTest extends KnossosTestCase
{
    public function testACompletedScanLeavesPlannerStatisticsForEdges(): void
    {
        $root = $this->fixtureRoot();
        try {
            $pdo = $this->freshTestDatabase();
            $result = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);

            self::assertGreaterThan(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_stat1 WHERE tbl = 'edges'")->fetchColumn());
            self::assertArrayHasKey('planner_stats', $result->data['metrics']['stages_ms']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    public function testANoChangeScanDoesNotRefreshStatistics(): void
    {
        $root = $this->fixtureRoot();
        try {
            $service = new ProjectScanService($this->freshTestDatabase(), self::repositoryRoot(), [$root]);
            $first = $service->scan($root);
            $second = $service->scan($root);

            self::assertSame($first->snapshotId, $second->snapshotId, 'the second scan took the no-change path');
            self::assertArrayNotHasKey('planner_stats', $second->data['metrics']['stages_ms']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** A project with two classes in `src`. */
    private function fixtureRoot(): string
    {
        $root = self::scratchPath('knossos-stale');
        mkdir($root . '/src', 0o777, true);
        file_put_contents($root . '/src/One.php', "<?php\n\nfinal class One {}\n");
        file_put_contents($root . '/src/Two.php', "<?php\n\nfinal class Two extends One {}\n");

        return $root;
    }
}
