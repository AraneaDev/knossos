<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Closure;
use Knossos\Query\AnswerInputs;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\DashboardPictures;
use Knossos\Query\SnapshotMetricsWarmer;
use Knossos\Query\StoredAnswers;
use Knossos\Query\StoredHealth;
use Knossos\Store\MigrationRunner;
use Knossos\Store\SqliteConnection;
use Knossos\Store\SqliteGraphRepository;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * What a scan leaves uncached is computed after it, in a bounded order: the
 * live graph's trend point, the newest archive's gate figures (the default
 * baseline of the next review), then the archives' trend figures, newest
 * first. A warm stops at its budget, at a failure, and once another scan is
 * active, keeping what it stored.
 */
final class SnapshotMetricsWarmerTest extends KnossosTestCase
{
    /**
     * Three retained snapshots, oldest first, and the active one after them.
     *
     * @return array{0: PDO, 1: string, 2: list<string>, 3: string}
     */
    private function threeArchives(?PDO $pdo = null): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture(pdo: $pdo);
        $project = $ids['project'];
        $repository->completeScan($project, $ids['scan']);
        $archived = [];
        $active = $ids['scan'];
        foreach (['b', 'c', 'd'] as $name) {
            $repository->archiveActiveSnapshot($project, hash('sha256', '{}'), 5);
            $archived[] = $active;
            $active = StableId::scan($project, 'warm-' . $name);
            $repository->createScan($active, $project, 'incremental', hash('sha256', 'scanner-' . $name));
            $repository->completeScan($project, $active);
        }

