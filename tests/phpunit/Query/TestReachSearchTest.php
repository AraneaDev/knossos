<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\AbstractArchitectureQueryService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\ReportableComponent;
use Knossos\Query\TestReachSearch;
use Knossos\Scan\ProjectScanService;
use Knossos\Store\GraphRepository;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * The reverse search behind test_impact: it walks every dependant, production
 * and test alike, and returns only the test-classified ones, with bounds of its
 * own that are always reported when they cut the walk.
 */
final class TestReachSearchTest extends KnossosTestCase
{
    #[Group('query')]
    public function testTheVisitBoundStopsTheSearchAndIsReported(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $this->fiveCallersAndATest($repository, $ids);

        $found = (new TestReachSearch($pdo, maxVisited: 3))->search($ids['project'], [$ids['checkout']], 4, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, PHP_INT_MAX);

        self::assertSame(['visit_limit'], $found['truncation_reasons']);
        self::assertSame(3, $found['visited']);
        self::assertSame([], $found['tests']);
    }

    #[Group('query')]
    public function testTheEdgeBoundStopsTheSearchAndIsReported(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $this->fiveCallersAndATest($repository, $ids);

        $found = (new TestReachSearch($pdo, maxEdges: 2))->search($ids['project'], [$ids['checkout']], 4, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, PHP_INT_MAX);

        self::assertSame(['edge_limit'], $found['truncation_reasons']);
        self::assertSame(2, $found['edges_examined']);
    }

    #[Group('query')]
    public function testAnUnboundedSearchFindsTheTestBehindTheFifthCaller(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $test = $this->fiveCallersAndATest($repository, $ids);

        $found = (new TestReachSearch($pdo))->search($ids['project'], [$ids['checkout']], 4, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, PHP_INT_MAX);

        self::assertSame([$test => 2], $found['tests']);
        self::assertSame([], $found['truncation_reasons']);
        self::assertSame(7, $found['visited'], 'Checkout, five callers and the test.');
        self::assertSame(6, $found['edges_examined'], 'Five caller edges and the test edge; Checkout\'s own call to Invoice points the other way.');
    }

    /**
     * A bound cuts the walk only when something lies beyond it: reaching the
     * count exactly, with nothing left to visit or read, is a finished search.
     */
    #[Group('query')]
    public function testASearchThatEndsExactlyAtItsBoundsIsNotTruncated(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $test = $this->fiveCallersAndATest($repository, $ids);

        $found = (new TestReachSearch($pdo, maxVisited: 7, maxEdges: 6))->search($ids['project'], [$ids['checkout']], 4, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, PHP_INT_MAX);

        self::assertSame([], $found['truncation_reasons']);
        self::assertSame(7, $found['visited']);
        self::assertSame(6, $found['edges_examined']);
        self::assertSame([$test => 2], $found['tests']);
    }

    #[Group('query')]
    public function testTheDeadlineStopsTheSearchAndIsReported(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $this->fiveCallersAndATest($repository, $ids);
        $ticks = 0;
        $clock = static function () use (&$ticks): int {
            return ++$ticks;
        };

        $found = (new TestReachSearch($pdo, $clock))->search($ids['project'], [$ids['checkout']], 4, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, 0);

        self::assertSame(['time_limit'], $found['truncation_reasons']);
        self::assertSame(0, $found['edges_examined']);
    }

    #[Group('query')]
    public function testDepthEndsTheSearchWithoutTruncation(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $a = $this->component($repository, $ids, 'App\\A');
        $b = $this->component($repository, $ids, 'App\\B');
        $test = $this->component($repository, $ids, 'Tests\\FarTest', test: true);
        $this->edge($repository, $ids, 'calls', $a, $ids['checkout']);
        $this->edge($repository, $ids, 'calls', $b, $a);
        $this->edge($repository, $ids, 'calls', $test, $b);
        $repository->completeScan($ids['project'], $ids['scan']);
        $search = new TestReachSearch($pdo);

        $shallow = $search->search($ids['project'], [$ids['checkout']], 2, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, PHP_INT_MAX);
        $deep = $search->search($ids['project'], [$ids['checkout']], 3, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, PHP_INT_MAX);

        self::assertSame([], $shallow['tests']);
        self::assertSame([], $shallow['truncation_reasons']);
        self::assertSame([$test => 3], $deep['tests']);
    }

