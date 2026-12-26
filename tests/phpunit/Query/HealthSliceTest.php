<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Classification\ExampleModuleRule;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\CycleGraphBuilder;
use Knossos\Query\DeadCodeCandidates;
use Knossos\Query\DependencyCycleQuery;
use Knossos\Query\HealthSlice;
use Knossos\Query\ReportableComponent;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;

use function PHPUnit\Framework\assertNotNull;
use function PHPUnit\Framework\assertNull;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The health check's one pass over the edges against the reads it replaces:
 * the counts in SQL ({@see HealthSlice::counted()}) and the dead-code
 * searches. A graph too large for its bounds, or a deadline that passes, takes
 * the counts.
 */
#[Group('query')]
final class HealthSliceTest extends KnossosTestCase
{
    private const BOUNDS = ['nodes' => 1000, 'page' => 5, 'external' => false, 'tests' => false, 'edges' => 1000];

    /** @return iterable<string, array{list<string>, int, array<string, mixed>}> */
    public static function questions(): iterable
    {
        yield 'the default question' => [HealthSlice::IMPACT_EDGE_KINDS, 1, []];
        yield 'probable edges and up' => [HealthSlice::IMPACT_EDGE_KINDS, 2, []];
        yield 'certain edges only' => [HealthSlice::IMPACT_EDGE_KINDS, 3, []];
        yield 'one kind' => [['calls'], 1, []];
        yield 'tests ranked' => [HealthSlice::IMPACT_EDGE_KINDS, 1, ['tests' => true]];
        yield 'externals ranked' => [HealthSlice::IMPACT_EDGE_KINDS, 1, ['external' => true]];
        yield 'exactly as many nodes and edges as allowed' => [HealthSlice::IMPACT_EDGE_KINDS, 1, ['nodes' => 14, 'edges' => 14]];
    }

    /**
     * @param list<string> $kinds
     * @param array<string, mixed> $asked
     */
    #[DataProvider('questions')]
    public function testOnePassGivesTheSameSliceAndWalkAsTheCounts(array $kinds, int $rank, array $asked): void
    {
        [$pdo, $project] = $this->mixedGraph();
        $bounds = array_replace(self::BOUNDS, $asked);
        $builder = static fn(): CycleGraphBuilder => (new DependencyCycleQuery($pdo))->graphBuilder($project, $kinds, $rank, 1000, 1000);
        $slices = new HealthSlice($pdo);

        $whole = $slices->read($project, $kinds, $rank, $bounds, PHP_INT_MAX, $builder());
        $counted = $slices->counted($project, $kinds, $rank, $bounds, PHP_INT_MAX, $builder());

        assertNotNull($whole['reachability'], 'The graph fits its bounds, so one pass answered.');
        assertNull($counted['reachability']);
        // Both are looked up by node number; the order they were filled in is not part of them.
        foreach (['test', 'boundary_set'] as $map) {
            ksort($whole['slice'][$map]);
            ksort($counted['slice'][$map]);
        }
        assertSame($counted['slice'], $whole['slice']);
        assertSame($counted['walk'], $whole['walk']);
        assertSame($counted['graph'], $whole['graph']);
    }

    /** Cut by `max_edges`, the pass keeps the edges it read and still ranks by every one: the counts' answer. */
    public function testAPassCutByTheEdgeLimitGivesTheCountsAnswer(): void
    {
        [$pdo, $project] = $this->mixedGraph();
        $builder = static fn(): CycleGraphBuilder => (new DependencyCycleQuery($pdo))->graphBuilder($project, HealthSlice::IMPACT_EDGE_KINDS, 1, 1000, 1000);
        $slices = new HealthSlice($pdo);
        foreach ([1, 2] as $rank) {
            $bounds = array_replace(self::BOUNDS, ['edges' => 6]);

            $cut = $slices->read($project, HealthSlice::IMPACT_EDGE_KINDS, $rank, $bounds, PHP_INT_MAX, $builder());
            $counted = $slices->counted($project, HealthSlice::IMPACT_EDGE_KINDS, $rank, $bounds, PHP_INT_MAX, $builder());

            assertNull($cut['reachability'], 'Six edges do not say what nothing refers to.');
            assertSame(['edge_limit'], $cut['walk']['truncation_reasons']);
            assertSame(6, $cut['walk']['edges_examined']);
            foreach (['test', 'boundary_set'] as $map) {
                ksort($cut['slice'][$map]);
                ksort($counted['slice'][$map]);
            }
            assertSame($counted, $cut);
        }
    }

