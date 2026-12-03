<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\CycleListing;
use Knossos\Query\DashboardService;
use Knossos\Query\QueryServices;
use Knossos\Scan\ProjectScanService;
use Knossos\Scan\ScanOptions;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PDOStatement;

use function PHPUnit\Framework\assertCount;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * architecture_health reads the selected edges once, for its degrees and its
 * cycle signal together, and a cycle listing asked for beside it is built from
 * that same read when it selects the same edges. The two used to be read one
 * after the other inside one second, and the cycle check got what the degree
 * walk left of it: on this repository it never finished.
 *
 * Sharing the read must not change an answer: health flags as cycle
 * participants exactly the members `dependency_cycles` lists, re-export
 * facades and erased type imports left out by both, and a listing built from
 * the shared read is the listing `dependency_cycles` gives on its own.
 */
#[Group('query')]
final class HealthCycleReadTest extends KnossosTestCase
{
    /** The statement both reads use, found by its order rather than its index hint. */
    private const EDGE_READ = 'ORDER BY e.source_id, e.target_id, e.kind, e.id';

    public function testHealthFlagsTheMembersDependencyCyclesLists(): void
    {
        [$pdo, $project, $expected] = $this->tangledGraph();
        $services = ArchitectureQueryService::forDatabase($pdo)->services();

        $listed = [];
        foreach ($services->cycleQueries->dependencyCycles($project, limit: 100)->data['cycles'] as $cycle) {
            array_push($listed, ...$cycle['member_ids']);
        }
        sort($listed);
        $health = $services->healthQueries->architectureHealth($project, limit: 100)->data;
        $flagged = [];
        foreach ($health['static_hotspots'] as $hotspot) {
            if ($hotspot['factors']['cycle_participant']) {
                $flagged[] = $hotspot['component']['id'];
            }
        }
        sort($flagged);

        assertSame($expected, $listed);
        assertSame($listed, $flagged);
        assertSame(false, $health['bounds']['cycle_scan_truncated']);
    }

    public function testHealthReadsTheSelectedEdgesOnce(): void
    {
        [$pdo, $project] = $this->tangledGraph();

        $reads = $this->edgeReads($pdo, static function (QueryServices $services) use ($project): void {
            $services->healthQueries->architectureHealth($project, limit: 100);
        });

        assertSame(1, $reads);
    }

    /** A listing over the edges health reads is built from that read, and is the listing dependency_cycles gives. */
    public function testAListingOfTheSameEdgesIsBuiltFromTheSameRead(): void
    {
        [$pdo, $project] = $this->tangledGraph();
        $listing = new CycleListing(limit: 2, withinType: true);

        $reads = $this->edgeReads($pdo, static function (QueryServices $services) use ($project, $listing): void {
            $services->healthQueries->architectureHealth($project, limit: 100, cycleListing: $listing);
        });

        assertSame(1, $reads);
        $alone = ArchitectureQueryService::forDatabase($pdo)->services()->cycleQueries->dependencyCycles($project, limit: 2, withinType: true);
        assertSame($alone->jsonSerialize(), $listing->result()->jsonSerialize());
        assertSame(true, $alone->truncated, 'Three cycles, a page of two: the cut is reported either way.');
    }

    /**
     * A listing built from health's read and search ran inside health's time
     * budget and reports that budget, not its own, which went unspent; one
     * that read its own edges reports its own.
     */
    public function testAListingReportsTheBudgetItRanUnder(): void
    {
        [$pdo, $project] = $this->tangledGraph();
        $health = ArchitectureQueryService::forDatabase($pdo)->services()->healthQueries;
        $shared = new CycleListing(limit: 2, withinType: true);
        $own = new CycleListing(edgeKinds: ['imports']);

        $health->architectureHealth($project, limit: 100, timeoutMs: 4000, cycleListing: $shared);
        $health->architectureHealth($project, limit: 100, timeoutMs: 4000, cycleListing: $own);

        assertSame(4000, $shared->result()->data['bounds']['timeout_ms']);
        assertSame(1000, $own->result()->data['bounds']['timeout_ms']);
    }

    /**
     * Edges health does not read are read for the listing on their own.
     *
     * @param array{edgeKinds?: list<string>, minConfidence?: string, includeFacades?: bool} $asked
     */
    #[DataProvider('otherEdges')]
    public function testAListingOfOtherEdgesReadsThemOnItsOwn(array $asked): void
    {
        [$pdo, $project] = $this->tangledGraph();
        $listing = new CycleListing(...$asked);

        $reads = $this->edgeReads($pdo, static function (QueryServices $services) use ($project, $listing): void {
            $services->healthQueries->architectureHealth($project, limit: 100, cycleListing: $listing);
        });

        assertSame(2, $reads);
        $alone = ArchitectureQueryService::forDatabase($pdo)->services()->cycleQueries->dependencyCycles($project, ...$asked);
        assertSame($alone->jsonSerialize(), $listing->result()->jsonSerialize());
    }

