<?php

declare(strict_types=1);

namespace Knossos\Query;

use PDO;

/**
 * For each method of an anonymous PHP class that overrides a member of a
 * supertype outside the project, the class: the stand-in whose reach reaches
 * the method.
 *
 * `new class extends NodeVisitorAbstract { function enterNode(..) }` is
 * declared where it is constructed, and the vendor's code (a traverser)
 * calls `enterNode` through its own type, which leaves no edge to it. The
 * class is reached when the code constructing it is, so its overrides are
 * credited then, as {@see ExternalTraitImpls} credits a Rust type's impl of
 * an external trait. A method the worker did not find overriding anything
 * (`overrides`), an anonymous class with no supertype outside the project,
 * and an override of a project supertype's member, left to
 * {@see SupertypeMethods}, credit nothing. A named class is constructed
 * apart from where it is declared, and is left out.
 */
final class AnonymousVendorOverrides
{
    /**
     * Each vendor override of the project's anonymous PHP classes, with its
     * class: of every such class, or with `$classes` only of those, each
     * read from its own edges.
     *
     * @param list<string>|null $classes the anonymous classes' ids
     * @return array<string, list<string>> method id => class id
     */
    public static function of(PDO $pdo, string $projectId, ?array $classes = null, ?RequestBudget $budget = null): array
    {
        if ($classes === [] || ($budget !== null && $budget->stopReason() !== null)) {
            return [];
        }
        [$index, $seed] = $classes === null ? ['', ''] : [' INDEXED BY edges_project_source_idx', ' AND e.source_id IN (' . implode(', ', array_fill(0, count($classes), '?')) . ')'];
        $statement = $pdo->prepare(
            "SELECT c.id, m.id FROM edges e{$index} JOIN nodes c ON c.id = e.source_id JOIN nodes m ON m.id = e.target_id "
            . "WHERE e.project_id = ? AND c.language = 'php' AND c.kind = 'class' AND c.canonical_name LIKE '{anonymous}@%' AND e.kind = 'contains' "
            . "AND m.kind = 'method' AND json_extract(m.attributes_json, '$.overrides') = 1 AND EXISTS (SELECT 1 FROM edges s JOIN nodes t ON t.id = s.target_id "
            . "WHERE s.project_id = c.project_id AND s.source_id = c.id AND s.kind IN ('extends', 'implements') AND t.origin != 'ast'){$seed}",
        );
        $statement->execute([$projectId, ...$classes ?? []]);
        $found = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$class, $method]) {
            $found[(string) $method] = [(string) $class];
        }
        if ($found === []) {
            return [];
        }

        // A project supertype's member is the contract: reached through it, or not at all.
        $projectOverrides = SupertypeMethods::of($pdo, $projectId, array_keys($found), $budget);
        // An interrupted supertype check cannot prove a vendor override.
        return $budget?->stopReason() === null ? array_diff_key($found, $projectOverrides) : [];
    }
}
