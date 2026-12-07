<?php

declare(strict_types=1);

namespace Knossos\Query;

use PDO;

/**
 * The dead-code marks the dashboard shows beside the candidates: every
 * component a person or the model annotated `intentional` or
 * `false_positive`, with the note that says why, so a candidate a mark took
 * out of the total stays in view instead of vanishing.
 *
 * One row per name, the mark dead-code analysis applies
 * ({@see CandidateGraphFacts::componentAnnotations()}): a person's before the
 * model's, and within one author `false_positive`, then `intentional`, then
 * `confirmed_dead`; a name whose winner is `confirmed_dead` is no mark. A
 * mark whose component the active graph no longer holds is `lost`: it hides
 * nothing now, and its component, renamed or moved, counts again. Lost marks
 * come first, so they are seen; then intentional, then false positives, each
 * by name.
 */
final readonly class DeadCodeMarks
{
    /** The marks listed; `truncated` says when there are more. */
    public const LIMIT = 200;

    public function __construct(private PDO $pdo) {}

    /**
     * `$hidden` is how many candidates each kind hid, from the health
     * query's bounds (`annotated_intentional`, `annotated_false_positives`):
     * a mark on a type hides its members too, so it is not the count of marks.
     *
     * @param array{intentional: int, false_positive: int} $hidden
     * @return array{intentional: int, false_positive: int, lost: int, total: int, items: list<array{name: string, canonical_name: string, kind: string, value: string, author: string, lost: bool, component_kind: string|null, path: string|null, line: int|null}>, truncated: bool}
     */
    public function of(string $projectId, array $hidden): array
    {
        $statement = $this->pdo->prepare(
            'SELECT a.canonical_name, a.kind, a.value, a.author, n.display_name, n.kind AS node_kind, f.relative_path, n.start_line, ' .
            '(n.id IS NULL) AS lost ' .
            'FROM (SELECT canonical_name, kind, value, author, ROW_NUMBER() OVER (PARTITION BY canonical_name ' .
            "ORDER BY CASE author WHEN 'user' THEN 0 ELSE 1 END, CASE kind WHEN 'false_positive' THEN 0 WHEN 'intentional' THEN 1 ELSE 2 END) AS nth " .
            "FROM annotations WHERE project_id = :project AND kind IN ('intentional', 'false_positive', 'confirmed_dead')) a " .
            // The component's first node by id, for one place to open.
            'LEFT JOIN nodes n ON n.id = (SELECT MIN(m.id) FROM nodes m WHERE m.project_id = :node_project AND m.canonical_name = a.canonical_name) ' .
            'LEFT JOIN files f ON f.id = n.file_id ' .
            "WHERE a.nth = 1 AND a.kind <> 'confirmed_dead' ORDER BY lost DESC, CASE a.kind WHEN 'intentional' THEN 0 ELSE 1 END, a.canonical_name",
        );
        $statement->execute(['project' => $projectId, 'node_project' => $projectId]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $lost = count(array_filter($rows, static fn(array $row): bool => (bool) $row['lost']));
        $total = count($rows);
        [$rows, $truncated] = Page::cut($rows, self::LIMIT);

        return [
            'intentional' => $hidden['intentional'],
            'false_positive' => $hidden['false_positive'],
            'lost' => $lost,
            'total' => $total,
            'items' => array_map(static fn(array $row): array => [
                'name' => $row['display_name'] !== null ? (string) $row['display_name'] : self::shortName((string) $row['canonical_name']),
                'canonical_name' => (string) $row['canonical_name'],
                'kind' => (string) $row['kind'],
                'value' => (string) $row['value'],
                'author' => (string) $row['author'],
                'lost' => (bool) $row['lost'],
                'component_kind' => $row['node_kind'] === null ? null : (string) $row['node_kind'],
                'path' => $row['relative_path'] === null ? null : (string) $row['relative_path'],
                'line' => $row['start_line'] === null ? null : (int) $row['start_line'],
            ], $rows),
            'truncated' => $truncated,
        ];
    }

    /** The empty answer, for a project with no active scan. */
    public static function none(): array
    {
        return ['intentional' => 0, 'false_positive' => 0, 'lost' => 0, 'total' => 0, 'items' => [], 'truncated' => false];
    }

    /** The last segment of a name the graph no longer holds, as its display name would have been. */
    private static function shortName(string $canonical): string
    {
        $parts = preg_split('/::|\\\\|[#\/.]/', $canonical) ?: [$canonical];

        return (string) end($parts);
    }
}