    /** @return iterable<string, array{array{edgeKinds?: list<string>, minConfidence?: string, includeFacades?: bool}}> */
    public static function otherEdges(): iterable
    {
        yield 'other kinds' => [['edgeKinds' => ['imports']]];
        yield 'another confidence' => [['minConfidence' => 'certain']];
        yield 'facades kept' => [['includeFacades' => true]];
    }

    /** A listing asked for with the hub ranking skipped still gets its answer. */
    public function testACandidatesOnlyPageStillAnswersTheListing(): void
    {
        [$pdo, $project] = $this->tangledGraph();
        $services = ArchitectureQueryService::forDatabase($pdo)->services();
        $listing = new CycleListing();

        $services->healthQueries->architectureHealth($project, candidatesOnly: true, cycleListing: $listing);

        assertCount(3, $listing->result()->data['cycles']);
    }

    /**
     * The dashboard's hubs, their cycle signal and the cycles it lists come
     * from one read of the selected edges: it used to read them three times,
     * twice for the cycles alone. The trend's live point reads the graph
     * whole, in a statement of its own, and is not counted here.
     */
    public function testTheDashboardReadsTheSelectedEdgesOnce(): void
    {
        [$pdo, , $root] = $this->scanTempFixture('turn-brief');
        try {
            foreach ([0, 1] as $i) {
                $next = 1 - $i;
                file_put_contents($root . "/src/Edge/Aa{$i}.php", "<?php\nnamespace App;\nfinal class Aa{$i} { public function hop{$i}(): int { return (new Aa{$next}())->hop{$next}(); } }\n");
            }
            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions());
            $dashboard = [];
            $reads = $this->edgeReads($pdo, static function () use ($pdo, $root, &$dashboard): void {
                $dashboard = (new DashboardService($pdo))->dashboard($root);
            });

            assertSame(1, $reads);
            assertSame([1, false], [$dashboard['cycles']['count'], $dashboard['cycles']['truncated']]);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * Three cycles and the shapes both tools leave out.
     *
     * A sibling pair under a parent module (a cycle) beside a parent and child
     * that import each other (a facade), a barrel and its re-exported child (a
     * facade), a call loop of three functions (a cycle), Checkout and
     * InvoiceService joined back only by a type import (erased, no cycle), and
     * a pair that calls each other at `possible` confidence (a cycle, unless
     * only `certain` edges are asked for).
     *
     * @return array{0: PDO, 1: string, 2: list<string>} the database, the project, and every member of a cycle, sorted
     */
    private function tangledGraph(): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $node = function (string $kind, string $name) use ($repository, $ids, $project): string {
            $id = StableId::symbol($project, 'rust', $kind, $name);
            $repository->saveNode($id, $project, 'rust', $kind, $name, $name, null, $ids['file'], 1, 1, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);

            return $id;
        };
        $edge = function (string $kind, string $source, string $target, string $confidence = 'certain', array $attributes = []) use ($repository, $ids, $project): void {
            $repository->saveEdge(StableId::edge($project, $kind, $source, $target, 'x'), $project, $kind, $source, $target, $ids['file'], 7, 7, 'ast', $confidence, $attributes, 'php:file:src/Checkout.php', $ids['scan']);
        };
        $v2 = $node('module', 'crate::v2');
        $integration = $node('module', 'crate::v2::integration');
        $engine = $node('module', 'crate::engine');
        $stages = $node('module', 'crate::engine::stages');
        $plugin = $node('module', 'crate::engine::plugin');
        $barrel = $node('module', 'web/index.ts');
        $button = $node('module', 'web/button.ts');
        foreach ([[$v2, $integration], [$engine, $stages], [$engine, $plugin]] as [$parent, $child]) {
            $edge('contains', $parent, $child);
        }
        $edge('imports', $v2, $integration);
        $edge('imports', $integration, $v2);
        $edge('imports', $stages, $plugin);
        $edge('imports', $plugin, $stages);
        $edge('re_exports', $barrel, $button);
        $edge('imports', $button, $barrel);
        $loop = [$node('function', 'crate::first'), $node('function', 'crate::second'), $node('function', 'crate::third')];
        foreach ($loop as $index => $caller) {
            $edge('calls', $caller, $loop[($index + 1) % 3]);
        }
        $edge('imports', $ids['invoice'], $ids['checkout'], attributes: ['type_only' => true]);
        $maybe = [$node('function', 'crate::maybe_a'), $node('function', 'crate::maybe_b')];
        $edge('calls', $maybe[0], $maybe[1], 'possible');
        $edge('calls', $maybe[1], $maybe[0], 'possible');
        $repository->completeScan($project, $ids['scan']);
        $members = [$stages, $plugin, ...$loop, ...$maybe];
        sort($members);

        return [$pdo, $project, $members];
    }

    /**
     * How many times `$run` reads the selected edges.
     *
     * @param callable(QueryServices): void $run
     */
    private function edgeReads(PDO $pdo, callable $run): int
    {
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class]);
        RecordingStatement::drain();
        try {
            $run(ArchitectureQueryService::forDatabase($pdo)->services());
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }

        return count(array_filter(RecordingStatement::drain(), static fn(array $statement): bool => str_contains($statement[0], self::EDGE_READ)));
    }
}
