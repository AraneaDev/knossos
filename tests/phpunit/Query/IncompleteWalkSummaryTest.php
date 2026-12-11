<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A walk that stops early says so first.
 *
 * On a 216k-edge graph dependency_cycles and check_architecture both ran out
 * of time after about 62k edges and answered "Found 0 dependency cycle
 * components." and "Found 0 declared architecture policy violations.", the
 * truncation named only after that. A hook or reader that takes the leading
 * count took the graph as clean.
 */
#[Group('cycles')]
final class IncompleteWalkSummaryTest extends KnossosTestCase
{
    public function testACycleSearchCutByItsEdgeCapLeadsWithIncomplete(): void
    {
        [$query, $project, $total] = $this->cyclicFixture();

        $summary = $query->services()->cycleQueries->dependencyCycles($project, maxEdges: 1)->summary;

        self::assertSame(
            sprintf('Incomplete: checked 1 of %d edges before edge_limit; no dependency cycle found in that part. Raise max_edges to check the rest.', $total),
            $summary,
        );
    }

    public function testACycleSearchOutOfTimeNamesTheProjectSetting(): void
    {
        [, $project, $total, $pdo] = $this->cyclicFixture();
        $time = 0;
        $late = ArchitectureQueryService::forDatabase($pdo, function () use (&$time): int {
            $time += 2_000_000;

            return $time;
        });

        $summary = $late->services()->cycleQueries->dependencyCycles($project, timeoutMs: 1)->summary;

        self::assertStringStartsWith('Incomplete: checked ', $summary);
        self::assertStringContainsString(sprintf(' of %d edges before time_limit; no dependency cycle found in that part.', $total), $summary);
        self::assertStringEndsWith('Raise timeout_ms, or limits.walk_timeout_ms in knossos.json, to check the rest.', $summary);
    }

    public function testACompleteCycleSearchKeepsItsSentence(): void
    {
        [$query, $project] = $this->cyclicFixture();

        self::assertSame('Found 1 dependency cycle component.', $query->services()->cycleQueries->dependencyCycles($project)->summary);
    }

    public function testAPolicyCheckOutOfTimeLeadsWithIncomplete(): void
    {
        [, $project, , $pdo] = $this->cyclicFixture();
        $time = 0;
        $late = ArchitectureQueryService::forDatabase($pdo, function () use (&$time): int {
            $time += 2_000_000;

            return $time;
        });
        $policies = [['id' => 'p', 'from_boundary' => 'Core', 'deny_targets' => ['@external'], 'edge_kinds' => ['calls']]];

        $summary = $late->services()->policyQueries->checkArchitecture($project, $policies, timeoutMs: 1)->summary;

        self::assertSame(
            'Incomplete: checked 1 of 2 edges before time_limit; no declared architecture policy violation found in that part. Raise timeout_ms, or limits.walk_timeout_ms in knossos.json, to check the rest.',
            $summary,
        );
        $complete = ArchitectureQueryService::forDatabase($pdo)->services()->policyQueries->checkArchitecture($project, $policies)->summary;
        self::assertSame('Found 0 declared architecture policy violations.', $complete);
    }

    /**
     * The checkout fixture with a call back from the invoice service, so the
     * two classes form one cycle, and a `Core` boundary for a policy to name.
     *
     * @return array{0: ArchitectureQueryService, 1: string, 2: int, 3: \PDO}
     */
    private function cyclicFixture(): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->saveEdge(
            StableId::edge($ids['project'], 'calls', $ids['invoice'], $ids['checkout'], 'reverse'),
            $ids['project'],
            'calls',
            $ids['invoice'],
            $ids['checkout'],
            $ids['file'],
            30,
            30,
            'ast',
            'certain',
            [],
            'php:file:src/InvoiceService.php',
            $ids['scan'],
        );
        $repository->saveBoundary(StableId::boundary($ids['project'], 'Core', 'explicit'), $ids['project'], 'Core', ['path_prefix' => 'src'], 'explicit', $ids['scan']);
        $repository->completeScan($ids['project'], $ids['scan']);
        $query = ArchitectureQueryService::forDatabase($pdo);
        // Every edge the default cycle search selects, the count its summary reports against.
        $total = $query->services()->cycleQueries->dependencyCycles($ids['project'])->data['bounds']['edges_examined'];

        return [$query, $ids['project'], $total, $pdo];
    }
}
