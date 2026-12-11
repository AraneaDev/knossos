<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Configuration\ProjectConfigurationLoader;
use PDO;
use Throwable;

/**
 * The time budget a walk tool runs with when the caller names none: one
 * second plus a millisecond per 50 edges, clamped to 1-5 seconds (for a walk
 * over the whole graph, per 25 edges up to 20 seconds, below).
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
 * The two walks that read the whole graph, dependency_cycles and
 * check_architecture ({@see self::MAX_MS} is their maximum), scale at a
 * millisecond per 25 edges up to 20 s. Warm, they read that 216k-edge graph in
 * 0.3 s; on a cold page cache reading its edges off disk took about 4 s alone,
 * so 5 s ran out before the search began. The larger default costs a warm
 * walk nothing, since the budget is a bound and not a wait.
 *
 * The edges are counted from the covering index on `(project_id, kind)`,
 * stopping at the count that already reaches the ceiling, so the count
 * costs at most about 15 ms for the 5 s ceiling (12 ms for 156k edges).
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

    /** The most the scaled default gives a walk over the whole graph. */
    public const WALK_CEILING_MS = 20_000;

    /** Edges per extra millisecond of a walk over the whole graph. */
    public const WALK_EDGES_PER_MS = 25;

    public function __construct(private PDO $pdo) {}

    /** The budget for a graph of `$edges` edges, for a walk over the whole graph when `$wholeGraph`. */
    public static function forEdges(int $edges, bool $wholeGraph = false): int
    {
        [$ceiling, $perMs] = self::scale($wholeGraph);

        return max(self::FLOOR_MS, min($ceiling, self::FLOOR_MS + intdiv($edges, $perMs)));
    }

    /** How a tool whose `timeout_ms` goes up to `$maximum` fills it in when the caller leaves it out. */
    public static function describe(int $maximum): string
    {
        [$ceiling, $perMs] = self::scale($maximum === self::MAX_MS);

        return sprintf('Omitted: the project\'s limits.walk_timeout_ms (at most %d here), else scales with the graph, 1000 ms plus 1 per %d edges, at most %d.', $maximum, $perMs, $ceiling);
    }

    /**
     * The ceiling and the edges per millisecond of the scaled default.
     *
     * @return array{int, int}
     */
    private static function scale(bool $wholeGraph): array
    {
        return $wholeGraph ? [self::WALK_CEILING_MS, self::WALK_EDGES_PER_MS] : [self::CEILING_MS, self::EDGES_PER_MS];
    }

    /**
     * The budget for the project's graph: the project's `limits.walk_timeout_ms`
     * when `$root` is given and its knossos.json sets one, read now rather than
     * from the last scan because the key changes no scan output; else scaled to
     * the graph. A configuration that cannot be read gets the scaled budget; the
     * next scan reports that fault itself. A project that does not exist gets
     * the floor, so the tool itself reports it as unknown. `$wholeGraph` scales
     * for a walk over the whole graph ({@see self::forEdges()}).
     */
    public function timeoutMs(string $projectId, ?string $root = null, bool $wholeGraph = false): int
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
        [$ceiling, $perMs] = self::scale($wholeGraph);
        $count->bindValue(2, ($ceiling - self::FLOOR_MS) * $perMs, PDO::PARAM_INT);
        $count->execute();

        return self::forEdges((int) $count->fetchColumn(), $wholeGraph);
    }
}
