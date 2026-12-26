<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ProjectCatalogQueryService;
use Knossos\Store\MigrationRunner;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/** Listing a project's snapshots never touches the rows that hold their payload. */
final class SnapshotListingPlanTest extends KnossosTestCase
{
    #[Group('query')]
    public function testListingSnapshotsReadsNoPayload(): void
    {
        $pdo = new class ('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]) extends PDO {
            /** @var list<string> */
            public array $prepared = [];

            /** @param array<int, mixed> $options */
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                $this->prepared[] = $query;

                return parent::prepare($query, $options);
            }
        };
        (new MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();
        [, $repository, $ids] = $this->storeFixture(pdo: $pdo);
        $repository->completeScan($ids['project'], $ids['scan']);

        $pdo->prepared = [];
        (new ProjectCatalogQueryService($pdo))->listSnapshots($ids['project']);

        $details = [];
        foreach (preg_grep('/scan_snapshots ss/', $pdo->prepared) ?: [] as $query) {
            $plan = $pdo->prepare('EXPLAIN QUERY PLAN ' . $query);
            $plan->execute();
            $details = [...$details, ...array_column($plan->fetchAll(), 'detail')];
        }
        $snapshots = array_values(preg_grep('/\bss\b/', $details) ?: []);
        self::assertNotSame([], $snapshots);
        foreach ($snapshots as $detail) {
            self::assertStringContainsString('COVERING INDEX scan_snapshots_listing_idx', $detail);
        }
    }
}
