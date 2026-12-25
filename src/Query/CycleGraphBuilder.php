<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Scanner\Protocol\ConfidenceRank;
use Knossos\Scanner\Protocol\DeferredImportEdge;
use Knossos\Scanner\Protocol\ErasedTypeEdge;
use Knossos\Scanner\Protocol\NameStringEdge;
use Knossos\Store\EdgeQueries;
use Knossos\Store\EnrichedFacts;
use PDO;
use PDOStatement;

/**
 * The dependency graph a cycle search runs over, built one edge row at a time.
 *
 * Its own class so that one read of the selected edges can feed it and
 * something else: `architecture_health` counts its degrees over the same rows
 * it hands this, where it used to read them a second time for its cycle
 * signal. The rows come from {@see self::read()}, in the order the search has
 * always read them, and what the graph keeps of them is decided here alone:
 * an import that carries only types is erased and never joins two nodes, and
 * an edge a re-export facade adds ({@see ReExportFacades}) is left out and
 * counted when the facades are given. An import that runs only when the
 * code around it is called ({@see DeferredImportEdge}) is left out and counted
 * too, unless asked to be kept.
 *
 * Each node is numbered in the order the rows first meet it, and the search
 * runs over those numbers rather than over the ids. An edge keeps its id and
 * its two ends, so the details of the few edges inside a reported component
 * can be loaded afterwards in the order they were read. The graph stops
 * growing at the first edge whose new node would exceed `max_nodes`; that
 * edge's source still counts when it was new, as it always has.
 *
 * @phpstan-type CycleGraph array{node_ids: list<string>, node_index: array<string, int>, adjacency: list<list<int>>, reverse: list<list<int>>, self_loops: array<int, true>, edge_ids: list<string>, edge_sources: list<int>, edge_targets: list<int>, truncation_reasons: list<string>, facade_edges: int, deferred_edges: int, read: array{kinds: list<string>, rank: int, max_nodes: int, max_edges: int, facades_left_out: bool, deferred_left_out: bool}, scan?: array{components: list<list<int>>, timed_out: bool}}
 */
final class CycleGraphBuilder
{
    /** @var list<string> */
    private array $nodeIds = [];
    /** @var array<string, int> */
    private array $nodeIndex = [];
    /** @var list<list<int>> */
    private array $adjacency = [];
    /** @var list<list<int>> */
    private array $reverse = [];
    /** @var array<int, true> */
    private array $selfLoops = [];
    /** @var list<string> */
    private array $edgeIds = [];
    /** @var list<int> */
    private array $edgeSources = [];
    /** @var list<int> */
    private array $edgeTargets = [];
    private int $facadeEdges = 0;
    private int $deferredEdges = 0;
    private bool $nodeLimitHit = false;

    /**
     * @param list<string> $edgeKinds the kinds the rows were selected by
     * @param ?ReExportFacades $facades the project's facades, when they are left out
     * @param bool $includeDeferred keep the imports that run only when the code around them is called
     */
    public function __construct(
        private readonly array $edgeKinds,
        private readonly int $minimumRank,
        private readonly int $maxNodes,
        private readonly int $maxEdges,
        private readonly ?ReExportFacades $facades = null,
        private readonly bool $includeDeferred = false,
    ) {}

    /**
     * The project's selected edges as the graph reads them, executed and ready
     * to stream: id, kind and both ends, and the attributes of imports and
     * re-exports alone, which the erased-import test reads. One row past
     * `max_edges` is asked for, so a reader can tell a cap that was reached
     * from one that was met exactly.
     *
     * Read through the kind index, which SQLite then sorts
     * ({@see EdgeQueries::WHOLE_GRAPH_HINT}).
     *
     * @param list<string> $edgeKinds
     */
    public static function read(PDO $pdo, string $projectId, array $edgeKinds, int $minimumRank, int $maxEdges): PDOStatement
    {
        $placeholders = implode(',', array_fill(0, count($edgeKinds), '?'));
        $statement = $pdo->prepare(
            "SELECT e.id, e.kind, e.source_id, e.target_id, CASE WHEN e.kind IN ('imports', 're_exports') THEN e.attributes_json WHEN e.kind = 'references' AND e." . NameStringEdge::SQL . ' THEN e.attributes_json END AS attributes_json ' .
            'FROM edges e ' . EdgeQueries::WHOLE_GRAPH_HINT . ' WHERE e.project_id = ? AND ' . EnrichedFacts::excludeSql('e') . ' ' .
            sprintf('AND e.kind IN (%s) ', $placeholders) .
            'AND ' . ConfidenceRank::atLeast('e.confidence') . ' ' .
            'ORDER BY e.source_id, e.target_id, e.kind, e.id LIMIT ?',
        );
        $statement->execute([$projectId, ...$edgeKinds, $minimumRank, $maxEdges + 1]);

        return $statement;
    }