        return [$pdo, $project, $archived, $active];
    }

    /** A warmer over `$pdo`'s services, the clock and budget given to it alone. */
    private static function warmer(PDO $pdo, ?Closure $clock = null, int $budgetMs = SnapshotMetricsWarmer::BUDGET_MS): SnapshotMetricsWarmer
    {
        return SnapshotMetricsWarmer::of(ArchitectureQueryService::forDatabase($pdo)->services(), $clock, $budgetMs);
    }

    /** @return list<string> the scan ids `$table` holds a row for, sorted */
    private static function rows(PDO $pdo, string $table): array
    {
        $rows = array_map('strval', $pdo->query('SELECT scan_id FROM ' . $table)->fetchAll(PDO::FETCH_COLUMN));
        sort($rows);

        return $rows;
    }

    /** A clock a second later on every read. */
    private static function ticking(): Closure
    {
        $now = 0;

        return static function () use (&$now): int {
            return $now += 1_000_000_000;
        };
    }

    #[Group('query')]
    public function testItWarmsTheLivePointTheBaselineThenTheArchivesNewestFirst(): void
    {
        [$pdo, $project, [$oldest, $middle, $newest], $active] = $this->threeArchives();

        $report = self::warmer($pdo)->warm($project);

        assertSame(['live:' . $active, 'health:' . $active, 'baseline:' . $newest, 'archive:' . $newest, 'archive:' . $middle, 'archive:' . $oldest], $report['warmed']);
        assertSame(null, $report['stopped']);
        assertSame($active, $report['scan_id']);
        $archives = [$oldest, $middle, $newest];
        sort($archives);
        assertSame($archives, self::rows($pdo, 'snapshot_metrics'));
        assertSame([$newest], self::rows($pdo, 'snapshot_gate_figures'));
        assertSame([$active], self::rows($pdo, 'live_snapshot_metrics'));

        // Warm, a trend with no time at all to compute anything is whole.
        $trends = ArchitectureQueryService::forDatabase($pdo)->services()->gateQueries->architectureTrends($project, 20, timeoutMs: 0);
        assertSame([true, true, true, true], array_column($trends->data['series'], 'complete'));
        assertSame(false, $trends->data['bounds']['time_limited']);
        assertSame(false, $trends->truncated);

        // Nothing is left for a second warm to do.
        assertSame([], self::warmer($pdo)->warm($project)['warmed']);
    }

    /**
     * A project whose pane was opened before has a picture; the warmer
     * renews it for the scan it runs after, with the options it was read for.
     */
    #[Group('query')]
    public function testItRenewsTheDashboardPictureOfAProjectThatHasOne(): void
    {
        [$pdo, $project, , $active] = $this->threeArchives();
        $pictures = new DashboardPictures($pdo);
        self::warmer($pdo)->warm($project);
        assertSame(null, $pictures->of($project));

        $options = ['fan_in_threshold' => 7, 'boundary_axes' => 3];
        $pictures->put($project, 'older-scan', $options, ['status' => 'ok'], 1);
        assertSame(['picture:' . $active], self::warmer($pdo)->warm($project)['warmed']);

        $renewed = $pictures->of($project);
        assertSame($active, $renewed['scan_id'] ?? null);
        assertSame($options, $renewed['options'] ?? null);
        assertSame('ok', $renewed['dashboard']['status'] ?? null);
        assertSame([], self::warmer($pdo)->warm($project)['warmed']);
    }

    /**
     * The history of a scan may be indexed after the health answer was ranked
     * without it: the warm ends with the answer that knows it.
     */
    #[Group('query')]
    public function testHistoryThatLandsDuringTheWarmIsInTheAnswerItLeaves(): void
    {
        [$pdo, $project] = $this->threeArchives();
        $services = ArchitectureQueryService::forDatabase($pdo)->services();
        $asked = 0;
        $history = static function () use (&$asked): ?string {
            // Known from the fifth look on: after the answer was computed and kept.
            return ++$asked > 4 ? 'generation' : null;
        };
        $health = new StoredHealth($services->healthQueries, new AnswerInputs($pdo, $history), new StoredAnswers($pdo));

        (new SnapshotMetricsWarmer($pdo, $services->gateQueries, $services->catalogQueries, health: $health))->warm($project);

        assertSame(true, $asked > 4);
        assertSame(true, $health->settled($project));
    }

    /**
     * Each item is started only when, taking as long as the longest so far,
     * it would end within the budget: here every item takes a second and the
     * budget holds four.
     */
    #[Group('query')]
    public function testItStopsAtItsBudgetKeepingWhatItStored(): void
    {
        [$pdo, $project, [, , $newest], $active] = $this->threeArchives();

        $report = self::warmer($pdo, self::ticking(), 9500)->warm($project);

        assertSame(['live:' . $active, 'health:' . $active, 'baseline:' . $newest, 'archive:' . $newest], $report['warmed']);
        assertSame('time_limit', $report['stopped']);
        assertSame([$newest], self::rows($pdo, 'snapshot_metrics'));

        $none = self::warmer($pdo, self::ticking(), 0)->warm($project);
        assertSame([], $none['warmed']);
        assertSame('time_limit', $none['stopped']);
    }

    /**
     * The longest item is read in and left updated: a run handed a history of
     * items as long as its whole budget starts none, and a run that warmed
     * leaves the longest it met for the next.
     */
    #[Group('query')]
    public function testTheLongestItemIsCarriedInAndOut(): void
    {
        [$pdo, $project] = $this->threeArchives();
        $longest = 8_000 * 1_000_000;

        $report = self::warmer($pdo, self::ticking(), 7500)->warm($project, $longest);

        assertSame([[], 'time_limit'], [$report['warmed'], $report['stopped']]);
        $fresh = 0;
        self::warmer($pdo, self::ticking(), 7500)->warm($project, $fresh);
        assertSame(true, $fresh > 0);
    }

    /**
     * Once another scan is active, the warmer finishes its item and goes on
     * with that scan: the newer scan's own warmer finds the lock taken and
     * exits, so this one must warm it.
     */
    #[Group('query')]
    public function testWhenTheActiveScanChangesItGoesOnWithTheNewScan(): void
    {
        [$pdo, $project, [$oldest, $middle, $newest], $first] = $this->threeArchives();
        $repository = new SqliteGraphRepository($pdo);
        $next = StableId::scan($project, 'warm-next');
        $reads = 0;
        // The third read of the clock is the end of the first item: another scan publishes then.
        $clock = static function () use (&$reads, $repository, $project, $next): int {
            if (++$reads === 3) {
                $repository->createScan($next, $project, 'incremental', hash('sha256', 'scanner-next'));
                $repository->completeScan($project, $next);
            }

            return $reads * 1_000_000_000;
        };

        $report = self::warmer($pdo, $clock)->warm($project);

        assertSame(['live:' . $first, 'live:' . $next, 'health:' . $next, 'baseline:' . $newest, 'archive:' . $newest, 'archive:' . $middle, 'archive:' . $oldest], $report['warmed']);
        assertSame([$first], $report['superseded']);
        assertSame($next, $report['scan_id']);
        assertSame(null, $report['stopped']);
        assertSame([$next], self::rows($pdo, 'live_snapshot_metrics'));
    }

    /** A warmed point is the figures a cold read computes for the same scan, archive and baseline alike. */
    #[Group('query')]
    public function testWarmedFiguresEqualTheColdComputation(): void
    {
        [$pdo, $project, [, , $newest]] = $this->threeArchives();
        $gate = static fn(): array => ArchitectureQueryService::forDatabase($pdo)->services()->gateQueries->qualityGate($project, $newest, ['new_cycles' => 0, 'error_diagnostics' => 100])->data;
        $trend = static fn(): array => ArchitectureQueryService::forDatabase($pdo)->services()->gateQueries->architectureTrends($project, 20)->data['series'];
        $coldTrend = $trend();
        $coldGate = $gate();
        $coldRows = [];
        foreach (['snapshot_metrics', 'snapshot_gate_figures', 'live_snapshot_metrics'] as $table) {
            $coldRows[$table] = $pdo->query('SELECT scan_id, payload_json FROM ' . $table . ' ORDER BY scan_id')->fetchAll();
            $pdo->exec('DELETE FROM ' . $table);
        }

        assertSame(6, count(self::warmer($pdo)->warm($project)['warmed']));

        foreach ($coldRows as $table => $rows) {
            assertSame($rows, $pdo->query('SELECT scan_id, payload_json FROM ' . $table . ' ORDER BY scan_id')->fetchAll(), $table);
        }
        assertSame($coldTrend, $trend());
        assertSame($coldGate, $gate());
    }

    /**
     * An archive that cannot be read stops the warm: what was stored before
     * stays as it was, and nothing more is stored.
     */
    #[Group('query')]
    public function testAFailingItemStopsTheWarmAndLeavesTheCacheAsItWas(): void
    {
        [$pdo, $project, [$oldest, $middle, $newest], $active] = $this->threeArchives();
        ArchitectureQueryService::forDatabase($pdo)->services()->gateQueries->architectureTrends($project, 20);
        $kept = $pdo->query('SELECT scan_id, payload_json FROM snapshot_metrics ORDER BY scan_id')->fetchAll();
        $pdo->exec("UPDATE scan_snapshots SET payload_json = 'unreadable' WHERE scan_id = '" . $newest . "'");

        $report = self::warmer($pdo)->warm($project);

        assertSame(['health:' . $active], $report['warmed']);
        assertSame('failed', $report['stopped']);
        assertSame($kept, $pdo->query('SELECT scan_id, payload_json FROM snapshot_metrics ORDER BY scan_id')->fetchAll());
        assertSame([], self::rows($pdo, 'snapshot_gate_figures'));
        assertSame(3, count($kept), 'The trend did not cache the archives, so this test checked nothing.');
        unset($oldest, $middle);
    }

    #[Group('query')]
    public function testAProjectWithoutAnActiveScanHasNothingToWarm(): void
    {
        [$pdo] = $this->storeFixture();

        assertSame(['project_id' => 'unknown', 'scan_id' => null, 'warmed' => [], 'skipped' => [], 'superseded' => [], 'stopped' => 'no_active_scan'], self::warmer($pdo)->warm('unknown'));
    }

    /**
     * The warmer reads in transactions of its own and stores through the
     * cache, which never waits: before each statement it prepares, another
     * connection takes the write lock at once, so a scan running beside it
     * is never kept waiting.
     */
    #[Group('query')]
    public function testItNeverHoldsTheWriteLockWhileItComputes(): void
    {
        $root = self::scratchPath('knossos-stale-warm');
        mkdir($root);
        try {
            $path = $root . '/knossos.sqlite';
            $setup = SqliteConnection::open($path);
            (new MigrationRunner($setup, self::repositoryRoot() . '/migrations'))->migrate();
            unset($setup);
            $writer = SqliteConnection::open($path);
            $writer->exec('PRAGMA busy_timeout = 0');
            $seen = new \ArrayObject(['probes' => 0, 'blocked' => 0]);
            $probe = static function () use ($writer, $seen): void {
                $seen['probes']++;
                try {
                    $writer->exec('BEGIN IMMEDIATE');
                    $writer->exec('COMMIT');
                } catch (\PDOException) {
                    $seen['blocked']++;
                }
            };
            $pdo = new ProbingPdo('sqlite:' . $path, $probe);
            $pdo->exec('PRAGMA busy_timeout = 5000');
            [, $project] = $this->threeArchives($pdo);
            // The fixture's own writes are not the warmer's.
            $seen->exchangeArray(['probes' => 0, 'blocked' => 0]);

            $report = self::warmer($pdo)->warm($project);

            assertSame(6, count($report['warmed']));
            assertSame(true, $seen['probes'] > 10, 'The warmer prepared too few statements for the probe to mean anything.');
            assertSame(0, $seen['blocked']);
            unset($pdo, $writer);
        } finally {
            $this->removeTempTree($root);
        }
    }
}

/** A connection that runs a probe before every statement it prepares or queries. */
final class ProbingPdo extends PDO
{
    /** @param Closure(): void $probe */
    public function __construct(string $dsn, private Closure $probe)
    {
        parent::__construct($dsn, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $this->exec('PRAGMA foreign_keys = ON');
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        ($this->probe)();

        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        ($this->probe)();

        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}
