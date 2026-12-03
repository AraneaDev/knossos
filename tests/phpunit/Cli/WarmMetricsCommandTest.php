<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Cli;

use Knossos\Cli\CliCommand;
use Knossos\Cli\CliCommandContext;
use Knossos\Cli\CliInputLoader;
use Knossos\Cli\CliOptionParser;
use Knossos\Cli\Command\WarmMetricsCommand;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\SnapshotMetricsWarmer;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\ProjectScanService;
use Knossos\Scan\ScanOptions;
use Knossos\Store\MigrationRunner;
use Knossos\Store\ProjectRepository;
use Knossos\Store\SqliteConnection;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * `knossos warm-metrics`: one warmer per project, run to the end in the
 * foreground, after which the trend needs no time to be whole.
 */
final class WarmMetricsCommandTest extends KnossosTestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = self::scratchPath('knossos-stale-warm-cli');
        mkdir($this->directory, 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTempTree($this->directory);
        parent::tearDown();
    }

    private function database(): string
    {
        return $this->directory . '/knossos.sqlite';
    }

    /**
     * Runs the command and decodes what it printed.
     *
     * @param array<string, list<string>> $options
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function warm(string $projectId, array $options): array
    {
        $context = new CliCommandContext(new CliOptionParser(), new CliInputLoader(), new RuntimeFactory(self::repositoryRoot()), $this->database());
        ob_start();
        try {
            $exit = (new WarmMetricsCommand())->run('warm-metrics', [$projectId], $options + ['json' => ['1']], $context);
        } finally {
            $printed = (string) ob_get_clean();
        }

        return [$exit, json_decode($printed, true, 512, JSON_THROW_ON_ERROR)];
    }

    /**
     * Three scans of a project, each publishing: two retained archives and the active snapshot.
     *
     * @return array{0: PDO, 1: string}
     */
    private function scannedThrice(): array
    {
        $root = $this->directory . '/project';
        $this->copyTree(self::repositoryRoot() . '/tests/Fixtures/turn-brief', $root);
        $pdo = SqliteConnection::open($this->database());
        (new MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();
        $service = new ProjectScanService($pdo, self::repositoryRoot(), [$root]);
        $result = $service->scan($root, new ScanOptions(snapshotRetention: 5));
        $service->scan($root, new ScanOptions(snapshotRetention: 6));
        $service->scan($root, new ScanOptions(snapshotRetention: 5));

        return [$pdo, $result->projectId];
    }

    /**
     * After a warm in the foreground, a trend given no time to compute
     * anything has every point whole: nothing is left out for `time_limit`.
     */
    #[Group('cli')]
    public function testAForegroundWarmLeavesTheTrendWholeWithNoTimeToCompute(): void
    {
        [$pdo, $project] = $this->scannedThrice();
        $cold = ArchitectureQueryService::forDatabase($pdo)->services()->gateQueries->architectureTrends($project, 20, timeoutMs: 0);
        assertSame(['time_limit', 'time_limit'], array_values(array_filter(array_column($cold->data['series'], 'reason'))));
        $pdo->exec('DELETE FROM live_snapshot_metrics');

        [$exit, $report] = $this->warm($project, ['foreground' => ['1']]);

        assertSame(CliCommand::EXIT_OK, $exit);
        assertSame('warmed', $report['status']);
        assertSame(null, $report['stopped']);
        assertSame(4, count($report['warmed']));
        $warm = ArchitectureQueryService::forDatabase($pdo)->services()->gateQueries->architectureTrends($project, 20, timeoutMs: 0);
        assertSame([true, true, true], array_column($warm->data['series'], 'complete'));
        assertSame([], array_values(array_filter(array_column($warm->data['series'], 'reason'))));
        assertSame(false, $warm->data['bounds']['time_limited']);
        unset($pdo);
    }

    /** A second warmer for a project whose warm lock is held exits at once, successfully, having done nothing. */
    #[Group('cli')]
    public function testTheLockRefusesASecondWarmer(): void
    {
        [$pdo, $project] = $this->scannedThrice();
        $pdo->exec('DELETE FROM snapshot_metrics');
        $held = WarmMetricsCommand::lock($this->database(), $project);
        assertSame(true, is_resource($held));
        try {
            assertSame(null, WarmMetricsCommand::lock($this->database(), $project));

            [$exit, $report] = $this->warm($project, ['foreground' => ['1']]);

            assertSame(CliCommand::EXIT_OK, $exit);
            assertSame('busy', $report['status']);
            assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM snapshot_metrics')->fetchColumn());
        } finally {
            fclose($held);
        }
        // Released, it is the next warmer's.
        $again = WarmMetricsCommand::lock($this->database(), $project);
        assertSame(true, is_resource($again));
        fclose($again);
        unset($pdo);
    }

    /**
     * A scan that publishes while a warmer holds the lock: its own warmer
     * finds the lock taken and exits, and the warmer holding it goes on with
     * the new scan once its item is done, so the new scan is warmed all the same.
     */
    #[Group('cli')]
    public function testAWarmerHandsOverToTheScanThatSupersededIt(): void
    {
        [$pdo, $project] = $this->scannedThrice();
        $root = $this->directory . '/project';
        $held = WarmMetricsCommand::lock($this->database(), $project);
        assertSame(true, is_resource($held));
        $reads = 0;
        $published = null;
        // Warmer A, in this process: at the end of its first item, scan B publishes and B's warmer runs.
        $clock = function () use (&$reads, &$published, $pdo, $root, $project): int {
            if (++$reads === 3) {
                $published = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(snapshotRetention: 6))->snapshotId;
                assertSame([CliCommand::EXIT_OK, ['project_id' => $project, 'status' => 'busy']], $this->warm($project, ['foreground' => ['1']]));
            }

            return $reads * 1_000_000_000;
        };
        try {
            $report = SnapshotMetricsWarmer::of(ArchitectureQueryService::forDatabase($pdo)->services(), $clock)->warm($project);
        } finally {
            fclose($held);
        }

        assertSame(true, is_string($published));
        assertSame($published, $report['scan_id']);
        assertSame(1, count($report['superseded']));
        assertSame(null, $report['stopped']);
        assertSame([$published], $pdo->query('SELECT scan_id FROM live_snapshot_metrics')->fetchAll(PDO::FETCH_COLUMN));
        $trend = ArchitectureQueryService::forDatabase($pdo)->services()->gateQueries->architectureTrends($project, 20, timeoutMs: 0);
        assertSame(false, $trend->data['bounds']['time_limited']);
        unset($pdo);
    }

    /**
     * A scan that publishes after the warmer's last look at the active scan,
     * before the lock is released: its own warmer finds the lock taken and
     * exits, and the warmer, once it has released the lock, sees the new scan,
     * takes the lock again and warms it.
     */
    #[Group('cli')]
    public function testAScanPublishedBeforeTheLockIsReleasedIsWarmedAfterIt(): void
    {
        [$pdo, $project] = $this->scannedThrice();
        $root = $this->directory . '/project';
        $services = ArchitectureQueryService::forDatabase($pdo)->services();
        $lock = WarmMetricsCommand::lock($this->database(), $project);
        assertSame(true, is_resource($lock));
        $published = null;
        $budgets = [];
        $warm = function (int $budgetMs) use (&$published, &$budgets, $services, $pdo, $root, $project): array {
            $budgets[] = $budgetMs;
            $report = SnapshotMetricsWarmer::of($services, budgetMs: $budgetMs)->warm($project);
            if ($published === null) {
                // Past the warmer's last look, the lock still held: scan B publishes and B's warmer runs.
                $published = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(snapshotRetention: 6))->snapshotId;
                assertSame([CliCommand::EXIT_OK, ['project_id' => $project, 'status' => 'busy']], $this->warm($project, ['foreground' => ['1']]));
            }

            return $report;
        };

        $report = WarmMetricsCommand::warmHeld($lock, $this->database(), $project, $warm, static fn(): ?string => (new ProjectRepository($pdo))->activeScanOf($project), static fn(): int => hrtime(true));

        assertSame(true, is_string($published));
        assertSame(2, count($budgets));
        assertSame([$published, null], [$report['scan_id'], $report['stopped']]);
        assertSame(1, count($report['superseded']));
        assertSame([$published], $pdo->query('SELECT scan_id FROM live_snapshot_metrics')->fetchAll(PDO::FETCH_COLUMN));
        // Released at the end: the next warmer's.
        $again = WarmMetricsCommand::lock($this->database(), $project);
        assertSame(true, is_resource($again));
        fclose($again);
        unset($pdo);
    }

    /**
     * After the release the hand-over is only tried: a lock another warmer
     * took meanwhile is that warmer's scan to warm, and a spent budget or an
     * unmoved scan ends the run.
     */
    #[Group('cli')]
    public function testTheHandOverYieldsToAnotherWarmerAndToTheBudget(): void
    {
        $round = static fn(string $scan): array => ['project_id' => 'p', 'scan_id' => $scan, 'warmed' => ['live:' . $scan], 'skipped' => [], 'superseded' => [], 'stopped' => null];
        $database = $this->database();
        $held = null;
        $cases = [
            // The new scan's warmer took the lock between the release and the look.
            'lock taken' => [function () use (&$held, $database): string {
                $held = WarmMetricsCommand::lock($database, 'p');

                return 'b';
            }, static fn(int $now): int => $now, 1],
            // Past the 120 s budget, counted from the first warm.
            'budget spent' => [static fn(): string => 'b', static fn(int $now): int => $now === 0 ? 0 : 120_000 * 1_000_000, 1],
            'scan unmoved' => [static fn(): string => 'a', static fn(int $now): int => $now, 1],
            'scan moved' => [static fn(): string => 'b', static fn(int $now): int => 0, 2],
        ];
        foreach ($cases as $case => [$active, $clockAt, $rounds]) {
            $warms = [];
            $carried = [];
            $reads = 0;
            $report = WarmMetricsCommand::warmHeld(
                WarmMetricsCommand::lock($database, 'p'),
                $database,
                'p',
                static function (int $budgetMs, int &$longest) use (&$warms, &$carried, $round): array {
                    $warms[] = $budgetMs;
                    // The first round met a 7 s item; the next starts knowing it.
                    $carried[] = $longest;
                    $longest = max($longest, 7_000_000_000);

                    return $round(count($warms) === 1 ? 'a' : 'b');
                },
                $active,
                static function () use (&$reads, $clockAt): int {
                    return $clockAt($reads++);
                },
            );
            if (is_resource($held)) {
                fclose($held);
                $held = null;
            }

            assertSame($rounds, count($warms), $case);
            assertSame($rounds === 2 ? [0, 7_000_000_000] : [0], $carried, $case);
            assertSame($rounds === 2 ? ['b', ['a'], ['live:a', 'live:b']] : ['a', [], ['live:a']], [$report['scan_id'], $report['superseded'], $report['warmed']], $case);
        }
    }

    /**
     * Without `--foreground` it starts a detached warmer, which the suite's
     * KNOSSOS_NO_WARM keeps from happening; with it and no database, there is
     * nothing to warm.
     */
    #[Group('cli')]
    public function testWithWarmingOffOrNoDatabaseNothingRuns(): void
    {
        assertSame([CliCommand::EXIT_OK, ['project_id' => 'p', 'status' => 'not_started']], $this->warm('p', []));
        assertSame([CliCommand::EXIT_OK, ['project_id' => 'p', 'status' => 'no_database']], $this->warm('p', ['foreground' => ['1']]));
        assertSame(false, is_file($this->database()));
    }
}
