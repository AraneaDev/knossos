<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use Knossos\Classification\ExampleModuleRule;
use Knossos\Scanner\Protocol\ConfidenceRank;
use Knossos\Store\EdgeQueries;
use Knossos\Store\EnrichedFacts;
use Knossos\Store\SnapshotFacts;
use PDO;

/**
 * The nodes and edges architecture_health ranks from: per node its degrees,
 * boundary crossings and whether production code reaches it, and the cycle
 * graph over the same edges.
 *
 * A project within `max_nodes` is read in one pass ({@see self::whole()}): the
 * nodes, then every selected edge once, each counted as it goes by. Cut by
 * `max_edges` or the deadline on the way, the pass keeps what it read and takes
 * the degrees, which only a whole read can count, from grouped counts in SQL. A
 * project with more nodes, or no time left to read them, is ranked in SQL first
 * ({@see self::counted()}), which keeps the top of the ranking whatever is cut.
 *
 * Counting in SQL reads every edge twice more, which with the database out of
 * the page cache was a good part of the time the ranking took.
 *
 * @phpstan-import-type CycleGraph from CycleGraphBuilder
 * @phpstan-type Slice array{ids: list<string>, index: array<string, int>, in: list<int>, out: list<int>, external: list<bool>, test: array<int, true>, boundary_set: array<int, int>, boundary_sets: list<list<string>>, truncation_reasons: list<string>}
 * @phpstan-type Walk array{metrics: array{in: list<int>, out: list<int>, cross: list<int>}, edges_examined: int, truncation_reasons: list<string>}
 * @phpstan-type Bounds array{nodes: int, page: int, external: bool, tests: bool, edges: int}
 * @phpstan-type HealthRead array{slice: Slice, walk: Walk, graph: CycleGraph, reachability: array<string, 'unreferenced'|'test_only'>|null}
 */
