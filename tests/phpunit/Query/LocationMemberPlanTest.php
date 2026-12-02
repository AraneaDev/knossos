<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\Group;

/**
 * The reads behind suggest_location's members: the count per boundary, each
 * boundary's share of members, and the files of the members a page cites.
 * Each names its index, so it seeks on SQLite 3.46 as on 3.54; each is found
 * by its columns, not its hint, so a lost seed or index shows as a scan here.
 */
#[Group('query')]
final class LocationMemberPlanTest extends KnossosTestCase
{
    public function testMembersAreCountedFromTheBoundaryIndexAlone(): void
    {
        $plans = $this->plansOf('SELECT boundary_id, COUNT(*) FROM boundary_memberships ');

        self::assertCount(1, $plans);
        self::assertStringContainsString('SEARCH boundary_memberships USING COVERING INDEX boundary_memberships_project_boundary_idx (project_id=?)', $plans[0][0]);
        self::assertStringNotContainsString('TEMP B-TREE', $plans[0][0]);
    }

    /** In the key's node order, so the members a capped boundary scores do not hang on the order a scan wrote them in. */
    public function testEachBoundarysShareIsReadByBoundaryWithoutASort(): void
    {
        $plans = $this->plansOf('SELECT bm.boundary_id, n.id, n.kind, n.canonical_name, n.display_name, n.start_line, n.end_line FROM boundary_memberships bm ');

        self::assertCount(1, $plans);
        self::assertStringContainsString('SEARCH bm USING INDEX sqlite_autoindex_boundary_memberships_1 (boundary_id=?)', $plans[0][0]);
        self::assertStringContainsString('SEARCH n USING INDEX sqlite_autoindex_nodes_1 (id=?)', $plans[0][0]);
        self::assertStringNotContainsString('TEMP B-TREE', $plans[0][0]);
        // Once per boundary: Billing and Shipping.
        self::assertSame(2, $plans[0][1]);
    }

    public function testOnlyTheCitedMembersFilesAreReadByKey(): void
    {
        $plans = $this->plansOf('SELECT n.id, f.relative_path FROM nodes n ');

        self::assertCount(1, $plans);
        self::assertStringContainsString('SEARCH n USING INDEX sqlite_autoindex_nodes_1 (id=?)', $plans[0][0]);
        self::assertStringNotContainsString('SCAN n', $plans[0][0]);
        self::assertStringContainsString('SEARCH f USING INDEX sqlite_autoindex_files_1 (id=?)', $plans[0][0]);
        self::assertStringNotContainsString('SCAN f', $plans[0][0]);
        // The two billing members match the description; the shipping one does not.
        self::assertCount(2, json_decode((string) $plans[0][2][0], true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * The distinct plans of the statements containing `$needle` that one
     * suggestion runs, each with how often it ran and its first run's parameters.
     *
     * Billing holds Checkout and InvoiceService; Shipping holds a class of its own.
     *
     * @return list<array{0: string, 1: int, 2: array<mixed>}>
     */
    private function plansOf(string $needle): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $billing = StableId::boundary($project, 'Billing', 'explicit');
        $repository->saveBoundary($billing, $project, 'Billing', ['path_prefix' => 'src'], 'explicit', $ids['scan']);
        foreach (['checkout', 'invoice'] as $key) {
            $repository->saveBoundaryMembership($billing, $project, $ids[$key], $ids['scan']);
        }
        $shipping = StableId::boundary($project, 'Shipping', 'explicit');
        $repository->saveBoundary($shipping, $project, 'Shipping', ['path_prefix' => 'lib'], 'explicit', $ids['scan']);
        $parcel = StableId::symbol($project, 'php', 'class', 'Lib\\Parcel');
        $repository->saveNode($parcel, $project, 'php', 'class', 'Lib\\Parcel', 'Parcel', null, $ids['file'], 1, 2, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
        $repository->saveBoundaryMembership($shipping, $project, $parcel, $ids['scan']);
        $repository->completeScan($project, $ids['scan']);

        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class]);
        RecordingStatement::drain();
        try {
            $result = ArchitectureQueryService::forDatabase($pdo)->services()->locationQueries->suggestLocation($project, 'checkout invoice');
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        self::assertSame(3, $result->data['bounds']['members_examined']);
        $plans = [];
        foreach (RecordingStatement::drain() as [$sql, $params]) {
            if (str_contains($sql, $needle)) {
                $plan = implode(' | ', RecordingStatement::plan($pdo, $sql, $params));
                $plans[$plan] ??= [$plan, 0, $params ?? []];
                ++$plans[$plan][1];
            }
        }
        self::assertNotSame([], $plans, sprintf('No statement containing "%s" ran, so this test checked nothing.', $needle));

        return array_values($plans);
    }
}
