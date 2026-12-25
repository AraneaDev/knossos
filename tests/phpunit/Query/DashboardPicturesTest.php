<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\DashboardPictures;
use Knossos\Query\DashboardService;
use Knossos\Query\PanePages;
use Knossos\Query\QueryServices;
use Knossos\Query\ReadProgress;
use Knossos\Store\MigrationRunner;
use Knossos\Store\SqliteConnection;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * The dashboard a pane opens on before its own read is done: the last one
 * read, for the same options, with the age and drift of now; and what that
 * read says about where it is.
 */
final class DashboardPicturesTest extends KnossosTestCase
{
    /** @return array{0: PDO, 1: string, 2: string, 3: string} the database, the project, its root and its active scan */
    private function scanned(): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $root = (string) $pdo->query('SELECT root_realpath FROM projects')->fetchColumn();

        return [$pdo, $ids['project'], $root, $ids['scan']];
    }

    #[Group('query')]
    public function testAReadIsKeptAndHandedOutForTheSameOptionsOnly(): void
    {
        [$pdo, , $root] = $this->scanned();
        $service = new DashboardService($pdo);
        assertSame(['status' => 'none', 'project_root' => $root], $service->stored($root, 20, 12));

        $read = $service->dashboard($root, 20, 12);
        $stored = $service->stored($root, 20, 12);
        assertSame(true, $stored['stored']);
        unset($stored['stored'], $stored['freshness'], $read['freshness']);
        ksort($stored);
        ksort($read);
        assertSame(json_encode($read), json_encode($stored));

        assertSame('none', $service->stored($root, 21, 12)['status']);
        assertSame('none', $service->stored($root, 20, 13)['status']);
        assertSame('unscanned', $service->stored('/no/such/project')['status']);
    }

    /** @return array{0: EdgeReads, 1: string, 2: string, 3: string, 4: \Knossos\Store\SqliteGraphRepository} a database on disk with its edge reads counted, the project, its root and its scan */
    private function scannedOnDisk(int $classes = 0): array
    {
        $database = self::scratchDirectory('knossos-pane') . '/graph.sqlite';
        (new MigrationRunner(SqliteConnection::open($database), self::repositoryRoot() . '/migrations'))->migrate();
        $pdo = new EdgeReads('sqlite:' . $database);
        [, $repository, $ids] = $this->storeFixture(pdo: $pdo);
        for ($n = 0; $n < $classes; ++$n) {
            $node = StableId::symbol($ids['project'], 'php', 'class', 'App\\Extra' . $n);
            $repository->saveNode($node, $ids['project'], 'php', 'class', 'App\\Extra' . $n, 'Extra' . $n, null, $ids['file'], 1, 2, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
            $repository->saveEdge(StableId::edge($ids['project'], 'calls', $node, $ids['invoice'], (string) $n), $ids['project'], 'calls', $node, $ids['invoice'], $ids['file'], 1, 1, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
        }
        $repository->completeScan($ids['project'], $ids['scan']);
        $root = self::scratchDirectory('knossos-pane-root');
        $pdo->prepare('UPDATE projects SET root_realpath = ?')->execute([$root]);

        return [$pdo, $ids['project'], $root, $database, $repository];
    }

    #[Group('query')]
    public function testAnUnchangedProjectIsNotReadAgain(): void
    {
        [$pdo, , $root] = $this->scannedOnDisk();
        $service = DashboardService::patient($pdo);
        $first = $service->dashboard($root);
        self::assertGreaterThan(0, $pdo->edgeReads);

        $pdo->edgeReads = 0;
        $second = $service->dashboard($root);

        assertSame(0, $pdo->edgeReads);
        unset($first['freshness'], $second['freshness']);
        self::assertEquals($first, $second);
        // Another question is another read.
        $service->dashboard($root, 7);
        self::assertGreaterThan(0, $pdo->edgeReads);
    }

    #[Group('query')]
    public function testANoteOrMarkMakesThePaneReadAgain(): void
    {
        [$pdo, $project, $root] = $this->scannedOnDisk();
        $service = DashboardService::patient($pdo);
        assertSame(0, $service->dashboard($root)['notes']['total']);

        $pdo->exec("INSERT INTO annotations(project_id, canonical_name, kind, value, created_at, updated_at) VALUES ('$project', 'App\\Checkout', 'note', 'a fact', '2026-01-01', '2026-01-01')");

        assertSame(1, $service->dashboard($root)['notes']['total']);
    }

    /** A note goes stale when a file it rests on is edited, which no scan and no stored row says. */
    #[Group('query')]
    public function testANoteGoneStaleSinceTheReadIsCounted(): void
    {
        [$pdo, $project, $root] = $this->scannedOnDisk();
        file_put_contents($root . '/README.md', 'as noted');
        QueryServices::wire($pdo)->annotationQueries->upsertAnnotation($project, 'App\\Checkout', 'note', 'the README says so', execute: true, evidencePaths: ['README.md']);
        $service = DashboardService::patient($pdo);
        assertSame(0, $service->dashboard($root)['notes']['stale']);
        file_put_contents($root . '/README.md', 'edited');

        $pdo->edgeReads = 0;
        assertSame(1, $service->dashboard($root)['notes']['stale']);
        assertSame(0, $pdo->edgeReads);
    }

    /** How old the scan is and what drifted since are of now, whoever computed the rest. */
    #[Group('query')]
    public function testFreshnessIsNeverReused(): void
    {
        [$pdo, , $root] = $this->scannedOnDisk();
        $service = DashboardService::patient($pdo);
        $before = $service->dashboard($root)['freshness'];
        mkdir($root . '/src');
        file_put_contents($root . '/src/Checkout.php', '<?php // edited');
        $pdo->exec("UPDATE scans SET finished_at = '2020-01-01T00:00:00+00:00'");

        $pdo->edgeReads = 0;
        $after = $service->dashboard($root)['freshness'];

        assertSame(0, $pdo->edgeReads);
        self::assertGreaterThan($before['age_seconds'] ?? 0, $after['age_seconds']);
        self::assertNotSame($before['drifted'], $after['drifted']);
    }

    /** A read that was cut short is no answer to keep. */
    #[Group('query')]
    public function testAReadThatRanOutOfTimeIsReadAgain(): void
    {
        [$pdo, , $root] = $this->scannedOnDisk();
        $now = 0;
        $late = static function () use (&$now): int {
            return $now += 120_000_000_000;
        };
        (new DashboardService($pdo, clock: $late))->dashboard($root);
        assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM stored_answers')->fetchColumn());
    }

    /** The page handles of a read expire within minutes; a reused read issues its own. */
    #[Group('query')]
    public function testShowMoreStillWorksOnAReusedRead(): void
    {
        // More components than one page lists.
        [$pdo, , $root, $database] = $this->scannedOnDisk(70);
        // The warmer reads without a pane, so without handles.
        $service = DashboardService::patient($pdo);
        assertSame(false, isset($service->dashboard($root)['pages']['hubs']));

        $pdo->edgeReads = 0;
        $reused = $service->dashboard($root, pages: new PanePages($pdo, $database, $root));
        assertSame(0, $pdo->edgeReads);
        $computed = (new DashboardService($pdo, cycleLimit: 49))->dashboard($root, pages: new PanePages($pdo, $database, $root));
        $page = static fn(array $dashboard, string $section): array => (new PanePages($pdo, $database))->resume($root, (string) $dashboard['pages'][$section]);
        putenv('KNOSSOS_ALLOWED_ROOTS=' . $root);
        try {
            foreach (['hubs', 'hotspots'] as $section) {
                assertSame('ok', $page($reused, $section)['status']);
                assertSame($page($computed, $section)['rows'], $page($reused, $section)['rows']);
            }
        } finally {
            putenv('KNOSSOS_ALLOWED_ROOTS');
        }
    }

    /** Figures from before the last scan are stale whatever the graph is, and as old as they are now. */
    #[Group('query')]
    public function testAPictureOfAnOlderScanIsStaleAndAged(): void
    {
        [$pdo, $project, $root] = $this->scanned();
        $dashboard = ['status' => 'ok', 'snapshot_id' => 'older', 'freshness' => ['state' => 'fresh', 'age_seconds' => 5, 'drift_files' => 0]];
        (new DashboardPictures($pdo))->put($project, 'older', ['fan_in_threshold' => 20, 'boundary_axes' => 12], $dashboard, time() - 3600);

        $stored = (new DashboardService($pdo))->stored($root);
        assertSame('older', $stored['snapshot_id']);
        assertSame('stale', $stored['freshness']['state']);
        assertSame(true, $stored['freshness']['age_seconds'] >= 3605 && $stored['freshness']['age_seconds'] < 3665);
        assertSame(0, $stored['freshness']['drift_files']);
    }

    #[Group('query')]
    public function testAPictureThisCodeCannotReadIsNone(): void
    {
        [$pdo, $project, $root] = $this->scanned();
        $service = new DashboardService($pdo);
        foreach (['format = 0', "format = 1, payload_json = '{'", "payload_json = '1'", "payload_json = '{}', options_json = '{}'"] as $broken) {
            $service->dashboard($root);
            assertSame('ok', $service->stored($root)['status']);
            $pdo->exec('UPDATE dashboard_pictures SET ' . $broken);
            assertSame('none', $service->stored($root)['status'], $broken);
        }
        $pdo->exec('DELETE FROM dashboard_pictures');
        // A name JSON cannot hold stores nothing, and does not fail the read.
        (new DashboardPictures($pdo))->put($project, 's', ['fan_in_threshold' => 20, 'boundary_axes' => 12], ['name' => "\xff"], 1);
        assertSame('none', $service->stored($root)['status']);
    }

    #[Group('query')]
    public function testAReadSaysEachStepAsItBegins(): void
    {
        [$pdo, , $root] = $this->scanned();
        $lines = [];
        $progress = new ReadProgress(static function (string $line) use (&$lines): void {
            $lines[] = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
        });
        assertSame('ok', DashboardService::patient($pdo, $progress)->dashboard($root)['status']);

        assertSame(ReadProgress::STEPS, array_column($lines, 'step'));
        assertSame([1, 2, 3, 4, 5], array_column($lines, 'done'));
        assertSame(['event' => 'progress', 'stage' => 'read', 'step' => 'health', 'language' => null, 'done' => 1, 'total' => 5], array_diff_key($lines[0], ['elapsed_ms' => 0]));
    }
}

/** Counts the statements that read the edges. */
final class EdgeReads extends PDO
{
    public int $edgeReads = 0;

    public function __construct(string $dsn)
    {
        parent::__construct($dsn, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->exec('PRAGMA foreign_keys = ON');
    }

    /** @param array<int, mixed> $options */
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->edgeReads += preg_match('/\b(FROM|JOIN) edges\b/', $query);

        return parent::prepare($query, $options);
    }
}
