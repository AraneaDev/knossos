<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Mcp;

use Knossos\Maintenance\DatabaseMaintenanceService;
use Knossos\Mcp\NextStepPlanner;
use Knossos\Mcp\ResultEnricher;
use Knossos\Mcp\ToolService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\StalenessProbe;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\SyntheticGraph;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * Compact dependency_cycles names every member of every cycle it lists.
 *
 * The size budget used to shorten each cycle's member list before it dropped
 * a cycle, so a tight budget left four names of a sixty-one-member cycle and
 * no way to read the others. Compact now leaves out each cycle's
 * relationships and member ids, and sheds whole cycles from the tail, with
 * `pagination.next_offset` pointing at the first one it left out.
 */
#[Group('mcp')]
#[Group('cycles')]
final class CompactCyclesTest extends KnossosTestCase
{
    public function testCompactListsEveryMemberByNameAndNoRelationships(): void
    {
        [$pdo, $project] = $this->threeLargeCycles();

        $data = $this->tools($pdo)->call('dependency_cycles', ['project_id' => $project, 'refresh_if_stale' => false])->data;

        $next = $data['pagination']['next_offset'];
        self::assertSame(count($data['cycles']), $next);
        while ($next !== null) {
            $tail = $this->tools($pdo)->call('dependency_cycles', ['project_id' => $project, 'refresh_if_stale' => false, 'offset' => $next])->data;
            self::assertNotSame([], $tail['cycles']);
            $data['cycles'] = [...$data['cycles'], ...$tail['cycles']];
            $next = $tail['pagination']['next_offset'];
        }
        self::assertSame([61, 61, 61], array_column($data['cycles'], 'size'));
        foreach ($data['cycles'] as $cycle) {
            self::assertCount($cycle['size'], $cycle['members']);
            self::assertContainsOnlyString($cycle['members']);
            self::assertArrayNotHasKey('relationships', $cycle);
            self::assertArrayNotHasKey('member_ids', $cycle);
        }
        self::assertSame('App\\Synthetic00100', $data['cycles'][0]['members'][0]);
    }

    public function testATightBudgetDropsWholeCyclesAndPointsAtTheNext(): void
    {
        [$pdo, $project] = $this->threeLargeCycles();

        $data = $this->tools($pdo)->call('dependency_cycles', ['project_id' => $project, 'refresh_if_stale' => false, 'max_bytes' => 4000])->data;

        self::assertNotSame([], $data['cycles']);
        self::assertLessThan(3, count($data['cycles']));
        foreach ($data['cycles'] as $cycle) {
            self::assertCount($cycle['size'], $cycle['members']);
        }
        self::assertSame(count($data['cycles']), $data['pagination']['next_offset']);
    }

    public function testFullKeepsTheRelationships(): void
    {
        [$pdo, $project] = $this->threeLargeCycles();

        $data = $this->tools($pdo)->call('dependency_cycles', ['project_id' => $project, 'refresh_if_stale' => false, 'response_profile' => 'full', 'limit' => 1, 'max_bytes' => 100000])->data;

        self::assertCount(61, $data['cycles'][0]['relationships']);
        self::assertCount(61, $data['cycles'][0]['member_ids']);
    }

    /**
     * Three disjoint cycles of 61 synthetic classes each: 100..160, 170..230
     * and 240..300.
     *
     * @return array{0: PDO, 1: string}
     */
    private function threeLargeCycles(): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        SyntheticGraph::seed($pdo, $ids, 320, 1);
        SyntheticGraph::edge($pdo, $ids, 'edge:back:a', 'calls', 160, 100);
        SyntheticGraph::edge($pdo, $ids, 'edge:back:b', 'calls', 230, 170);
        SyntheticGraph::edge($pdo, $ids, 'edge:back:c', 'calls', 300, 240);
        $repository->completeScan($ids['project'], $ids['scan']);

        return [$pdo, $ids['project']];
    }

    private function tools(PDO $pdo): ToolService
    {
        return new ToolService(
            new ProjectScanService($pdo, self::repositoryRoot(), [self::repositoryRoot() . '/tests/Fixtures/mixed']),
            ArchitectureQueryService::forDatabase($pdo),
            new DatabaseMaintenanceService($pdo, ':memory:'),
            new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner()),
        );
    }
}