    public function testAProjectWithMoreNodesThanAllowedIsRankedInSql(): void
    {
        [$pdo, $project] = $this->mixedGraph();
        $graph = (new DependencyCycleQuery($pdo))->graphBuilder($project, HealthSlice::IMPACT_EDGE_KINDS, 1, 1000, 1000);

        $read = (new HealthSlice($pdo))->read($project, HealthSlice::IMPACT_EDGE_KINDS, 1, array_replace(self::BOUNDS, ['nodes' => 3]), PHP_INT_MAX, $graph);

        assertNull($read['reachability']);
        assertSame(['node_limit'], $read['slice']['truncation_reasons']);
        assertSame(StableId::symbol($project, 'php', 'class', 'App\\Hub'), $read['slice']['ids'][0]);
        assertSame([3, 5], [$read['slice']['in'][0], $read['slice']['out'][0]], 'Counted over every edge, not over the three nodes.');
    }

    /**
     * The deadline passes at the 65th edge, the second time the walk looks at
     * the clock: every component stays ranked, by its full degree.
     */
    public function testADeadlineThatPassesDuringTheEdgesKeepsEveryNodeRanked(): void
    {
        [$pdo, $project] = $this->mixedGraph(repeated: 100);
        $builder = static fn(): CycleGraphBuilder => (new DependencyCycleQuery($pdo))->graphBuilder($project, HealthSlice::IMPACT_EDGE_KINDS, 1, 1000, 1000);
        $whole = (new HealthSlice($pdo))->read($project, HealthSlice::IMPACT_EDGE_KINDS, 1, self::BOUNDS, PHP_INT_MAX, $builder());
        // Read before the nodes, on the first of them, and on edges 1 and 65.
        $reads = 0;
        $slices = new HealthSlice($pdo, static function () use (&$reads): int {
            return ++$reads <= 3 ? 0 : 2;
        });

        $cut = $slices->read($project, HealthSlice::IMPACT_EDGE_KINDS, 1, self::BOUNDS, 1, $builder());

        assertSame(['time_limit'], $cut['walk']['truncation_reasons']);
        assertSame(64, $cut['walk']['edges_examined']);
        assertSame(114, $whole['walk']['edges_examined']);
        assertSame($whole['slice'], $cut['slice']);
        assertNull($cut['reachability']);
    }

    /**
     * Three of the hub's edges join it to a node it shares no boundary with.
     * All of them share the one that spans the repository, which says nothing.
     */
    public function testABoundaryThatSpansTheRepositoryIsNotSharedGround(): void
    {
        [$pdo, $project] = $this->mixedGraph();
        $graph = (new DependencyCycleQuery($pdo))->graphBuilder($project, HealthSlice::IMPACT_EDGE_KINDS, 1, 1000, 1000);

        $read = (new HealthSlice($pdo))->read($project, HealthSlice::IMPACT_EDGE_KINDS, 1, self::BOUNDS, PHP_INT_MAX, $graph);

        $hub = $read['slice']['index'][StableId::symbol($project, 'php', 'class', 'App\\Hub')];
        assertSame(3, $read['walk']['metrics']['cross'][$hub]);
    }

    /** With no time to read anything, the counts still give the page that was asked for. */
    public function testNoTimeLeftStillGivesTheTopOfTheRanking(): void
    {
        [$pdo, $project] = $this->mixedGraph();
        $graph = (new DependencyCycleQuery($pdo))->graphBuilder($project, HealthSlice::IMPACT_EDGE_KINDS, 1, 1000, 1000);

        $read = (new HealthSlice($pdo, static fn(): int => 2))->read($project, HealthSlice::IMPACT_EDGE_KINDS, 1, self::BOUNDS, 1, $graph);

        assertSame(5, count($read['slice']['ids']));
        assertSame(StableId::symbol($project, 'php', 'class', 'App\\Hub'), $read['slice']['ids'][0]);
        assertSame(['time_limit'], $read['slice']['truncation_reasons']);
        assertSame(0, $read['walk']['edges_examined']);
    }