    /**
     * A launch hands work to another process, so the launching side is as far
     * from the change as the script it launches: the hop spends no depth.
     */
    #[Group('query')]
    public function testALaunchesHopDoesNotSpendDepth(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $b = $this->component($repository, $ids, 'App\\Script');
        $a = $this->component($repository, $ids, 'App\\Launcher');
        $test = $this->component($repository, $ids, 'Tests\\LauncherTest', test: true);
        $this->edge($repository, $ids, 'calls', $b, $ids['checkout']);
        $this->edge($repository, $ids, 'launches', $a, $b);
        $this->edge($repository, $ids, 'calls', $test, $a);
        $repository->completeScan($ids['project'], $ids['scan']);

        $found = (new TestReachSearch($pdo))->search($ids['project'], [$ids['checkout']], 2, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, PHP_INT_MAX);

        self::assertSame([$test => 2], $found['tests']);
        self::assertSame([], $found['truncation_reasons']);
    }

    /** A launch from the last level is as far from the change as the level itself. */
    #[Group('query')]
    public function testALaunchesHopOnTheLastLevelIsReadToo(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $b = $this->component($repository, $ids, 'App\\Script');
        $a = $this->component($repository, $ids, 'App\\Launcher');
        $test = $this->component($repository, $ids, 'Tests\\LauncherTest', test: true);
        $this->edge($repository, $ids, 'calls', $b, $ids['checkout']);
        $this->edge($repository, $ids, 'launches', $a, $b);
        $this->edge($repository, $ids, 'launches', $test, $a);
        $repository->completeScan($ids['project'], $ids['scan']);

        $found = (new TestReachSearch($pdo))->search($ids['project'], [$ids['checkout']], 1, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, PHP_INT_MAX);

        self::assertSame([$test => 1], $found['tests']);
        self::assertSame([], $found['truncation_reasons']);
        self::assertFalse($found['depth_horizon']);
    }

    /** Once the deadline has passed the horizon is answered without reading: an unread level may hold tests. */
    #[Group('query')]
    public function testAPassedDeadlineReportsTheDepthHorizonWithoutReading(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $a = $this->component($repository, $ids, 'App\\A');
        $this->edge($repository, $ids, 'calls', $a, $ids['checkout']);
        $repository->completeScan($ids['project'], $ids['scan']);
        // The last level is a leaf, so reading it would show no horizon. The clock stands at 10 while the
        // level is read and past the deadline of 20 afterwards.
        $ticks = 0;
        $clock = static function () use (&$ticks): int {
            return ++$ticks < 2 ? 10 : 30;
        };

        $found = (new TestReachSearch($pdo, $clock))->search($ids['project'], [$ids['checkout']], 1, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, 20);

        self::assertTrue($found['depth_horizon']);
        self::assertSame([], $found['truncation_reasons']);
    }

    /**
     * The rows the depth-horizon check reads are edges examined like any
     * other, so the edge bound cuts the check too and is reported.
     */
    #[Group('query')]
    public function testTheDepthHorizonCheckSpendsTheEdgeBound(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $a = $this->component($repository, $ids, 'App\\A');
        $b = $this->component($repository, $ids, 'App\\B');
        $this->edge($repository, $ids, 'calls', $a, $ids['checkout']);
        $this->edge($repository, $ids, 'calls', $b, $a);
        $repository->completeScan($ids['project'], $ids['scan']);

        $spent = (new TestReachSearch($pdo, maxEdges: 1))->search($ids['project'], [$ids['checkout']], 1, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, PHP_INT_MAX);
        $room = (new TestReachSearch($pdo, maxEdges: 2))->search($ids['project'], [$ids['checkout']], 1, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, PHP_INT_MAX);

        self::assertSame(['edge_limit'], $spent['truncation_reasons']);
        self::assertFalse($spent['depth_horizon']);
        self::assertSame(1, $spent['edges_examined']);
        self::assertSame([], $room['truncation_reasons']);
        self::assertTrue($room['depth_horizon']);
        self::assertSame(2, $room['edges_examined']);
    }

