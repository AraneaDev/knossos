<?php

declare(strict_types=1);

namespace Knossos\Query;

use InvalidArgumentException;
use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
use Knossos\Store\ChunkedInQuery;
use Knossos\Store\EnrichedFacts;
use Knossos\Store\NodeQueries;

/**
 * Dependency cycles: the strongly connected components of the selected dependency graph.
 *
 * Its own class because three answers lean on it: `dependency_cycles` itself,
 * the cycle signal `architecture_health` folds into its hotspots, and the
 * cycles `review_diff` reports. Each reaches the same search with the same
 * bounds, so none of them can come to count a cycle the others do not. A
 * cycle is a fact about native code, so enriched edges never close one
 * ({@see EnrichedFacts}). The graph is built by {@see CycleGraphBuilder},
 * from rows this class reads or from rows `architecture_health` read for its
 * degrees and handed on ({@see self::listing()}).
 *
 * @phpstan-import-type CycleGraph from CycleGraphBuilder
 */
final readonly class DependencyCycleQuery extends AbstractArchitectureQueryService
{
    /**
     * Strongly connected components, bounded by node, edge, and time limits.
     *
     * Search bare endpoint pairs. Loading names, file paths and lines for
     * every edge would dominate the deadline, so hydrate only reported cycles.
     *
     * max_nodes counts only the nodes that take part in a selected edge, so a
     * symbol nothing depends on and that depends on nothing never uses it up.
     *
     * touchingIds keeps only the cycles with a member among those node ids, and
     * does so before limit applies, so a caller asking about one change gets
     * the cycles it touches however many others sort ahead of them. Empty means
     * every cycle. Given, `bounds.touching_total` (internal, no tool exposes
     * it) counts every touching cycle the search found, the ones past
     * `limit` included.
     *
     * withinType keeps the cycles inside one type ({@see OneTypeCycles}), a
     * symbol that only calls itself still left out, and marks every cycle:
     * `within_type`, and `type`, the canonical name of the type it stays
     * inside (null for one between types). Those come after every cycle
     * between types under a limit of their own: `result_limit` says only
     * that cycles between types were cut, and `bounds.within_type_truncated`
     * whether these were. A self-loop asked for too is one of these.
     *
     * includeFacades keeps the edges a re-export facade adds, which are left
     * out by default: a `re_exports` edge, and an `imports` edge between a
     * module and one of its own ancestors ({@see ReExportFacades}, the
     * definition the quality gate applies too). A parent that re-exports its
     * children (`pub use child::Item;`, an `index.ts` barrel) while they
     * import what they share back through it (`use super::Shared;`) is the
     * idiomatic layout, not a tangle; with those edges every such parent and
     * child read as one cycle, and a real one between siblings could not be
     * told apart. `bounds.facade_edges_ignored` counts them.
     *
     * offset pages through the cycles, largest first: it skips that many
     * between types, and as many inside one type when withinType lists those.
     * `bounds.cycles_total` counts every cycle found and
     * `pagination.next_offset` is where the next page starts, null on the last.
     * includeDeferredImports keeps the imports that run only when the code
     * around them is called ({@see \Knossos\Scanner\Protocol\DeferredImportEdge}),
     * which are left out by default: a Python `import` inside a function body
     * closes no cycle when the modules load, and is how a project breaks one
     * on purpose. `bounds.deferred_imports_ignored` counts them.
     *
     * @param list<string> $edgeKinds
     * @param list<string> $touchingIds
     */
    public function dependencyCycles(string $projectId, array $edgeKinds = [], string $minConfidence = 'possible', int $limit = 20, int $maxNodes = QueryBounds::MAX_NODES, int $maxEdges = QueryBounds::MAX_EDGES, int $timeoutMs = 1000, bool $includeSelfLoops = false, array $touchingIds = [], bool $withinType = false, bool $includeFacades = false, int $offset = 0, bool $includeDeferredImports = false): ResultEnvelope
    {
        $project = $this->project($projectId);
        [$confidenceRank, $edgeKinds] = $this->cycleArguments($edgeKinds, $minConfidence, $limit, $maxNodes, $maxEdges, $timeoutMs);
        if ($offset < 0) {
            throw new InvalidArgumentException('offset must be at least 0.');
        }

        $deadline = $this->deadline($timeoutMs);
        $maxNodes = min($maxNodes, $this->budget?->allowance('nodes') ?? $maxNodes);
        $maxEdges = min($maxEdges, $this->budget?->allowance('edges') ?? $maxEdges);
        // One read transaction over both phases, so the details are loaded
        // from the same snapshot the search ran over; a scan that commits in
        // between cannot take away a row the search counted on.
        $own = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();
        try {
            $builder = $this->graphBuilder($projectId, $edgeKinds, $confidenceRank[$minConfidence], $maxNodes, $maxEdges, $includeFacades, $includeDeferredImports);
            $reasons = $this->streamBounded(
                CycleGraphBuilder::read($this->pdo, $projectId, $edgeKinds, $confidenceRank[$minConfidence], $maxEdges),
                $maxEdges,
                $deadline,
                $builder->add(...),
            );
            $search = $this->cycleSearch($builder->graph($reasons), $confidenceRank, $limit, $deadline, $includeSelfLoops, $touchingIds, $withinType, $offset);
        } finally {
            if ($own) {
                $this->pdo->commit();
            }
        }

        $this->budget?->charge('nodes', $search['nodes_examined']);
        $this->budget?->charge('edges', $search['edges_examined']);
        return $this->cyclesEnvelope($project, $search, ['limit' => $limit, 'max_nodes' => $maxNodes, 'max_edges' => $maxEdges, 'timeout_ms' => $timeoutMs], $withinType, $includeFacades, [$edgeKinds, $confidenceRank[$minConfidence], $offset]);
    }

    /**
     * The cycles `$listing` asks for, searched in `$graph` when that is the
     * graph the listing would read, and read afresh otherwise.
     *
     * `$graph` is one a caller built from rows it read for itself (see
     * {@see self::graphBuilder()}), and searched already when it carries its
     * `scan` ({@see self::searched()}). It is the listing's own graph when it
     * selected the same edge kinds at the same confidence, under the same node
     * and edge caps, with facades left out or kept alike; the answer is then
     * the one {@see self::dependencyCycles()} gives, but for a bound: the
     * graph is cut where the caller's read was, and searched within the
     * caller's deadline when it was searched already. The listing's own time
     * budget bounds the rest. The caller holds the read transaction.
     *
     * The listing reports the budget it ran under: `$windowMs`, the caller's,
     * when the caller both read and searched the graph, since nothing of the
     * listing's own budget was then spent; else its own.
     *
     * @param array<string, mixed>|null $graph a {@see CycleGraphBuilder} graph
     * @phpstan-param CycleGraph|null $graph
     * @param int|null $windowMs the time budget the caller read and searched `$graph` within
     */
    public function listing(string $projectId, CycleListing $listing, ?array $graph, ?int $windowMs = null): ResultEnvelope
    {
        [$confidenceRank, $edgeKinds] = $this->cycleArguments($listing->edgeKinds, $listing->minConfidence, $listing->limit, $listing->maxNodes, $listing->maxEdges, $listing->timeoutMs);
        $kinds = $edgeKinds;
        sort($kinds);
        $wanted = ['kinds' => $kinds, 'rank' => $confidenceRank[$listing->minConfidence], 'max_nodes' => $listing->maxNodes, 'max_edges' => $listing->maxEdges, 'facades_left_out' => !$listing->includeFacades, 'deferred_left_out' => !$listing->includeDeferredImports];
        if ($graph === null || $graph['read'] !== $wanted) {
            return $this->dependencyCycles($projectId, $listing->edgeKinds, $listing->minConfidence, $listing->limit, $listing->maxNodes, $listing->maxEdges, $listing->timeoutMs, withinType: $listing->withinType, includeFacades: $listing->includeFacades, includeDeferredImports: $listing->includeDeferredImports);
        }
        $project = $this->project($projectId);
        $search = $this->cycleSearch($graph, $confidenceRank, $listing->limit, $this->deadline($listing->timeoutMs), false, [], $listing->withinType);

        $timeoutMs = isset($graph['scan']) && $windowMs !== null ? $windowMs : $listing->timeoutMs;

        return $this->cyclesEnvelope($project, $search, ['limit' => $listing->limit, 'max_nodes' => $listing->maxNodes, 'max_edges' => $listing->maxEdges, 'timeout_ms' => $timeoutMs], $listing->withinType, $listing->includeFacades, [$edgeKinds, $confidenceRank[$listing->minConfidence], 0]);
    }

    /**
     * An empty graph for the project's edges of `$edgeKinds`, at least
     * `$minimumRank` sure, to be fed the rows of {@see CycleGraphBuilder::read()}.
     * Unless `$includeFacades`, it leaves out the edges a re-export facade
     * adds, read here from the project's `contains` edges, and unless
     * `$includeDeferredImports`, the imports that run only when called.
     *
     * @param list<string> $edgeKinds
     */
    public function graphBuilder(string $projectId, array $edgeKinds, int $minimumRank, int $maxNodes, int $maxEdges, bool $includeFacades = false, bool $includeDeferredImports = false): CycleGraphBuilder
    {
        return new CycleGraphBuilder($edgeKinds, $minimumRank, $maxNodes, $maxEdges, $includeFacades ? null : $this->facades($projectId), $includeDeferredImports);
    }

    /**
     * `$graph` with its strongly connected components found, searched until
     * `$deadline` at most, so every listing over it shares the one search.
     *
     * @param array<string, mixed> $graph a {@see CycleGraphBuilder} graph
     * @phpstan-param CycleGraph $graph
     * @return array<string, mixed>
     * @phpstan-return CycleGraph
     */
    public function searched(array $graph, int $deadline): array
    {
        $graph['scan'] = $this->stronglyConnectedComponents($graph['adjacency'], $graph['reverse'], $deadline);

        return $graph;
    }

    /**
     * The validated bounds of a cycle search, with the confidence ranks and
     * the edge kinds it reads.
     *
     * @param list<string> $edgeKinds
     * @return array{0: array<string, int>, 1: list<string>}
     */
    private function cycleArguments(array $edgeKinds, string $minConfidence, int $limit, int $maxNodes, int $maxEdges, int $timeoutMs): array
    {
        self::assertLimit($limit);
        if ($maxNodes < 1 || $maxNodes > QueryBounds::MAX_NODES) {
            throw new InvalidArgumentException(sprintf('max_nodes must be between 1 and %d.', QueryBounds::MAX_NODES));
        }
        $confidenceRank = $this->confidenceQueryBounds($maxEdges, $timeoutMs, $minConfidence, GraphSizedBudget::MAX_MS);

        return [$confidenceRank, self::selectedEdgeKinds($edgeKinds, self::IMPACT_EDGE_KINDS, 'dependency')];
    }

    /**
     * The dependency_cycles envelope for a search, its bounds named in the
     * summary when it was cut.
     *
     * @param array<string, mixed> $project
     * @param array{nodes_examined: int, edges_examined: int, truncation_reasons: list<string>, cycles: list<array<string, mixed>>, evidence: list<array<string, mixed>>, within_type_total: int, within_type_truncated: bool, facade_edges_ignored: int, include_deferred_imports: bool, deferred_imports_ignored: int, touching_total: int|null, total: int, next_offset: int|null, ranked: list<list<string>>} $search
     * @param array{limit: int, max_nodes: int, max_edges: int, timeout_ms: int} $bounds the caller's bounds, reported first and in this order
     * @param array{0: list<string>, 1: int, 2: int} $read the edge kinds and confidence rank the search read, and the page's offset
     */
    private function cyclesEnvelope(array $project, array $search, array $bounds, bool $withinType, bool $includeFacades, array $read): ResultEnvelope
    {
        $truncationReasons = $search['truncation_reasons'];
        $cycles = $search['cycles'];
        $offset = $read[2];
        $reasons = array_values(array_diff($truncationReasons, ['result_limit', 'member_limit', 'internal_edge_limit']));
        $answer = QueryCoverage::search($reasons, $search['total'] > 0);
        $presentation = QueryCoverage::lists(['cycles' => $cycles], ['cycles' => $search['total']]);
        foreach ($cycles as $index => $cycle) {
            $presentation += QueryCoverage::lists($cycle, ['members' => $cycle['size'], 'relationships' => $cycle['relationship_count']], "cycles.$index.");
            unset($cycles[$index]['relationship_count']);
        }

        [$summary, $searchSummary] = $this->cyclesSummary($project['id'], $search, $read, $answer);
        return new ResultEnvelope(
            $project['id'],
            $project['active_scan_id'],
            $summary,
            [
                'cycles' => $cycles,
                // The cycles are the paged list: a page trimmed to fit a
                // character budget resumes at the first one it left out.
                'pagination' => ['list' => 'cycles', 'offset' => $offset, 'next_offset' => $search['next_offset']],
                'bounds' => $bounds + [
                    'offset' => $offset, 'cycles_total' => $search['total'],
                    'nodes_examined' => $search['nodes_examined'],
                    'edges_examined' => $search['edges_examined'], 'truncation_reasons' => $truncationReasons,
                    'include_facades' => $includeFacades, 'facade_edges_ignored' => $search['facade_edges_ignored'],
                    'include_deferred_imports' => $search['include_deferred_imports'], 'deferred_imports_ignored' => $search['deferred_imports_ignored'],
                ] + ($withinType ? ['within_type_total' => $search['within_type_total'], 'within_type_truncated' => $search['within_type_truncated']] : [])
                    + ($search['touching_total'] === null ? [] : ['touching_total' => $search['touching_total']]),
            ],
            $search['evidence'],
            [
                'Cycles are derived from the selected static dependency relationships and confidence threshold.',
                'Imports and re-exports that carry only types are erased at compile time and are not treated as dependencies, so a loop closed by nothing but `import type` is not reported.',
                ...($search['include_deferred_imports'] ? [] : ['Imports that run only when the code around them is called (a Python import inside a function body) close no cycle when the modules load and are left out. Pass include_deferred_imports to keep them.']),
                ...($includeFacades ? [] : ['Re-export facades are left out: `re_exports` edges and imports between a module and its own ancestor (a parent re-exporting its children while they import shared items back through it). Pass include_facades to keep them.']),
            ],
            $truncationReasons !== [],
            answer: $answer,
            presentation: $presentation,
            bounds: $bounds + ['offset' => $offset],
            searchSummary: $searchSummary,
            ranked: ['cycles' => $search['ranked']],
        );
    }

    /**
     * Lead with unfinished work, then describe the page and its detail counts.
     *
     * @param array{edges_examined: int, truncation_reasons: list<string>, cycles: list<array<string, mixed>>, total: int, next_offset: int|null, ranked: list<list<string>>} $search
     * @param array{0: list<string>, 1: int, 2: int} $read
     * @return array{string, string} The page summary and the search facts without display counts.
     */
    private function cyclesSummary(string $projectId, array $search, array $read, Answer $answer): array
    {
        [$kinds, $rank, $offset] = $read;
        $total = $search['total'];
        $listed = count($search['cycles']);
        $components = sprintf('%d dependency cycle component%s', $total, $total === 1 ? '' : 's');
        $page = $listed < $total || $offset > 0 ? sprintf('listing %d from offset %d', $listed, $offset) : null;
        $next = $search['next_offset'] === null ? '' : sprintf(' Pass offset %d for the next page.', $search['next_offset']);
        $stopped = IncompleteWalk::stoppedBy($answer->reasons);
        if ($stopped !== []) {
            $found = $total === 0 ? 'no dependency cycle found' : 'found ' . $components;

            $searchSummary = IncompleteWalk::summary($stopped, $search['edges_examined'], IncompleteWalk::edgeTotal($this->pdo, $projectId, $kinds, $rank), $found);
            $summary = $searchSummary . ($page === null ? '' : ' ' . ucfirst($page) . '.') . $next;
        } else {
            $searchSummary = 'Found ' . $components . '.';
            $summary = 'Found ' . $components . ($page === null ? '' : '; ' . $page) . '.' . $next;
        }
        $missing = in_array('missing_detail', $answer->reasons, true) ? ' Some cycle details were unavailable.' : '';
        $details = [];
        foreach (['members' => 'size', 'relationships' => 'relationship_count'] as $list => $key) {
            $found = array_sum(array_column($search['cycles'], $key));
            $shown = array_sum(array_map('count', array_column($search['cycles'], $list)));
            if ($shown < $found) {
                $details[] = sprintf('%d of %d %s', $shown, $found, $list);
            }
        }
        $preview = $details === [] ? '' : ' Showing ' . implode(' and ', $details) . '.';
        return [$summary . $missing . $preview, $searchSummary . $missing];
    }

    /**
     * Both phases of the cycle search: the graph searched as numbered
     * endpoint pairs (or its search taken from its `scan`, when it was
     * searched already), then the reported components' details loaded.
     *
     * @param array<string, mixed> $graph a {@see CycleGraphBuilder} graph
     * @phpstan-param CycleGraph $graph
     * @param array<string, int> $confidenceRank
     * @param list<string> $touchingIds
     * @return array{nodes_examined: int, edges_examined: int, truncation_reasons: list<string>, cycles: list<array<string, mixed>>, evidence: list<array<string, mixed>>, within_type_total: int, within_type_truncated: bool, facade_edges_ignored: int, include_deferred_imports: bool, deferred_imports_ignored: int, touching_total: int|null, total: int, next_offset: int|null, ranked: list<list<string>>}
     */
    private function cycleSearch(array $graph, array $confidenceRank, int $limit, int $deadline, bool $includeSelfLoops, array $touchingIds, bool $withinType = false, int $offset = 0): array
    {
        $truncation = new Truncation();
        $truncation->add(...$graph['truncation_reasons']);
        $componentScan = $graph['scan'] ?? $this->stronglyConnectedComponents($graph['adjacency'], $graph['reverse'], $deadline);
        if ($componentScan['timed_out']) {
            $truncation->add('time_limit');
        }
        // A single self-recursive symbol is ordinary recursion, not an
        // architectural tangle, so self-loops are opt-in.
        $components = [];
        foreach ($componentScan['components'] as $component) {
            if (count($component) > 1 || ($includeSelfLoops && isset($graph['self_loops'][$component[0]]))) {
                $components[] = $component;
            }
        }
        $nodeIds = $graph['node_ids'];
        $components = array_map(static function (array $component) use ($nodeIds): array {
            $members = [];
            foreach ($component as $index) {
                $members[] = $nodeIds[$index];
            }
            sort($members, SORT_STRING);

            return $members;
        }, $components);
        // Recursion inside one type is opt-in for the same reason a self-loop is; asked for, it is marked.
        $declaringType = $components !== [] && (!$includeSelfLoops || $withinType) ? $this->declaringTypes(array_merge(...$components)) : [];
        if (!$includeSelfLoops && !$withinType && $components !== []) {
            $components = array_values(array_filter($components, static fn(array $members): bool => !OneTypeCycles::withinOneType($members, $declaringType)));
        }
        if ($touchingIds !== []) {
            $touching = array_fill_keys($touchingIds, true);
            $components = array_values(array_filter($components, static function (array $members) use ($touching): bool {
                foreach ($members as $id) {
                    if (isset($touching[$id])) {
                        return true;
                    }
                }

                return false;
            }));
        }
        // Largest first. Asked for, the cycles that stay inside one type (a
        // self-loop among them) come after every other, under a limit of their
        // own: they neither cut a cycle between types nor mark that count as cut.
        $largestFirst = static fn(array $a, array $b): int => (count($b) <=> count($a)) ?: ($a[0] <=> $b[0]);
        $inside = [];
        if ($withinType) {
            $between = [];
            foreach ($components as $members) {
                if (count($members) === 1 || OneTypeCycles::withinOneType($members, $declaringType)) {
                    $inside[] = $members;
                } else {
                    $between[] = $members;
                }
            }
            $components = $between;
            usort($inside, $largestFirst);
        }
        usort($components, $largestFirst);
        $withinTotal = count($inside);
        $total = count($components) + $withinTotal;
        $touchingTotal = $touchingIds === [] ? null : $total;
        $tail = [...array_slice($components, $offset + $limit), ...array_slice($inside, $offset + $limit)];
        [$components, $cut] = Page::cut(array_slice($components, $offset), $limit);
        if ($cut) {
            $truncation->add('result_limit');
        }
        [$inside, $insideCut] = Page::cut(array_slice($inside, $offset), $limit);
        $listed = [...$components, ...$inside];

        $detail = $this->cycleDetails($listed, $graph, $confidenceRank, $includeSelfLoops);
        $truncation->add(...$detail['truncation_reasons']);
        if ($withinType) {
            $detail['cycles'] = $this->marked($detail['cycles'], count($components), $inside, $declaringType);
        }

        return [
            'nodes_examined' => count($nodeIds), 'edges_examined' => count($graph['edge_ids']),
            'truncation_reasons' => $truncation->reasons(),
            'ranked' => [...$listed, ...$tail],
            'cycles' => $detail['cycles'], 'evidence' => $detail['evidence'],
            'within_type_total' => $withinTotal, 'within_type_truncated' => $insideCut, 'facade_edges_ignored' => $graph['facade_edges'],
            'include_deferred_imports' => !$graph['read']['deferred_left_out'], 'deferred_imports_ignored' => $graph['deferred_edges'],
            'touching_total' => $touchingTotal,
            'total' => $total, 'next_offset' => $cut || $insideCut ? $offset + $limit : null,
        ];
    }

    /**
     * The project's re-export facades ({@see ReExportFacades}), from the
     * `contains` edges between two modules.
     *
     * Read from the modules, through the index on each edge's target: a module
     * is contained by one or two edges, where a project's `contains` edges are
     * mostly a file holding its symbols. Read from the `contains` edges, each
     * one cost two lookups of a node at random, and on a cold cache a project
     * of 74,000 such edges spent 4.8 s of the search's 5 s before reading its
     * first edge; from the 3,200 modules it took 1.6 s.
     */
    private function facades(string $projectId): ReExportFacades
    {
        $statement = $this->pdo->prepare(
            'SELECT e.source_id, e.target_id FROM nodes t INDEXED BY nodes_project_kind_idx '
            . "JOIN edges e INDEXED BY edges_project_target_idx ON e.project_id = t.project_id AND e.target_id = t.id AND e.kind = 'contains' AND " . EnrichedFacts::excludeSql('e') . ' '
            . "JOIN nodes s ON s.id = e.source_id WHERE t.project_id = ? AND t.kind = 'module' AND s.kind = 'module'",
        );
        $statement->execute([$projectId]);

        return ReExportFacades::fromContains($statement->fetchAll(\PDO::FETCH_NUM));
    }

    /**
     * Members, relationships and evidence for the reported components, loaded for those alone.
     *
     * Each component lists its first 100 members and the first 200 edges that
     * join two of them, in the order the search read them; trimming either is
     * reported as member_limit or internal_edge_limit, and a member or edge
     * whose row cannot be loaded as missing_detail.
     *
     * @param list<list<string>> $components member ids, each component sorted
     * @param array{node_index: array<string, int>, edge_ids: list<string>, edge_sources: list<int>, edge_targets: list<int>} $graph
     * @param array<string, int> $confidenceRank
     * @return array{cycles: list<array<string, mixed>>, evidence: list<array<string, mixed>>, truncation_reasons: list<string>}
     */
    private function cycleDetails(array $components, array $graph, array $confidenceRank, bool $includeSelfLoops = false): array
    {
        $componentOf = [];
        foreach ($components as $componentIndex => $component) {
            foreach ($component as $id) {
                $componentOf[$graph['node_index'][$id]] = $componentIndex;
            }
        }
        $internal = array_fill(0, count($components), []);
        if ($componentOf !== []) {
            foreach ($graph['edge_sources'] as $position => $source) {
                $componentIndex = $componentOf[$source] ?? null;
                // A self-call inside a cycle is recursion, not one of the
                // relationships that make the cycle.
                if ($componentIndex !== null && ($componentOf[$graph['edge_targets'][$position]] ?? null) === $componentIndex
                    && ($includeSelfLoops || $graph['edge_targets'][$position] !== $source)) {
                    $internal[$componentIndex][] = $position;
                }
            }
        }
        $sampledIds = $memberIds = [];
        foreach ($components as $componentIndex => $component) {
            foreach (array_slice($internal[$componentIndex], 0, 200) as $position) {
                $sampledIds[] = $graph['edge_ids'][$position];
            }
            array_push($memberIds, ...array_slice($component, 0, 100));
        }
        $edgeRows = $this->rowsByIds(
            'SELECT e.id, e.kind, e.source_id, e.target_id, e.origin, e.confidence, e.start_line, e.end_line, ' . EdgeEvidencePath::sql() . ' AS relative_path ' .
            'FROM edges e LEFT JOIN files f ON f.id = e.file_id WHERE e.id IN (%s)',
            $sampledIds,
        );
        $nodeRows = $this->rowsByIds('SELECT id, kind, canonical_name, display_name, confidence FROM nodes WHERE id IN (%s)', $memberIds);
        $boundaryMap = $this->boundaryNames($memberIds);

        $cycles = $evidence = $truncationReasons = [];
        foreach ($components as $componentIndex => $component) {
            $edgeTruncated = count($internal[$componentIndex]) > 200;
            $memberTruncated = count($component) > 100;
            // Per-cycle member/edge trimming is real result truncation; surface
            // it on the envelope so dependency_cycles never reports truncated:false
            // over demonstrably truncated cycle detail.
            if ($memberTruncated) {
                $truncationReasons[] = 'member_limit';
            }
            if ($edgeTruncated) {
                $truncationReasons[] = 'internal_edge_limit';
            }
            $cycleEdges = [];
            $minimum = 3;
            // Both phases read one snapshot, so a row is missing only where the
            // graph itself lacks it: an edge left pointing at a node that is
            // gone. The cycle says so rather than shrinking without a word.
            $missing = false;
            foreach (array_slice($internal[$componentIndex], 0, 200) as $position) {
                $edge = $edgeRows[$graph['edge_ids'][$position]] ?? null;
                if ($edge === null) {
                    $missing = true;
                    continue;
                }
                $minimum = min($minimum, $confidenceRank[$edge['confidence']]);
                $cycleEdges[] = [
                    'id' => $edge['id'], 'kind' => $edge['kind'], 'source_id' => $edge['source_id'],
                    'target_id' => $edge['target_id'], 'origin' => $edge['origin'], 'confidence' => $edge['confidence'],
                    // Where the edge is, so the relationship that closes the
                    // cycle can be found without a lookup per edge.
                    'path' => $edge['relative_path'], 'line' => $edge['start_line'] === null ? null : (int) $edge['start_line'],
                ];
                if ($edge['relative_path'] !== null && count($evidence) < 500) {
                    $evidence[] = [
                        'component_index' => $componentIndex, 'edge_id' => $edge['id'], 'path' => $edge['relative_path'],
                        'start_line' => $edge['start_line'], 'end_line' => $edge['end_line'],
                    ];
                }
            }
            $members = [];
            foreach (array_slice($component, 0, 100) as $id) {
                if (isset($nodeRows[$id])) {
                    $members[] = $nodeRows[$id] + ['boundaries' => $boundaryMap[$id] ?? []];
                } else {
                    $missing = true;
                }
            }
            if ($missing) {
                $truncationReasons[] = 'missing_detail';
            }
            $cycles[] = [
                'size' => count($component),
                'minimum_confidence' => array_search($minimum, $confidenceRank, true),
                // Full membership (pre-slice) so callers such as architecture_health
                // can flag every participant, not just the first 100.
                'member_ids' => $component,
                'members' => $members,
                'relationships' => $cycleEdges,
                'relationship_count' => count($internal[$componentIndex]),
                'truncated' => $edgeTruncated || $memberTruncated || $missing,
                'truncation_reasons' => array_values(array_filter([$memberTruncated ? 'member_limit' : null, $edgeTruncated ? 'internal_edge_limit' : null, $missing ? 'missing_detail' : null])),
            ];
        }

        return ['cycles' => $cycles, 'evidence' => $evidence, 'truncation_reasons' => $truncationReasons];
    }

    /**
     * Each cycle marked: whether it stays inside one type, and that type's
     * canonical name (null for a cycle between types, and for a self-loop on
     * a symbol no type declares).
     *
     * @param list<array<string, mixed>> $cycles the `$between` cycles between types, then one per `$inside`
     * @param list<list<string>> $inside member ids of the cycles inside one type
     * @param array<string, string> $declaringType member id => type id
     * @return list<array<string, mixed>>
     */
    private function marked(array $cycles, int $between, array $inside, array $declaringType): array
    {
        $typeIds = [];
        foreach ($inside as $index => $members) {
            $typeIds[$between + $index] = $declaringType[$members[0]] ?? null;
        }
        $names = NodeQueries::canonicalNames($this->pdo, array_values(array_unique(array_filter($typeIds, 'is_string'))));

        return array_map(static function (array $cycle, int $index) use ($between, $typeIds, $names): array {
            $typeId = $typeIds[$index] ?? null;

            return $cycle + [
                'within_type' => $index >= $between,
                'type' => $typeId === null ? null : ($names[$typeId] ?? $typeId),
            ];
        }, $cycles, array_keys($cycles));
    }

    /**
     * The class, interface, trait or enum that contains each of these members.
     *
     * @param list<string> $memberIds
     * @return array<string, string> member id => type id
     */
    private function declaringTypes(array $memberIds): array
    {
        $types = [];
        foreach (ChunkedInQuery::rows(
            $this->pdo,
            "SELECT e.target_id, e.source_id FROM edges e JOIN nodes p ON p.id = e.source_id WHERE e.kind = 'contains' "
            . "AND p.kind IN ('" . implode("', '", OneTypeCycles::TYPE_KINDS) . "') AND e.target_id IN (%s)",
            array_values(array_unique($memberIds)),
            mode: \PDO::FETCH_NUM,
        ) as [$member, $type]) {
            $types[(string) $member] = (string) $type;
        }

        return $types;
    }

    /**
     * Rows keyed by their id column, fetched in chunks small enough for SQLite's parameter limit.
     *
     * @param string $sql a query whose `%s` is replaced by the placeholders of one chunk
     * @param list<string> $ids
     * @return array<string, array<string, mixed>>
     */
    private function rowsByIds(string $sql, array $ids): array
    {
        $rows = [];
        foreach (ChunkedInQuery::rows($this->pdo, $sql, array_values(array_unique($ids))) as $row) {
            $rows[$row['id']] = $row;
        }

        return $rows;
    }
}