    /** @param list<string> $kinds */
    #[DataProvider('questions')]
    public function testReachabilityFromThePassEqualsTheSearches(array $kinds, int $rank, array $asked): void
    {
        [$pdo, $project] = $this->mixedGraph();
        $bounds = array_replace(self::BOUNDS, $asked);
        $builder = static fn(): CycleGraphBuilder => (new DependencyCycleQuery($pdo))->graphBuilder($project, $kinds, $rank, 1000, 1000);
        $candidates = new DeadCodeCandidates($pdo);

        $passed = (new HealthSlice($pdo))->read($project, $kinds, $rank, $bounds, PHP_INT_MAX, $builder())['reachability'];

        assertSame($candidates->reachability($project, $kinds, $rank, $bounds['tests'], PHP_INT_MAX), $passed);
    }

    public function testThePassTellsUnreferencedFromReachedByTestsOnly(): void
    {
        [$pdo, $project] = $this->mixedGraph();
        $builder = static fn(): CycleGraphBuilder => (new DependencyCycleQuery($pdo))->graphBuilder($project, HealthSlice::IMPACT_EDGE_KINDS, 1, 1000, 1000);

        $passed = (new HealthSlice($pdo))->read($project, HealthSlice::IMPACT_EDGE_KINDS, 1, self::BOUNDS, PHP_INT_MAX, $builder())['reachability'];

        $named = [];
        foreach ($passed as $id => $reach) {
            $named[(string) $pdo->query('SELECT canonical_name FROM nodes WHERE id = ' . $pdo->quote($id))->fetchColumn()] = $reach;
        }
        assertSame([
            'App\\Example' => 'unreferenced', 'App\\Lonely' => 'unreferenced', 'App\\Test' => 'unreferenced',
            'App\\ByBoth' => 'test_only', 'App\\ByExample' => 'test_only', 'App\\ByTest' => 'test_only',
        ], $named);
    }

    /** The search takes a caller's word for what is unreferenced, not for what exists. */
    public function testAnIdTheGraphDoesNotHoldIsLeftOut(): void
    {
        [$pdo, $project] = $this->mixedGraph();
        $lonely = StableId::symbol($project, 'php', 'class', 'App\\Lonely');
        $candidates = new DeadCodeCandidates($pdo);
        $find = static fn(array $reachability): array => $candidates->find($project, HealthSlice::IMPACT_EDGE_KINDS, 1, false, PHP_INT_MAX, 'possible', 0, 10, reachability: $reachability);

        $found = $find(['gone' => 'unreferenced', $lonely => 'unreferenced']);

        assertSame(['App\\Lonely'], array_column(array_column($found['candidates'], 'component'), 'canonical_name'));
        assertSame(1, $found['total']);
    }

    /** The dead-code search reads the snapshot the pass read, so a scan publishing meanwhile cannot split the answer. */
    public function testTheDeadCodeSearchSharesTheReadOfThePass(): void
    {
        [$pdo, $project] = $this->mixedGraph();
        $inside = [];
        $clock = static function () use ($pdo, &$inside): int {
            $inside[] = $pdo->inTransaction();

            return 0;
        };

        ArchitectureQueryService::forDatabase($pdo, $clock)->services()->healthQueries->architectureHealth($project);

        // The search looks at the clock before each chunk it classifies, and nothing does after it.
        assertSame(true, end($inside));
        assertSame(false, $pdo->inTransaction());
    }

