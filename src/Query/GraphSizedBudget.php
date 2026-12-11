<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Configuration\ProjectConfigurationLoader;
use PDO;
use Throwable;

/**
 * The time budget a walk tool runs with when the caller names none: one
 * second plus a millisecond per 50 edges, clamped to 1-5 seconds.
 *
 * A flat second fitted small graphs but truncated check_architecture and
 * architecture_health on graphs of this repository's size (about 156k edges),
 * where the walk needs more than a second however lean it is. Scaling gives
 * such a graph about 4 s and a small one the old second; 5 s stays the worst
 * case an MCP caller waits for on any graph unless it asks for more. An
 * explicit `timeout_ms` is never replaced.
 *
 * 5 s stopped dependency_cycles and check_architecture about a third of the
 * way through a 216k-edge graph, so a project can set its own budget,
 * `limits.walk_timeout_ms` in knossos.json, which replaces the scaled one, and
 * a caller can pass up to {@see self::MAX_MS}.
 *
 * The edges are counted from the covering index on `(project_id, kind)`,
 * stopping at the count that already reaches the 5 s ceiling, so the count
 * costs at most about 15 ms however large the graph (12 ms for 156k edges).
 */
final readonly class GraphSizedBudget
{
    /** The budget of a graph with at most 50 edges: the flat default this replaces. */
    public const FLOOR_MS = 1000;

    /** The budget of any graph of 200,000 edges or more: the most the scaled default gives. */
    public const CEILING_MS = 5000;

    /** The most a caller's `timeout_ms` or a project's `limits.walk_timeout_ms` may ask for. */
    public const MAX_MS = 60_000;

    /** Edges per extra millisecond. */
    public const EDGES_PER_MS = 50;

    public function __construct(private PDO $pdo) {}

    /** The budget for a graph of `$edges` edges. */
    public static function forEdges(int $edges): int
    {
        return max(self::FLOOR_MS, min(self::CEILING_MS, self::FLOOR_MS + intdiv($edges, self::EDGES_PER_MS)));
    }

    /**
     * The budget for the project's graph: the project's `limits.walk_timeout_ms`
     * when `$root` is given and its knossos.json sets one, read now rather than
     * from the last scan because the key changes no scan output; else scaled to
     * the graph. A configuration that cannot be read gets the scaled budget; the
     * next scan reports that fault itself. A project that does not exist gets
     * the floor, so the tool itself reports it as unknown.
     */
    public function timeoutMs(string $projectId, ?string $root = null): int
    {
        if ($root !== null) {
            try {
                $configured = ProjectConfigurationLoader::load($root, [$root])->walkTimeoutMs;
                if ($configured !== null) {
                    return $configured;
                }
            } catch (Throwable) {
                // Falls through to the scaled budget.
            }
        }
        $count = $this->pdo->prepare(
            'SELECT COUNT(*) FROM (SELECT 1 FROM edges INDEXED BY edges_project_kind_idx WHERE project_id = ? LIMIT ?)',
        );
        $count->bindValue(1, $projectId);
        $count->bindValue(2, (self::CEILING_MS - self::FLOOR_MS) * self::EDGES_PER_MS, PDO::PARAM_INT);
        $count->execute();

        return self::forEdges((int) $count->fetchColumn());
    }
}
