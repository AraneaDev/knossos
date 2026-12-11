<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\SyntheticGraph;
use PHPUnit\Framework\Attributes\Group;

/**
 * dependency_cycles pages through its cycles: `offset` skips the largest
 * ones already read, `bounds.cycles_total` counts them all, and
 * `pagination.next_offset` says where the next page starts. A result past
 * a client's size limit used to be cut with no way to read the rest.
 */
#[Group('cycles')]
final class CyclePagingTest extends KnossosTestCase
{
    public function testOffsetPagesThroughTheCyclesLargestFirst(): void
    {
        [$pdo, $project] = $this->threeCycles();
        $cycles = ArchitectureQueryService::forDatabase($pdo)->services()->cycleQueries;
        $page = static function (int $offset) use ($cycles, $project): array {
            $data = $cycles->dependencyCycles($project, limit: 1, offset: $offset)->data;

            return [array_column($data['cycles'], 'size'), $data['pagination'], $data['bounds']['cycles_total'], $data['bounds']['offset']];
        };

        self::assertSame([[13], ['list' => 'cycles', 'offset' => 0, 'next_offset' => 1], 3, 0], $page(0));
        self::assertSame([[3], ['list' => 'cycles', 'offset' => 1, 'next_offset' => 2], 3, 1], $page(1));
        self::assertSame([[2], ['list' => 'cycles', 'offset' => 2, 'next_offset' => null], 3, 2], $page(2));
        self::assertSame([[], ['list' => 'cycles', 'offset' => 5, 'next_offset' => null], 3, 5], $page(5));
    }

    public function testTheLastPageIsNotACutResult(): void
    {
        [$pdo, $project] = $this->threeCycles();
        $cycles = ArchitectureQueryService::forDatabase($pdo)->services()->cycleQueries;

        self::assertSame(['result_limit'], $cycles->dependencyCycles($project, limit: 2)->data['bounds']['truncation_reasons']);
        $last = $cycles->dependencyCycles($project, limit: 2, offset: 2);
        self::assertSame([], $last->data['bounds']['truncation_reasons']);
        self::assertSame('Found 3 dependency cycle components; listing 1 from offset 2.', $last->summary);
    }

    public function testANegativeOffsetIsRefused(): void
    {
        [$pdo, $project] = $this->threeCycles();

        $this->expectException(\InvalidArgumentException::class);
        ArchitectureQueryService::forDatabase($pdo)->services()->cycleQueries->dependencyCycles($project, offset: -1);
    }

    /**
     * Three disjoint cycles among synthetic classes: 100..112 (13 members),
     * 150..152 (3) and 170..171 (2).
     *
     * @return array{0: \PDO, 1: string}
     */
    private function threeCycles(): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        SyntheticGraph::seed($pdo, $ids, 200, 1);
        SyntheticGraph::edge($pdo, $ids, 'edge:back:a', 'calls', 112, 100);
        SyntheticGraph::edge($pdo, $ids, 'edge:back:b', 'calls', 152, 150);
        SyntheticGraph::edge($pdo, $ids, 'edge:back:c', 'calls', 171, 170);
        $repository->completeScan($ids['project'], $ids['scan']);

        return [$pdo, $ids['project']];
    }
}
