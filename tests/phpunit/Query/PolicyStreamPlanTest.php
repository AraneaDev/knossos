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
 * The reads around the policy check's narrow edge stream: the membership map,
 * the per-target lookup for targets in no boundary, and the fill-in of the
 * listed violations. Each names its index, so it seeks on SQLite 3.46 as on
 * 3.54, and the fill-in reads the listed edges and no others. Each is found
 * by its text without the hint, so a hint taken away shows as a changed plan
 * rather than as a statement that never ran.
 */
#[Group('query')]
final class PolicyStreamPlanTest extends KnossosTestCase
{
    public function testTheMembershipMapIsReadFromTheCoveringIndex(): void
    {
        $plans = $this->plansOf('SELECT node_id, boundary_id FROM boundary_memberships ', 100);

        self::assertStringContainsString('USING COVERING INDEX boundary_memberships_project_node_idx (project_id=?)', $plans[0][0]);
    }

    public function testTheListingOrderOfBoundariesIsReadFromTheProjectIndex(): void
    {
        $plans = $this->plansOf('SELECT id FROM boundaries ', 100);

        self::assertStringContainsString('SEARCH boundaries USING INDEX boundaries_project_idx (project_id=?)', $plans[0][0]);
    }

    /**
     * Found by its columns, not its hint: without the hint the planner still
     * seeks the primary key, and a lookup that lost its `id IN` seed, or the
     * key it seeks, scans the nodes and fails here.
     */
    public function testTargetsInNoBoundaryAreLookedUpByTheirKeysTogether(): void
    {
        $plans = $this->plansOf("SELECT id, kind, json_extract(attributes_json, '$.external') AS external FROM nodes ", 100);

        self::assertStringContainsString('SEARCH nodes USING INDEX sqlite_autoindex_nodes_1 (id=?)', $plans[0][0]);
        self::assertStringNotContainsString('SCAN nodes', $plans[0][0]);
        // One statement for the check, run once for both distinct targets: the vendor class and InvoiceService.
        self::assertCount(1, $plans);
        self::assertSame(1, $plans[0][1]);
        self::assertCount(2, $plans[0][2]);
    }

    public function testOnlyTheListedViolationsAreFilledInByKey(): void
    {
        $plans = $this->plansOf('target.canonical_name AS target_name FROM edges e ', 2);

        self::assertCount(1, $plans);
        self::assertStringContainsString('SEARCH e USING INDEX sqlite_autoindex_edges_1 (id=?)', $plans[0][0]);
        self::assertStringNotContainsString('SCAN e', $plans[0][0]);
        // Three edges break the policy; a page of two reads two.
        self::assertCount(2, json_decode((string) $plans[0][2][0], true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * The distinct plans of the statements containing `$needle` a check with
     * page size `$limit` runs, each with how often it ran and its first run's parameters.
     *
     * Checkout (in Backend) calls InvoiceService (in none) once and a vendor
     * class twice; the policy denies both kinds of outsider.
     *
     * @return list<array{0: string, 1: int, 2: array<mixed>}>
     */
    private function plansOf(string $needle, int $limit): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $vendor = StableId::symbol($project, 'php', 'external_class', 'Vendor\\Client');
        $repository->saveNode($vendor, $project, 'php', 'external_class', 'Vendor\\Client', 'Client', null, null, null, null, 'ast', 'certain', [], 'knossos.external', $ids['scan']);
        foreach (['15', '16'] as $line) {
            $repository->saveEdge(StableId::edge($project, 'calls', $ids['checkout'], $vendor, $line), $project, 'calls', $ids['checkout'], $vendor, $ids['file'], (int) $line, (int) $line, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
        }
        $backend = StableId::boundary($project, 'Backend', 'explicit');
        $repository->saveBoundary($backend, $project, 'Backend', ['path_prefix' => 'src'], 'explicit', $ids['scan']);
        $repository->saveBoundaryMembership($backend, $project, $ids['checkout'], $ids['scan']);
        $repository->completeScan($project, $ids['scan']);

        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class]);
        RecordingStatement::drain();
        try {
            $data = ArchitectureQueryService::forDatabase($pdo)->services()->policyQueries->checkArchitecture($project, [
                ['id' => 'no-outsiders', 'from_boundary' => $backend, 'deny_targets' => ['@external', '@unassigned']],
            ], limit: $limit)->data;
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        self::assertSame(3, $data['bounds']['violation_count']);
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