    #[Group('query')]
    public function testReachingTheDepthHorizonIsReported(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $previous = $ids['checkout'];
        foreach (range(1, 4) as $index) {
            $hop = $this->component($repository, $ids, sprintf('App\\Hop%d', $index));
            $this->edge($repository, $ids, 'calls', $hop, $previous);
            $previous = $hop;
        }
        $test = $this->component($repository, $ids, 'Tests\\ChainTest', test: true);
        $this->edge($repository, $ids, 'calls', $test, $previous);
        $repository->completeScan($ids['project'], $ids['scan']);
        $search = new TestReachSearch($pdo);

        $cut = $search->search($ids['project'], [$ids['checkout']], 3, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, PHP_INT_MAX);
        $whole = $search->search($ids['project'], [$ids['checkout']], 6, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, PHP_INT_MAX);
        // The last level holds only the test, which nothing depends on: stopping there cuts nothing.
        $exact = $search->search($ids['project'], [$ids['checkout']], 5, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, PHP_INT_MAX);

        self::assertTrue($cut['depth_horizon']);
        self::assertSame([], $cut['tests']);
        self::assertFalse($whole['depth_horizon']);
        self::assertSame([$test => 5], $whole['tests']);
        self::assertFalse($exact['depth_horizon']);
        self::assertSame([$test => 5], $exact['tests']);
    }

    #[Group('query')]
    public function testAChangedTestIsDistanceZeroAndTheSearchContinuesThroughTestHelpers(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $helper = $this->component($repository, $ids, 'Tests\\Support\\Helper', test: true);
        $test = $this->component($repository, $ids, 'Tests\\ATest', test: true);
        $this->edge($repository, $ids, 'calls', $helper, $ids['checkout']);
        $this->edge($repository, $ids, 'calls', $test, $helper);
        $repository->completeScan($ids['project'], $ids['scan']);
        $search = new TestReachSearch($pdo);

        $fromCheckout = $search->search($ids['project'], [$ids['checkout']], 4, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, PHP_INT_MAX);
        $fromHelper = $search->search($ids['project'], [$helper], 4, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, PHP_INT_MAX);

        self::assertSame([$helper => 1, $test => 2], $fromCheckout['tests']);
        self::assertSame([$helper => 0, $test => 1], $fromHelper['tests']);
    }

    #[Group('query')]
    public function testMinimumConfidenceAndEdgeKindsFilterTheWalk(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $guessed = $this->component($repository, $ids, 'Tests\\GuessedTest', test: true);
        $contained = $this->component($repository, $ids, 'Tests\\ContainerTest', test: true);
        $imported = $this->component($repository, $ids, 'Tests\\ImportTest', test: true);
        $this->edge($repository, $ids, 'calls', $guessed, $ids['checkout'], 'possible');
        $this->edge($repository, $ids, 'contains', $contained, $ids['checkout']);
        $this->edge($repository, $ids, 'imports', $imported, $ids['checkout']);
        $repository->completeScan($ids['project'], $ids['scan']);
        $search = new TestReachSearch($pdo);

        $all = $search->search($ids['project'], [$ids['checkout']], 4, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, PHP_INT_MAX);
        $probable = $search->search($ids['project'], [$ids['checkout']], 4, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 2, PHP_INT_MAX);
        $callsOnly = $search->search($ids['project'], [$ids['checkout']], 4, ['calls'], 1, PHP_INT_MAX);

        self::assertEqualsCanonicalizing([$guessed, $imported], array_keys($all['tests']), '`contains` is never an impact edge.');
        self::assertSame([$imported], array_keys($probable['tests']), 'A possible edge is skipped at rank 2.');
        self::assertSame([$guessed], array_keys($callsOnly['tests']));
    }

