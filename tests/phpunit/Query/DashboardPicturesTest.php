<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\DashboardPictures;
use Knossos\Query\DashboardService;
use Knossos\Query\ReadProgress;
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
