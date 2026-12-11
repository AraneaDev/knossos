<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Scanner\Protocol\ConfidenceRank;
use Knossos\Store\EnrichedFacts;
use PDO;

/**
 * The summary of a graph walk that stopped before it read every edge.
 *
 * dependency_cycles and check_architecture ran out of time after about 62k of
 * a 216k-edge graph and answered "Found 0 dependency cycle components." and
 * "Found 0 declared architecture policy violations.", naming the cut only in
 * the sentence after. A reader or a hook that takes the leading count took the
 * graph as clean. Such a summary now leads with what was not checked:
 * "Incomplete: checked 62,104 of 216,000 edges before time_limit; no cycle
 * found in that part." A walk that read everything keeps its own sentence.
 */
final class IncompleteWalk
{
    /** The truncation reasons that stop a walk before it has read every edge, with what to raise. */
    private const RAISE = [
        'time_limit' => 'timeout_ms, or limits.walk_timeout_ms in knossos.json,',
        'edge_limit' => 'max_edges',
        'node_limit' => 'max_nodes',
    ];

    private function __construct() {}

    /**
     * Those of `$reasons` that stopped the walk early, in their order; empty
     * when it read every edge (a cut listing, `result_limit`, is not one).
     *
     * @param list<string> $reasons
     * @return list<string>
     */
    public static function stoppedBy(array $reasons): array
    {
        return array_values(array_filter($reasons, static fn(string $reason): bool => isset(self::RAISE[$reason])));
    }

    /**
     * How many of the project's edges a walk over `$kinds`, at least
     * `$minimumRank` sure, would read: what the edges it examined are out of.
     * Native edges only, as every walk reads them. Counted only once a walk
     * has stopped early, so a complete answer pays nothing for it.
     *
     * @param list<string> $kinds
     */
    public static function edgeTotal(PDO $pdo, string $projectId, array $kinds, int $minimumRank): int
    {
        if ($kinds === []) {
            return 0;
        }
        $statement = $pdo->prepare(
            'SELECT COUNT(*) FROM edges e WHERE e.project_id = ? AND ' . EnrichedFacts::excludeSql('e') . ' '
            . sprintf('AND e.kind IN (%s) ', implode(',', array_fill(0, count($kinds), '?')))
            . 'AND ' . ConfidenceRank::atLeast('e.confidence'),
        );
        $statement->execute([$projectId, ...$kinds, $minimumRank]);

        return (int) $statement->fetchColumn();
    }

    /**
     * The summary: that the walk is incomplete, how far it got, what it found
     * in that part, and what to raise to check the rest.
     *
     * @param list<string> $stopped what stopped it, from {@see self::stoppedBy()}
     * @param int|null $total the edges the whole walk would read; null when unknown (a narrowed walk)
     * @param string $found what was found in the part checked, as a clause: "no dependency cycle found"
     */
    public static function summary(array $stopped, int $examined, ?int $total, string $found): string
    {
        $raise = array_map(static fn(string $reason): string => self::RAISE[$reason], $stopped);

        return sprintf(
            'Incomplete: checked %s%s edges before %s; %s in that part. Raise %s to check the rest.',
            number_format($examined),
            $total === null ? '' : ' of ' . number_format(max($total, $examined)),
            implode(', ', $stopped),
            $found,
            implode(' and ', $raise),
        );
    }
}
