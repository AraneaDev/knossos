<?php

declare(strict_types=1);

namespace Knossos\Query;

use PDO;

/**
 * The time budget a walk tool runs with when the caller names none: one
 * second plus a millisecond per 50 edges, clamped to 1-5 seconds.
 *
 * A flat second fitted small graphs but truncated check_architecture and
 * architecture_health on graphs of this repository's size (about 156k edges),
 * where the walk needs more than a second however lean it is. Scaling gives
 * such a graph about 4 s and a small one the old second; 5 s stays the worst
 * case an MCP caller waits for on any graph. An explicit `timeout_ms` is
 * never replaced.
 *
 * The edges are counted from the covering index on `(project_id, kind)`,
 * stopping at the count that already reaches the 5 s ceiling, so the count
 * costs at most about 15 ms however large the graph (12 ms for 156k edges).
 */
final readonly class GraphSizedBudget
{
    /** The budget of a graph with at most 50 edges: the flat default this replaces. */
    public const FLOOR_MS = 1000;

    /** The budget of any graph of 200,000 edges or more: the tools' advertised maximum. */
    public const CEILING_MS = 5000;

    /** Edges per extra millisecond. */
    public const EDGES_PER_MS = 50;

    public function __construct(private PDO $pdo) {}

    /** The budget for a graph of `$edges` edges. */
    public static function forEdges(int $edges): int
    {
        return max(self::FLOOR_MS, min(self::CEILING_MS, self::FLOOR_MS + intdiv($edges, self::EDGES_PER_MS)));
    }

    /**
     * The budget for the project's graph. A project that does not exist gets
     * the floor, so the tool itself reports it as unknown.
     */
    public function timeoutMs(string $projectId): int
    {
        $count = $this->pdo->prepare(
            'SELECT COUNT(*) FROM (SELECT 1 FROM edges INDEXED BY edges_project_kind_idx WHERE project_id = ? LIMIT ?)',
        );
        $count->bindValue(1, $projectId);
        $count->bindValue(2, (self::CEILING_MS - self::FLOOR_MS) * self::EDGES_PER_MS, PDO::PARAM_INT);
        $count->execute();

        return self::forEdges((int) $count->fetchColumn());
    }
}