    /** The answer as a whole, with the pass and with the reads it replaces. */
    public function testTheHealthAnswerIsReadFromOnePass(): void
    {
        [$pdo, $project] = $this->mixedGraph();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class]);
        RecordingStatement::drain();

        ArchitectureQueryService::forDatabase($pdo)->services()->healthQueries->architectureHealth($project);

        $perEnd = array_filter(array_column(RecordingStatement::drain(), 0), static fn(string $sql): bool => str_contains($sql, 'AS degree FROM edges') || str_contains($sql, 'NOT EXISTS (SELECT 1 FROM edges e WHERE e.project_id = n.project_id'));
        assertSame([], array_values($perEnd));
    }

    /**
     * Twelve nodes that count and fourteen edges: equal degrees, a
     * self-reference, an external, a test, an example, two boundaries beside
     * one that spans the repository, and all three confidences. Beside them an
     * enriched node and a test double, which no ranking or search may name.
     *
     * @param int $repeated further references from one twin to the other
     *
     * @return array{PDO, string}
     */
    private function mixedGraph(int $repeated = 0): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $pdo->exec('DELETE FROM edges');
        $pdo->exec('DELETE FROM boundary_memberships');
        $pdo->exec('DELETE FROM classifications');
        $pdo->exec('DELETE FROM nodes');
        $project = $ids['project'];
        $node = [];
        foreach (['Hub', 'Twin1', 'Twin2', 'Self', 'Lonely', 'ByTest', 'ByExample', 'ByBoth', 'Test', 'Example', 'Weak'] as $name) {
            $node[$name] = StableId::symbol($project, 'php', 'class', 'App\\' . $name);
            $repository->saveNode($node[$name], $project, 'php', 'class', 'App\\' . $name, $name, null, $ids['file'], 1, 1, 'ast', 'certain', [], 'php:file:src/Mix.php', $ids['scan']);
        }
        $node['Vendor'] = StableId::symbol($project, 'php', 'external_class', 'Vendor\\Thing');
        $repository->saveNode($node['Vendor'], $project, 'php', 'external_class', 'Vendor\\Thing', 'Thing', null, null, null, null, 'external', 'certain', [], 'php:file:src/Mix.php', $ids['scan']);
        foreach (['Added' => ['class', 'enricher'], 'Double' => ['test_double', 'ast']] as $name => [$kind, $origin]) {
            $node[$name] = StableId::symbol($project, 'php', $kind, 'App\\' . $name);
            $repository->saveNode($node[$name], $project, 'php', $kind, 'App\\' . $name, $name, null, $ids['file'], 1, 1, $origin, 'certain', [], 'php:file:src/Mix.php', $ids['scan']);
        }
        $edges = [
            ['calls', 'Twin1', 'Hub', 'certain'], ['calls', 'Twin2', 'Hub', 'certain'], ['references', 'Hub', 'Twin1', 'probable'], ['references', 'Hub', 'Twin2', 'probable'],
            ['calls', 'Self', 'Self', 'certain'], ['calls', 'Hub', 'Self', 'possible'], ['calls', 'Test', 'ByTest', 'certain'], ['calls', 'Example', 'ByExample', 'certain'],
            ['calls', 'Test', 'ByBoth', 'certain'], ['calls', 'Example', 'ByBoth', 'certain'], ['calls', 'Test', 'Hub', 'certain'], ['calls', 'Hub', 'Weak', 'possible'],
            ['imports', 'Hub', 'Vendor', 'certain'], ['imports', 'Twin1', 'Vendor', 'certain'],
        ];
        foreach ([...$edges, ['contains', 'Hub', 'Lonely', 'certain'], ...array_fill(0, $repeated, ['references', 'Twin1', 'Twin2', 'certain'])] as $index => [$kind, $source, $target, $confidence]) {
            $repository->saveEdge(StableId::edge($project, $kind, $node[$source], $node[$target], 'mix' . $index), $project, $kind, $node[$source], $node[$target], $ids['file'], 1, 1, 'ast', $confidence, [], 'php:file:src/Mix.php', $ids['scan']);
        }
        foreach (['Test' => ReportableComponent::TEST_ROLE, 'Example' => ExampleModuleRule::ROLE] as $name => $role) {
            $repository->saveClassification('role' . $name, $project, $node[$name], $role, 'heuristic', 'probable', 'fixture', $ids['file'], 1, 1, [], $ids['scan']);
        }
        foreach (['left' => ['Hub', 'Twin1', 'Test'], 'right' => ['Twin2', 'Twin1', 'Self', 'ByTest'], 'whole' => ['Hub', 'Twin1', 'Twin2', 'Self', 'Test', 'ByTest', 'Weak']] as $boundary => $members) {
            $repository->saveBoundary($boundary, $project, $boundary, ['type' => 'path_prefix', 'value' => $boundary === 'whole' ? '' : $boundary], 'explicit', $ids['scan']);
            foreach ($members as $name) {
                $repository->saveBoundaryMembership($boundary, $project, $node[$name], $ids['scan']);
            }
        }
        $repository->completeScan($project, $ids['scan']);

        return [$pdo, $project];
    }
}
