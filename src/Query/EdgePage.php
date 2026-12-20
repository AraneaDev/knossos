<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use Knossos\Scanner\Protocol\ConfidenceRank;
use Knossos\Store\EdgeQueries;
use Knossos\Store\NodeQueries;
use PDO;

/**
 * One node's edges of the given kinds, strongest first, capped per node.
 *
 * The walks that read a node's edges one node at a time (flow forward,
 * impact backward) read them the same way: the edge row with its file and
 * both endpoint names, at or above a confidence rank, at most
 * {@see self::LIMIT} of them. A node with more had some dropped, and the
 * walk is told so through its truncation rather than claiming completeness.
 */
final class EdgePage
{
    /** Keep the source proof with the page even when its read exhausts the deadline. */
    private const SOURCE_COLUMNS = 'source.kind AS source_kind, source.canonical_name AS source_canonical_name, source.confidence AS source_confidence, '
        . NodeQueries::SOURCE_PATH . ' AS source_path, EXISTS (SELECT 1 FROM classifications c INDEXED BY classifications_project_node_idx '
        . "WHERE c.project_id = e.project_id AND c.node_id = e.source_id AND c.role = '" . ReportableComponent::TEST_ROLE . "') AS source_test, ";

    /** The most edges read for one node; the query reads one more to tell a full page from a cut one. */
    public const LIMIT = 500;

    /** The rows {@see self::fetchAll()} reads at once. */
    public const PAGE = 500;

    /** The reason a node's page recorded when it held more than {@see self::LIMIT} edges. */
    public const TRUNCATION_REASON = 'per_node_edge_limit';

    /**
     * The page of edges out of (Outgoing) or into (Incoming) `$nodeId`.
     *
     * An outgoing page also carries the target's row (`target_kind`,
     * `target_canonical_name`, `target_display_name`, `target_confidence`),
     * which is the node a forward walk moves to next.
     *
     * @param list<string> $kinds
     * @param bool $withMembers incoming only: also the edges into what `$nodeId` contains
     * @return list<array<string, mixed>>
     */
    public static function fetch(PDO $pdo, string $projectId, Direction $direction, string $nodeId, array $kinds, int $minRank, Truncation $truncation, bool $withMembers = false, ?RequestBudget $budget = null): array
    {
        $allowance = $budget?->allowance('edges') ?? PHP_INT_MAX;
        $columns = 'e.*, ' . ($direction === Direction::Incoming ? self::SOURCE_COLUMNS : '') . EdgeEvidencePath::sql() . ' AS relative_path, source.display_name AS source_name, target.display_name AS target_name';
        if ($direction === Direction::Outgoing) {
            $columns .= ', target.kind AS target_kind, target.canonical_name AS target_canonical_name, '
                . 'target.display_name AS target_display_name, target.confidence AS target_confidence';
            $anchor = 'e.source_id = ? ';
        } else {
            // The node and its members as one list of targets, each sought: an
            // OR of the two, or a list read per row, made SQLite read every
            // edge of the project and look its target up, 4 s for a class.
            $anchor = $withMembers
                ? "e.target_id IN (SELECT ? UNION ALL SELECT target_id FROM edges WHERE project_id = ? AND kind = 'contains' AND source_id = ?) "
                : 'e.target_id = ? ';
        }
        $statement = $pdo->prepare(
            'SELECT ' . $columns . ' ' .
            'FROM edges e JOIN nodes source ON source.id = e.source_id JOIN nodes target ON target.id = e.target_id ' .
            'LEFT JOIN files f ON f.id = e.file_id WHERE e.project_id = ? AND ' . $anchor .
            'AND ' . EdgeQueries::kindIn('e.kind', $kinds) . ' ' .
            'AND ' . ConfidenceRank::atLeast('e.confidence') . ' ' .
            'ORDER BY ' . ConfidenceRank::of('e.confidence') . ' DESC, e.kind, e.id LIMIT ' . min(self::LIMIT + 1, $allowance),
        );
        $anchorValues = $direction === Direction::Incoming && $withMembers ? [$nodeId, $projectId, $nodeId] : [$nodeId];
        $statement->execute([$projectId, ...$anchorValues, ...$kinds, $minRank]);
        $rows = $statement->fetchAll();
        self::charge($budget, count($rows), $truncation);
        [$rows, $cut] = Page::cut($rows, self::LIMIT);
        if ($cut) {
            $truncation->add(self::TRUNCATION_REASON);
        }

        return $rows;
    }

