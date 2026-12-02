<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\AbstractArchitectureQueryService;
use Knossos\Query\EdgePage;
use Knossos\Query\Truncation;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\Group;

/**
 * A class's members are sought by the class on `edges_project_source_idx`,
 * and each page of a node's inbound edges is sought on `edges_target_idx` from
 * the last rowid read: a keyset, so a page costs its own rows, never a read
 * of the node's earlier edges or of the project's.
 */
#[Group('query')]
final class EdgePagingPlanTest extends KnossosTestCase
{
    public function testEachPageIsSoughtFromTheLastRowidOnTheTargetIndex(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        // A covering index the planner would take for the members if the read did not name its own:
        // without the hint the plan below changes, so the test sees the hint go.
        $pdo->exec('CREATE INDEX test_members_lure ON edges(project_id, source_id, kind, target_id)');
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class]);
        RecordingStatement::drain();
        try {
            EdgePage::fetchAll($pdo, $ids['project'], $ids['checkout'], AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, static fn(): bool => false, new Truncation(), withMembers: true);
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }

        $recorded = RecordingStatement::drain();
        // The class's members, sought by the class on the source index.
        $members = array_values(array_filter($recorded, static fn(array $run): bool => str_starts_with($run[0], 'SELECT target_id FROM edges')));
        self::assertSame(1, count($members));
        self::assertSame(
            ['SEARCH edges USING INDEX edges_project_source_idx (project_id=? AND source_id=? AND kind=?)'],
            array_map('strval', RecordingStatement::plan($pdo, $members[0][0], $members[0][1])),
        );
        $pages = array_values(array_filter($recorded, static fn(array $run): bool => str_contains($run[0], 'e.rowid > ?')));
        self::assertNotSame([], $pages, 'No page was read, so this test checked nothing.');
        foreach ($pages as [$sql, $params]) {
            $plan = array_map('strval', RecordingStatement::plan($pdo, $sql, $params));
            self::assertSame(1, count(array_filter($plan, static fn(string $detail): bool => $detail === 'SEARCH e USING INDEX edges_target_idx (target_id=? AND rowid>?)')), implode("\n", $plan));
            self::assertSame([], array_values(array_filter($plan, static fn(string $detail): bool => str_starts_with($detail, 'SCAN') || str_contains($detail, 'TEMP B-TREE'))), implode("\n", $plan));
        }
    }
}
