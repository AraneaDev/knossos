<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use InvalidArgumentException;
use JsonException;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\DashboardService;
use Knossos\Scan\ProjectScanService;
use Knossos\Scan\ScanOptions;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;

use function PHPUnit\Framework\assertCount;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * A trend read that stops short still leaves behind the archived figures it
 * computed, so the read after it is faster: the pane's dashboard is killed at
 * 30 s, and a read that stored its figures only once it finished stored
 * nothing when it was killed, so every later read started again from none.
 */
final class TrendProgressTest extends KnossosTestCase
{
    /**
     * Three retained snapshots, oldest first, and the active one after them.
     *
     * @return array{0: PDO, 1: string, 2: list<string>, 3: string}
     */
    private function threeArchives(): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $repository->completeScan($project, $ids['scan']);
        $archived = [];
        $active = $ids['scan'];
        foreach (['b', 'c', 'd'] as $name) {
            $repository->archiveActiveSnapshot($project, hash('sha256', '{}'), 5);
            $archived[] = $active;
            $active = StableId::scan($project, 'trend-' . $name);
            $repository->createScan($active, $project, 'incremental', hash('sha256', 'scanner-' . $name));
            $repository->completeScan($project, $active);
        }

        return [$pdo, $project, $archived, $active];
    }

    /** @return list<string> */
    private static function cached(PDO $pdo): array
    {
        $rows = $pdo->query('SELECT scan_id FROM snapshot_metrics ORDER BY scan_id')->fetchAll(PDO::FETCH_COLUMN);
        sort($rows);

        return array_map('strval', $rows);
    }

    /**
     * A read that fails partway, as a killed one stops, keeps the figures of
     * the snapshots it finished: the newest first, since those are what the
     * pane's deltas compare.
     */
    #[Group('query')]
    public function testFiguresComputedBeforeAReadStopsStayCached(): void
    {
        [$pdo, $project, [$oldest, $middle, $newest]] = $this->threeArchives();
        $pdo->exec("UPDATE scan_snapshots SET payload_json = 'unreadable' WHERE scan_id = '" . $middle . "'");

        $failed = null;
        try {
            ArchitectureQueryService::forDatabase($pdo)->services()->gateQueries->architectureTrends($project, 5);
        } catch (InvalidArgumentException|JsonException $stopped) {
            $failed = $stopped;
        }

        assertSame(true, $failed !== null, 'The unreadable archive did not stop the read, so this test checked nothing.');
        assertSame([$newest], self::cached($pdo));
        assertSame(false, in_array($oldest, self::cached($pdo), true));
    }

    /**
     * Past its time budget the trend computes no more archives: those points
     * say why they have no figures, the envelope says it was cut short, and
     * what it did compute is kept, so an unbounded read afterwards computes
     * only the rest and agrees with it.
     */
    #[Group('query')]
    public function testABudgetCappedTrendReturnsAndKeepsWhatItComputed(): void
    {
        [$pdo, $project, [$oldest, $middle, $newest], $active] = $this->threeArchives();
        $now = 0;
        // Every read of the clock is a second later: the first archive uses up the 1.5 s budget.
        $clock = static function () use (&$now): int {
            return $now += 1_000_000_000;
        };

        $capped = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->gateQueries->architectureTrends($project, 5, timeoutMs: 1500);
        $series = $capped->data['series'];
        assertSame([$oldest, $middle, $newest, $active], array_column($series, 'scan_id'));
        assertSame([false, false, true, true], array_column($series, 'complete'));
        assertSame(['time_limit', 'time_limit'], array_column(array_slice($series, 0, 2), 'reason'));
        assertSame(false, isset($series[0]['metrics']));
        assertSame(true, $capped->truncated);
        assertSame(true, $capped->data['bounds']['time_limited']);
        assertSame([$newest], self::cached($pdo));

        $full = ArchitectureQueryService::forDatabase($pdo)->services()->gateQueries->architectureTrends($project, 5);
        assertSame([true, true, true, true], array_column($full->data['series'], 'complete'));
        assertSame(false, $full->data['bounds']['time_limited']);
        assertSame($series[2]['metrics'], $full->data['series'][2]['metrics']);
        assertSame($series[3]['metrics'], $full->data['series'][3]['metrics']);
        $expected = [$oldest, $middle, $newest];
        sort($expected);
        assertSame($expected, self::cached($pdo));
    }

    /**
     * An archive the early stores declined because it would end past the
     * budget is not computed by the one read either, though time is left:
     * figures computed there are stored only once that read ends, so a read
     * killed during it would lose them.
     */
    #[Group('query')]
    public function testAnArchiveDeclinedForTheBudgetIsNotComputedInTheOneRead(): void
    {
        [$pdo, $project, [$oldest, $middle, $newest], $active] = $this->threeArchives();
        $calls = 0;
        // The deadline is set at 0 and the newest archive starts at 0 and ends at 3 s: the
        // next, expected to take 3 s too, would end past the 4 s budget. The clock then stays at 3 s.
        $clock = static function () use (&$calls): int {
            return $calls++ < 2 ? 0 : 3_000_000_000;
        };

        $series = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->gateQueries->architectureTrends($project, 5, timeoutMs: 4000)->data['series'];

        assertSame([$oldest, $middle, $newest, $active], array_column($series, 'scan_id'));
        assertSame([false, false, true, true], array_column($series, 'complete'));
        assertSame(['time_limit', 'time_limit'], array_column(array_slice($series, 0, 2), 'reason'));
        assertSame([$newest], self::cached($pdo));
    }

    /**
     * The dashboard bounds its trend: archives it had no time for are left
     * out of the trend rather than drawn as zero, and `trend_truncated` says
     * the line is short. The active snapshot's point is always there.
     */
    #[Group('query')]
    public function testTheDashboardLeavesOutTheArchivesItHadNoTimeFor(): void
    {
        [$pdo, , $root] = $this->scanTempFixture('turn-brief');
        try {
            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(snapshotRetention: 20));
            $pdo->exec('DELETE FROM snapshot_metrics');

            $capped = (new DashboardService($pdo, trendDeadlineMs: 0))->dashboard($root);
            assertCount(1, $capped['trend']);
            assertSame($capped['snapshot_id'], $capped['trend'][0]['snapshot_id']);
            assertSame(true, $capped['trend_truncated']);
            assertSame(null, $capped['deltas']);

            $full = (new DashboardService($pdo))->dashboard($root);
            assertCount(2, $full['trend']);
            assertSame(false, $full['trend_truncated']);
        } finally {
            $this->removeTempTree($root);
        }
    }
}