final readonly class HealthSlice extends AbstractArchitectureQueryService
{
    private const EMPTY_SLICE = ['ids' => [], 'index' => [], 'in' => [], 'out' => [], 'external' => [], 'test' => [], 'boundary_set' => [], 'boundary_sets' => [], 'truncation_reasons' => []];

    /**
     * The slice, its walk and the cycle graph. `reachability` holds the nodes
     * the dead-code search starts from, in its order, when one pass answered;
     * null leaves that search to its own reads.
     *
     * @param list<string> $edgeKinds
     * @param Bounds $bounds max_nodes, the page size, whether externals and tests are ranked, and max_edges
     * @param CycleGraphBuilder $graph an empty builder, which takes every edge read
     * @return HealthRead
     */
    public function read(string $projectId, array $edgeKinds, int $minimumRank, array $bounds, int $deadline, CycleGraphBuilder $graph): array
    {
        return $this->whole($projectId, $edgeKinds, $minimumRank, $bounds, $deadline, $graph)
            ?? $this->counted($projectId, $edgeKinds, $minimumRank, $bounds, $deadline, $graph);
    }

    /**
     * The same from counts in SQL and a walk after them, for any graph and any deadline.
     *
     * @param list<string> $edgeKinds
     * @param Bounds $bounds
     * @return HealthRead
     */
    public function counted(string $projectId, array $edgeKinds, int $minimumRank, array $bounds, int $deadline, CycleGraphBuilder $graph): array
    {
        $slice = $this->countedSlice($projectId, $edgeKinds, $minimumRank, $bounds, $deadline);
        $cross = array_fill(0, count($slice['ids']), 0);
        $examined = 0;
        $crosses = self::crossing($slice);
        $reasons = $this->streamBounded(
            CycleGraphBuilder::read($this->pdo, $projectId, $edgeKinds, $minimumRank, $bounds['edges']),
            $bounds['edges'],
            $deadline,
            static function (array $edge) use (&$examined, &$cross, $slice, $crosses, $graph): bool {
                ++$examined;
                $graph->add($edge);
                $source = $slice['index'][$edge['source_id']] ?? null;
                $target = $slice['index'][$edge['target_id']] ?? null;
                if ($source !== null && $target !== null && $crosses($source, $target)) {
                    ++$cross[$source];
                    ++$cross[$target];
                }

                return true;
            },
        );

        return [
            'slice' => $slice,
            'walk' => ['metrics' => ['in' => $slice['in'], 'out' => $slice['out'], 'cross' => $cross], 'edges_examined' => $examined, 'truncation_reasons' => $reasons],
            'graph' => $graph->graph($reasons), 'reachability' => null,
        ];
    }

    /**
     * Everything from one read of the nodes and one of the edges; null, before
     * any edge is read, when the project has more nodes than the bounds allow
     * or the deadline passes while they are read.
     *
     * When the edges are cut, the crossings and the graph describe the edges
     * read, as they do after a cut walk of {@see self::counted()}. The degrees
     * and the dead-code search describe the whole project, so the first come
     * from SQL then, past the deadline if need be, and the second is left to
     * its own reads.
     *
     * Nodes come in name order and are numbered as they come. Once the edges
     * are counted they are renumbered in rank order, by a stable sort, so
     * equal ranks stay in name order without a name being held.
     *
     * @param list<string> $edgeKinds
     * @param Bounds $bounds
     * @return HealthRead|null
     */
    private function whole(string $projectId, array $edgeKinds, int $minimumRank, array $bounds, int $deadline, CycleGraphBuilder $graph): ?array
    {
        $nodes = $this->now() > $deadline || $this->hasMoreNodesThan($bounds['nodes'], $projectId) ? null : $this->nodesByName($projectId, $deadline);
        if ($nodes === null) {
            return null;
        }
        [$slice, $candidates] = $nodes;
        $supporting = $this->nodesWithRole($projectId, ReportableComponent::TEST_ROLE);
        foreach ($supporting as $id => $_) {
            if (isset($slice['index'][$id])) {
                $slice['test'][$slice['index'][$id]] = true;
            }
        }
        // A reference from an example counts as a test's does for dead code:
        // it shows the product being used, which is not the product using it.
        $supporting += $this->nodesWithRole($projectId, ExampleModuleRule::ROLE);
        $this->assignBoundaries($slice, $projectId);
        $in = $out = $cross = $used = array_fill(0, count($slice['ids']), 0);
        $examined = 0;
        $crosses = self::crossing($slice);
        $index = $slice['index'];
        $reasons = $this->streamBounded(
            CycleGraphBuilder::read($this->pdo, $projectId, $edgeKinds, $minimumRank, $bounds['edges']),
            $bounds['edges'],
            $deadline,
            static function (array $edge) use (&$examined, &$in, &$out, &$cross, &$used, $index, $supporting, $crosses, $graph): bool {
                ++$examined;
                $graph->add($edge);
                $source = $index[$edge['source_id']] ?? null;
                $target = $index[$edge['target_id']] ?? null;
                if ($source !== null) {
                    ++$out[$source];
                }
                if ($target !== null) {
                    ++$in[$target];
                    $used[$target] += isset($supporting[$edge['source_id']]) ? 0 : 1;
                }
                if ($source !== null && $target !== null && $crosses($source, $target)) {
                    ++$cross[$source];
                    ++$cross[$target];
                }

                return true;
            },
        );
        $reachability = null;
        if ($reasons === []) {
            $reachability = self::reachability($slice['ids'], $candidates, $in, $used, $bounds['tests']);
        } else {
            $in = $this->degrees('target_id', $index, $projectId, $edgeKinds, $minimumRank);
            $out = $this->degrees('source_id', $index, $projectId, $edgeKinds, $minimumRank);
        }
        [$slice, $cross] = self::ranked($slice, $in, $out, $cross, $bounds);

        return [
            'slice' => $slice,
            'walk' => ['metrics' => ['in' => $slice['in'], 'out' => $slice['out'], 'cross' => $cross], 'edges_examined' => $examined, 'truncation_reasons' => $reasons],
            'graph' => $graph->graph($reasons), 'reachability' => $reachability,
        ];
    }

    /**
     * Every node of the project in name order, and which of them are of a kind
     * the dead-code search reports; null when the deadline passes. The names
     * stay in the database.
     *
     * @return array{Slice, array<int, true>}|null
     */
    private function nodesByName(string $projectId, int $deadline): ?array
    {
        $slice = self::EMPTY_SLICE;
        $candidates = [];
        $reportable = array_fill_keys(DeadCodeAnalysis::CANDIDATE_KINDS, true);
        $statement = $this->pdo->prepare('SELECT n.id, n.kind, n.origin FROM nodes n WHERE n.project_id = ? AND ' . SnapshotFacts::nativeSql('nodes', 'n') . ' ORDER BY n.canonical_name, n.id');
        $statement->execute([$projectId]);
        $reasons = $this->streamBounded($statement, PHP_INT_MAX, $deadline, static function (array $row) use (&$slice, &$candidates, $reportable): bool {
            $number = count($slice['ids']);
            $slice['index'][$row['id']] = $number;
            $slice['ids'][] = (string) $row['id'];
            $slice['external'][] = ReportableComponent::isExternal((string) $row['kind'], $row['origin']);
            if (isset($reportable[$row['kind']])) {
                $candidates[$number] = true;
            }

            return true;
        });

        return $reasons === [] ? [$slice, $candidates] : null;
    }

    /** Whether the project holds more than `$most` nodes of any origin, counted no further than that. */
    private function hasMoreNodesThan(int $most, string $projectId): bool
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM (SELECT 1 FROM nodes WHERE project_id = ? LIMIT ?)');
        $statement->execute([$projectId, $most + 1]);

        return (int) $statement->fetchColumn() > $most;
    }

    /**
     * How many selected edges of the whole project have each numbered node at one end.
     *
     * @param 'source_id'|'target_id' $end
     * @param array<string, int> $index
     * @param list<string> $edgeKinds
     * @return array<int, int> by node number
     */
    private function degrees(string $end, array $index, string $projectId, array $edgeKinds, int $minimumRank): array
    {
        [$filter, $values] = self::selectedEdges($projectId, $edgeKinds, $minimumRank);
        $statement = $this->pdo->prepare("SELECT {$end}, COUNT(*) FROM edges WHERE {$filter} GROUP BY {$end}");
        $statement->execute($values);
        $degrees = array_fill(0, count($index), 0);
        while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
            if (isset($index[$row[0]])) {
                $degrees[$index[$row[0]]] = (int) $row[1];
            }
        }

        return $degrees;
    }

    /**
     * The condition on `edges` that counting a degree uses, and its values.
     *
     * @param list<string> $edgeKinds
     * @return array{string, list<string|int>}
     */
    private static function selectedEdges(string $projectId, array $edgeKinds, int $minimumRank): array
    {
        $filter = sprintf('project_id = ? AND %s AND %s', EnrichedFacts::excludeSql('edges'), EdgeQueries::kindIn('kind', $edgeKinds));
        $values = [$projectId, ...$edgeKinds];

        return $minimumRank > 1 ? [$filter . ' AND ' . ConfidenceRank::atLeast('confidence'), [...$values, $minimumRank]] : [$filter, $values];
    }

    /**
     * The project's nodes with one role, as keys.
     *
     * @return array<string, true>
     */
    private function nodesWithRole(string $projectId, string $role): array
    {
        $statement = $this->pdo->prepare('SELECT DISTINCT node_id FROM classifications WHERE project_id = ? AND role = ?');
        $statement->execute([$projectId, $role]);
        $nodes = [];
        while (($id = $statement->fetchColumn()) !== false) {
            $nodes[(string) $id] = true;
        }

        return $nodes;
    }

    /**
     * What {@see DeadCodeCandidates::reachability()} finds, in its order: the
     * nodes nothing refers to, then those only tests and examples do.
     *
     * @param list<string> $ids in name order
     * @param array<int, true> $candidates
     * @param array<int, int> $in
     * @param array<int, int> $used the references from neither a test nor an example
     * @return array<string, 'unreferenced'|'test_only'>
     */
    private static function reachability(array $ids, array $candidates, array $in, array $used, bool $includeTests): array
    {
        $unreferenced = $testOnly = [];
        foreach ($candidates as $number => $_) {
            if ($in[$number] === 0) {
                $unreferenced[$ids[$number]] = 'unreferenced';
            } elseif (!$includeTests && $used[$number] === 0) {
                $testOnly[$ids[$number]] = 'test_only';
            }
        }

        return $unreferenced + $testOnly;
    }

    /**
     * The slice and its crossings renumbered in rank order, as
     * {@see self::countedSlice()} orders them: external and test nodes last
     * unless they are ranked too, then the highest degree, then name.
     *
     * @param Slice $slice numbered in name order
     * @param array<int, int> $in
     * @param array<int, int> $out
     * @param array<int, int> $cross
     * @param Bounds $bounds
     * @return array{Slice, list<int>}
     */
    private static function ranked(array $slice, array $in, array $out, array $cross, array $bounds): array
    {
        $order = [];
        foreach ($slice['external'] as $number => $external) {
            $last = ($external && !$bounds['external']) || (isset($slice['test'][$number]) && !$bounds['tests']);
            $order[$number] = ($last ? PHP_INT_MAX >> 1 : 0) - $in[$number] - $out[$number];
        }
        asort($order);
        $ranked = array_replace(self::EMPTY_SLICE, ['boundary_sets' => $slice['boundary_sets']]);
        $crossed = [];
        foreach ($order as $number => $_) {
            $rank = count($ranked['ids']);
            $id = $slice['ids'][$number];
            $ranked['ids'][] = $id;
            $ranked['index'][$id] = $rank;
            $ranked['in'][] = $in[$number];
            $ranked['out'][] = $out[$number];
            $ranked['external'][] = $slice['external'][$number];
            $crossed[] = $cross[$number];
            if (isset($slice['test'][$number])) {
                $ranked['test'][$rank] = true;
            }
            if (isset($slice['boundary_set'][$number])) {
                $ranked['boundary_set'][$rank] = $slice['boundary_set'][$number];
            }
        }

        return [$ranked, $crossed];
    }

    /**
     * Whether an edge between two numbered nodes crosses a boundary: both
     * belong to some boundary and they share none. Decided once per pair of
     * distinct sets.
     *
     * @param Slice $slice
     * @return Closure(int, int): bool
     */
    private static function crossing(array $slice): Closure
    {
        $disjoint = [];

        return static function (int $source, int $target) use (&$disjoint, $slice): bool {
            $a = $slice['boundary_set'][$source] ?? null;
            $b = $slice['boundary_set'][$target] ?? null;
            if ($a === null || $b === null || $a === $b) {
                return false;
            }
            $pair = $a < $b ? $a . ':' . $b : $b . ':' . $a;

            return $disjoint[$pair] ??= array_intersect($slice['boundary_sets'][$a], $slice['boundary_sets'][$b]) === [];
        };
    }

    /**
     * The nodes architecture_health ranks, as the facts the ranking reads.
     *
     * Each node in the slice is numbered in rank order and keeps its in and
     * out degree, whether it is external, whether it is test code, and which
     * boundaries it belongs to; nothing else about it is held. Rank order puts
     * the components the ranking keeps first (external and test ones last,
     * unless the caller includes them), then the highest degree, then name.
     * Degree is counted in SQL over every selected edge of the project, so a
     * node's callers count whether or not they are in the slice, and
     * `max_nodes` drops the lowest-ranked nodes, which cannot be hubs while
     * the window holds a rankable one. The slice used to be the first
     * `max_nodes` by name, which dropped a hub named late together with every
     * edge from outside the window. The boundaries are kept as one of a few
     * distinct sets (most nodes share their set with many others), with the
     * repository-wide boundaries left out because they partition nothing.
     *
     * Degree is two grouped counts, one per end, so each reads a covering
     * index (`edges_project_target_idx`, `edges_project_source_idx`, which
     * hold the origin enriched edges are left out by) when no confidence
     * filter is asked for. The counts finish before the first row arrives, so the first `page` rows (the hubs a caller asked for) are kept
     * even when the deadline has passed by then; the deadline is honoured from
     * the next row on, and still reported.
     *
     * @param list<string> $edgeKinds
     * @param array{nodes: int, page: int, external: bool, tests: bool, ...} $bounds max_nodes, the page size, and whether externals and tests are ranked
     * @return Slice
     */
    private function countedSlice(string $projectId, array $edgeKinds, int $minimumRank, array $bounds, int $deadline): array
    {
        $slice = ['ids' => [], 'index' => [], 'in' => [], 'out' => [], 'external' => [], 'test' => [], 'boundary_set' => [], 'boundary_sets' => [], 'truncation_reasons' => []];
        [$filter, $filterValues] = self::selectedEdges($projectId, $edgeKinds, $minimumRank);
        $statement = $this->pdo->prepare(
            'SELECT n.id, n.kind, n.origin, COALESCE(i.degree, 0) AS in_degree, COALESCE(o.degree, 0) AS out_degree FROM nodes n ' .
            sprintf('LEFT JOIN (SELECT target_id AS node_id, COUNT(*) AS degree FROM edges WHERE %s GROUP BY target_id) i ON i.node_id = n.id ', $filter) .
            sprintf('LEFT JOIN (SELECT source_id AS node_id, COUNT(*) AS degree FROM edges WHERE %s GROUP BY source_id) o ON o.node_id = n.id ', $filter) .
            'WHERE n.project_id = ? AND ' . SnapshotFacts::nativeSql('nodes', 'n') . ' ORDER BY CASE WHEN (? = 1 AND (substr(n.kind, 1, 9) = \'external_\' OR n.origin IN (\'external\', \'unresolved\'))) ' .
            'OR (? = 1 AND n.id IN (SELECT node_id FROM classifications WHERE project_id = ? AND role = ?)) THEN 1 ELSE 0 END, ' .
            'COALESCE(i.degree, 0) + COALESCE(o.degree, 0) DESC, n.canonical_name, n.id LIMIT ?',
        );
        $values = [...$filterValues, ...$filterValues, $projectId, $bounds['external'] ? 0 : 1, $bounds['tests'] ? 0 : 1, $projectId, ReportableComponent::TEST_ROLE];
        foreach ($values as $position => $value) {
            $statement->bindValue($position + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->bindValue(count($values) + 1, $bounds['nodes'] + 1, PDO::PARAM_INT);
        $statement->execute();
        // Streamed: max_nodes reaches 50,000 rows, and fetchAll() read every
        // one of them before the deadline was ever consulted.
        $seen = 0;
        try {
            while (($row = $statement->fetch()) !== false) {
                if (++$seen > $bounds['nodes']) {
                    $slice['truncation_reasons'] = ['node_limit'];
                    break;
                }
                if ($seen > $bounds['page'] && ($seen - $bounds['page']) % 64 === 1 && $this->now() > $deadline) {
                    $slice['truncation_reasons'] = ['time_limit'];
                    break;
                }
                $slice['index'][$row['id']] = count($slice['ids']);
                $slice['ids'][] = (string) $row['id'];
                $slice['in'][] = (int) $row['in_degree'];
                $slice['out'][] = (int) $row['out_degree'];
                $slice['external'][] = ReportableComponent::isExternal((string) $row['kind'], $row['origin']);
            }
        } finally {
            $statement->closeCursor();
        }

        $tests = $this->pdo->prepare('SELECT DISTINCT node_id FROM classifications WHERE project_id = ? AND role = ?');
        $tests->execute([$projectId, ReportableComponent::TEST_ROLE]);
        while (($nodeId = $tests->fetchColumn()) !== false) {
            if (isset($slice['index'][$nodeId])) {
                $slice['test'][$slice['index'][$nodeId]] = true;
            }
        }

        $this->assignBoundaries($slice, $projectId);

        return $slice;
    }

    /**
     * Gives every node of the slice its boundary set.
     *
     * Memberships are read in node order from
     * `boundary_memberships_project_node_idx` alone, which holds the boundary
     * too; ordering by `bm.boundary_id` rather than its equal `b.id` keeps that
     * order the index's own, with no sort. Repository-wide boundaries are left
     * out because they partition nothing.
     *
     * @param Slice $slice
     */
    private function assignBoundaries(array &$slice, string $projectId): void
    {
        $repositoryWide = $this->repositoryWideBoundaryIds($projectId);
        $memberships = $this->pdo->prepare(
            'SELECT bm.node_id, b.id FROM boundary_memberships bm JOIN boundaries b ON b.id = bm.boundary_id ' .
            'WHERE bm.project_id = ? ORDER BY bm.node_id, bm.boundary_id',
        );
        $memberships->execute([$projectId]);
        // Rows arrive grouped by node: each group becomes that node's set.
        $setIndex = [];
        $current = null;
        $members = [];
        while (($row = $memberships->fetch()) !== false) {
            $nodeId = (string) $row['node_id'];
            if ($nodeId !== $current) {
                if ($current !== null) {
                    self::assignBoundarySet($slice, $setIndex, $current, $members);
                }
                $current = $nodeId;
                $members = [];
            }
            if (!isset($repositoryWide[(string) $row['id']])) {
                $members[] = (string) $row['id'];
            }
        }
        if ($current !== null) {
            self::assignBoundarySet($slice, $setIndex, $current, $members);
        }
    }

    /**
     * Gives a node of the slice its boundary set, adding the set when it is the first node to hold it.
     *
     * A node outside the slice, or one whose boundaries are all repository-wide, gets none.
     *
     * @param Slice $slice
     * @param array<string, int> $setIndex the sets so far, keyed by their members
     * @param list<string> $members the node's boundary ids, sorted
     */
    private static function assignBoundarySet(array &$slice, array &$setIndex, string $nodeId, array $members): void
    {
        if ($members === [] || !isset($slice['index'][$nodeId])) {
            return;
        }
        $key = implode("\0", $members);
        if (!isset($setIndex[$key])) {
            $setIndex[$key] = count($slice['boundary_sets']);
            $slice['boundary_sets'][] = $members;
        }
        $slice['boundary_set'][$slice['index'][$nodeId]] = $setIndex[$key];
    }
}