    /**
     * syn's default `Visit` methods dispatch to a type's overriding hooks,
     * which leaves no edge to them: a test that reaches the type reaches what
     * only those hooks call.
     */
    #[Group('query')]
    public function testATestReachingARustTypeReachesWhatItsExternalTraitHooksCall(): void
    {
        [$pdo, $projectId, $root] = $this->scanRust('let _ = fixture::Calls::new();');
        try {
            $found = ArchitectureQueryService::forDatabase($pdo)->services()->changeQueries->testImpact($projectId, files: ['src/helper.rs']);

            self::assertSame(['tests/visit.rs'], array_column($found->data['test_files'], 'path'));
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** A visitor impl on a type no test reaches gives the hooks' callees no test. */
    #[Group('query')]
    public function testARustTypeNoTestReachesGivesItsExternalTraitHooksNoTest(): void
    {
        [$pdo, $projectId, $root] = $this->scanRust('fixture::other::touch();');
        try {
            $found = ArchitectureQueryService::forDatabase($pdo)->services()->changeQueries->testImpact($projectId, files: ['src/helper.rs']);

            self::assertSame([], $found->data['test_files']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * The crate of {@see UntestedQueryTest}'s external-trait tests: `Calls`
     * visits through an impl of syn's `Visit`, the hook calling a helper
     * nothing else calls, with one test doing `$test`.
     *
     * @return array{0: PDO, 1: string, 2: string}
     */
    private function scanRust(string $test): array
    {
        if (!is_file(self::rustWorkerBinary())) {
            self::markTestSkipped('The Rust worker binary is not built.');
        }
        $files = [
            'Cargo.toml' => "[package]\nname = \"fixture\"\nversion = \"0.1.0\"\n",
            'src/lib.rs' => "pub mod calls;\npub mod helper;\npub mod other;\n\npub use calls::Calls;\n",
            'src/calls.rs' => "pub struct Calls;\n\nimpl Calls {\n    pub fn new() -> Self {\n        Calls\n    }\n}\n\n"
                . "impl syn::visit::Visit<'_> for Calls {\n    fn visit_expr_call(&mut self, node: &syn::ExprCall) {\n        crate::helper::helper();\n        syn::visit::visit_expr_call(self, node);\n    }\n}\n",
            'src/helper.rs' => "pub fn helper() {}\n",
            'src/other.rs' => "pub fn touch() {}\n",
            'tests/visit.rs' => "#[test]\nfn visits() {\n    {$test}\n}\n",
        ];
        $root = self::scratchPath('knossos-stale-test-reach');
        foreach ($files as $path => $contents) {
            @mkdir(dirname($root . '/' . $path), 0o777, true);
            file_put_contents($root . '/' . $path, $contents);
        }
        $pdo = $this->freshTestDatabase();
        try {
            $result = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);
        } catch (\Throwable $error) {
            $this->removeTempTree($root);
            throw $error;
        }

        return [$pdo, $result->projectId, $root];
    }

    /**
     * Checkout with five callers and a test behind the fifth.
     *
     * @param array<string, string> $ids
     */
    private function fiveCallersAndATest(GraphRepository $repository, array $ids): string
    {
        $caller = '';
        foreach (range(1, 5) as $index) {
            $caller = $this->component($repository, $ids, sprintf('App\\Caller%d', $index));
            $this->edge($repository, $ids, 'calls', $caller, $ids['checkout']);
        }
        $test = $this->component($repository, $ids, 'Tests\\BehindTest', test: true);
        $this->edge($repository, $ids, 'calls', $test, $caller);
        $repository->completeScan($ids['project'], $ids['scan']);
        return $test;
    }

    /**
     * A class node, classified as test code when asked.
     *
     * @param array<string, string> $ids
     */
    private function component(GraphRepository $repository, array $ids, string $name, bool $test = false): string
    {
        $project = $ids['project'];
        $id = StableId::symbol($project, 'php', 'class', $name);
        $repository->saveNode($id, $project, 'php', 'class', $name, $name, null, $ids['file'], 1, 1, 'ast', 'certain', [], 'php:file:src/Reach.php', $ids['scan']);
        if ($test) {
            $repository->saveClassification(StableId::classification($project, $id, ReportableComponent::TEST_ROLE, 'test.roles'), $project, $id, ReportableComponent::TEST_ROLE, 'derived', 'probable', 'test.roles', $ids['file'], 1, 1, [], $ids['scan']);
        }
        return $id;
    }

    /** @param array<string, string> $ids */
    private function edge(GraphRepository $repository, array $ids, string $kind, string $source, string $target, string $confidence = 'certain'): void
    {
        $project = $ids['project'];
        $repository->saveEdge(StableId::edge($project, $kind, $source, $target, 'reach'), $project, $kind, $source, $target, $ids['file'], 1, 1, 'ast', $confidence, [], 'php:file:src/Reach.php', $ids['scan']);
    }
}