    /**
     * Take one row of {@see self::read()} into the graph. False once the node
     * cap is reached: that row and every later one are left out.
     *
     * The graph is built in flat arrays, each end looked up once, because this
     * runs once per selected edge: on a scan of this repository (85,000 edges)
     * writing through one nested array, and numbering both ends in a loop,
     * cost 80 ms of 470.
     *
     * @param array<string, mixed> $row
     */
    public function add(array $row): bool
    {
        if ($this->nodeLimitHit) {
            return false;
        }
        // Dropped before the node cap sees it, so a pair joined by nothing but
        // erased type imports contributes neither the edge nor the two nodes
        // it would have introduced, and the same for a string that spells a
        // name. Only those carry attributes here, so any other edge is kept
        // unread.
        if ($row['attributes_json'] !== null && (ErasedTypeEdge::matches($row) || NameStringEdge::matches($row))) {
            return true;
        }
        if (!$this->includeDeferred && $row['attributes_json'] !== null && DeferredImportEdge::matches($row)) {
            ++$this->deferredEdges;

            return true;
        }
        $sourceId = (string) $row['source_id'];
        $targetId = (string) $row['target_id'];
        if ($this->facades !== null && $this->facades->isFacadeEdge((string) $row['kind'], $sourceId, $targetId)) {
            ++$this->facadeEdges;

            return true;
        }
        $source = $this->nodeIndex[$sourceId] ?? $this->numbered($sourceId);
        $target = $source === null ? null : ($this->nodeIndex[$targetId] ?? $this->numbered($targetId));
        if ($source === null || $target === null) {
            $this->nodeLimitHit = true;

            return false;
        }
        $this->adjacency[$source][] = $target;
        $this->reverse[$target][] = $source;
        if ($source === $target) {
            $this->selfLoops[$source] = true;
        }
        $this->edgeIds[] = (string) $row['id'];
        $this->edgeSources[] = $source;
        $this->edgeTargets[] = $target;

        return true;
    }

    /**
     * The graph built, with the reasons the rows stopped coming.
     *
     * A graph cut at the node cap reports `node_limit` alone: it took no row
     * after that one, so whatever later stopped the reader did not cut it.
     *
     * @param list<string> $readReasons why the reader stopped, as {@see AbstractArchitectureQueryService::streamBounded()} says
     * @return CycleGraph
     */
    public function graph(array $readReasons): array
    {
        $kinds = $this->edgeKinds;
        sort($kinds);

        return [
            'node_ids' => $this->nodeIds, 'node_index' => $this->nodeIndex, 'adjacency' => $this->adjacency, 'reverse' => $this->reverse,
            'self_loops' => $this->selfLoops, 'edge_ids' => $this->edgeIds, 'edge_sources' => $this->edgeSources, 'edge_targets' => $this->edgeTargets,
            'truncation_reasons' => $this->nodeLimitHit ? ['node_limit'] : $readReasons,
            'facade_edges' => $this->facadeEdges,
            'deferred_edges' => $this->deferredEdges,
            // What was read, so a second search can tell whether this graph is the one it would read.
            'read' => ['kinds' => $kinds, 'rank' => $this->minimumRank, 'max_nodes' => $this->maxNodes, 'max_edges' => $this->maxEdges, 'facades_left_out' => $this->facades !== null, 'deferred_left_out' => !$this->includeDeferred],
        ];
    }

    /** The number a new node gets, or null when the node cap leaves no room for it. */
    private function numbered(string $id): ?int
    {
        if (count($this->nodeIds) >= $this->maxNodes) {
            return null;
        }
        $number = $this->nodeIndex[$id] = count($this->nodeIds);
        $this->nodeIds[] = $id;
        $this->adjacency[] = [];
        $this->reverse[] = [];

        return $number;
    }
}