    /**
     * Every edge into `$nodeId` (and, `$withMembers`, into what it contains)
     * of the given kinds, in {@see self::fetch()}'s order, within the remaining edge allowance: read
     * {@see self::PAGE} at a time by rowid on `edges_target_idx`, a keyset
     * that seeks each page, until there are no more or `$expired` says the
     * deadline has passed. Then `time_limit` is recorded and the edges read so
     * far are returned, as with a cut at the shared edge limit.
     *
     * @param list<string> $kinds
     * @param Closure(): bool $expired
     * @return list<array<string, mixed>>
     */
    public static function fetchAll(PDO $pdo, string $projectId, string $nodeId, array $kinds, int $minRank, Closure $expired, Truncation $truncation, bool $withMembers = false, ?RequestBudget $budget = null): array
    {
        $allowance = $budget?->allowance('edges') ?? PHP_INT_MAX;
        $targets = [$nodeId];
        if ($withMembers) {
            // Unordered: the rows are sorted once all are read.
            $members = $pdo->prepare(
                "SELECT target_id FROM edges INDEXED BY edges_project_source_idx WHERE project_id = ? AND source_id = ? AND kind = 'contains'",
            );
            $members->execute([$projectId, $nodeId]);
            // Once each, as fetch()'s IN reads them: two `contains` edges to one member would read its edges twice.
            $targets = array_values(array_unique([...$targets, ...array_map('strval', $members->fetchAll(PDO::FETCH_COLUMN))]));
        }
        $statement = $pdo->prepare(
            'SELECT e.rowid AS page_key, e.*, ' . self::SOURCE_COLUMNS . EdgeEvidencePath::sql() . ' AS relative_path, source.display_name AS source_name, target.display_name AS target_name ' .
            'FROM edges e INDEXED BY edges_target_idx JOIN nodes source ON source.id = e.source_id JOIN nodes target ON target.id = e.target_id ' .
            'LEFT JOIN files f ON f.id = e.file_id WHERE e.target_id = ? AND e.rowid > ? AND e.project_id = ? ' .
            'AND ' . EdgeQueries::kindIn('e.kind', $kinds) . ' AND ' . ConfidenceRank::atLeast('e.confidence') . ' ' .
            'ORDER BY e.rowid LIMIT ?',
        );
        $rows = [];
        foreach ($targets as $target) {
            $after = 0;
            do {
                if (($rows !== [] || $withMembers) && $expired()) {
                    $truncation->add('time_limit');
                    break 2;
                }
                $statement->execute([$target, $after, $projectId, ...$kinds, $minRank, min(self::PAGE, $allowance - count($rows))]);
                $page = $statement->fetchAll();
                foreach ($page as $row) {
                    $after = (int) $row['page_key'];
                    unset($row['page_key']);
                    $rows[] = $row;
                }
                if (count($rows) >= $allowance) {
                    break 2;
                }
            } while (count($page) === self::PAGE);
        }
        self::charge($budget, count($rows), $truncation);
        // fetch()'s order: strongest first, then kind, then id.
        usort($rows, static fn(array $a, array $b): int => (ConfidenceRank::rank((string) $b['confidence']) <=> ConfidenceRank::rank((string) $a['confidence']))
            ?: strcmp((string) $a['kind'], (string) $b['kind'])
            ?: strcmp((string) $a['id'], (string) $b['id']));

        return $rows;
    }

    /** Debit all fetched rows, including the overflow proof and rows later filtered by a hook. */
    private static function charge(?RequestBudget $budget, int $count, Truncation $truncation): void
    {
        if ($budget === null) {
            return;
        }
        $budget->charge('edges', $count);
        if ($budget->allowance('edges') === 0) {
            $truncation->add('edge_limit');
        }
    }
}
