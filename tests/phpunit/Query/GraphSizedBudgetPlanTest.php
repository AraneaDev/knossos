<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\GraphSizedBudget;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\SyntheticGraph;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\Group;

/**
 * The edge count behind an omitted `timeout_ms` reads one project's range of
 * the narrowest edge index and no table row: it runs before every walk tool
 * that leaves its budget to the graph, so it must stay a few milliseconds
 * (12 ms for this repository's 156k edges).
 */
final class GraphSizedBudgetPlanTest extends KnossosTestCase
{
    #[Group('query')]
    public function testTheCountReadsOneProjectOfTheKindIndexAlone(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        SyntheticGraph::seed($pdo, $ids, 200, 3);
        $repository->completeScan($ids['project'], $ids['scan']);

        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class]);
        RecordingStatement::drain();
        try {
            $budget = (new GraphSizedBudget($pdo))->timeoutMs($ids['project']);
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        $plans = [];
        foreach (RecordingStatement::drain() as [$sql, $params]) {
            array_push($plans, ...RecordingStatement::plan($pdo, $sql, $params));
        }

        self::assertSame(1000 + intdiv((int) $pdo->query('SELECT COUNT(*) FROM edges')->fetchColumn(), 50), $budget);
        self::assertSame(['SEARCH edges USING COVERING INDEX edges_project_kind_idx (project_id=?)'], array_values(array_filter($plans, static fn(string $detail): bool => str_contains($detail, 'edges'))));
    }
}
