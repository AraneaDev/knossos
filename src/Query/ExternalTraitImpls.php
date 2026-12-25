<?php

declare(strict_types=1);

namespace Knossos\Query;

use PDO;

/**
 * For each method in a project type's impl of a trait that is no project
 * node (`impl syn::visit::Visit<'_> for Calls`, the trait a dependency's or
 * unresolved), the type and its inherent methods: the stand-ins whose reach
 * reaches the impl. The trait's default methods, which the graph cannot see,
 * dispatch to the impl's overrides, so `visitor.visit_expr(e)` leaves no edge
 * to the `visit_expr_call` it runs. A type nothing reaches credits none of
 * its impls. {@see UntestedQueryService} reads it forward from the tests,
 * {@see TestReachSearch} backward from a change.
 *
 * Read from the type's `contains` edges to its methods, the `impl_trait`
 * attribute each trait impl's method carries (the trait as written), and
 * the type's `implements` edges to project traits: an impl whose trait
 * is named like one of those is a project trait's, left to
 * {@see SupertypeMethods}. No method carrying `impl_trait`, as in a
 * project with no Rust, reads nothing more. Read once per project for the
 * life of an instance: a search that runs many walks reads it once.
 */
final class ExternalTraitImpls
{
    /** @var array<string, array<string, list<string>>> project id => {@see self::of()} */
    private array $read = [];

    public function __construct(private readonly PDO $pdo) {}

    /**
     * Each external-trait impl method of the project, with the type that
     * holds it and that type's inherent methods: the stand-ins whose reach
     * credits the method. Read on first ask and kept for the instance.
     *
     * @return array<string, list<string>> method id => type id and inherent method ids
     */
    public function of(string $projectId, ?RequestBudget $budget = null): array
    {
        if (isset($this->read[$projectId])) {
            return $this->read[$projectId];
        }
        $result = $this->read($projectId, $budget);
        if ($budget?->stopReason() === null) {
            $this->read[$projectId] = $result;
        }
        return $result;
    }

    /**
     * Read the impls from the graph: the methods carrying `impl_trait`, less
     * those whose trait the type implements as a project trait.
     *
     * @return array<string, list<string>> method id => type id and inherent method ids
     */
    private function read(string $projectId, ?RequestBudget $budget): array
    {
        $pdo = $this->pdo;
        if ($budget !== null && $budget->stopReason() !== null) {
            return [];
        }
        $statement = $pdo->prepare(
            "SELECT EXISTS (SELECT 1 FROM nodes WHERE project_id = :project AND kind = 'method' AND json_extract(attributes_json, '$.impl_trait') IS NOT NULL)",
        );
        $statement->execute(['project' => $projectId]);
        if ((int) $statement->fetchColumn() === 0) {
            return [];
        }
        if ($budget !== null && $budget->stopReason() !== null) {
            return [];
        }
        $statement = $pdo->prepare(
            "SELECT e.source_id, m.id, json_extract(m.attributes_json, '$.impl_trait') FROM edges e JOIN nodes c ON c.id = e.source_id JOIN nodes m ON m.id = e.target_id "
            . "WHERE e.project_id = :project AND e.kind = 'contains' AND m.kind = 'method' AND c.kind IN ('class', 'enum')",
        );
        $statement->execute(['project' => $projectId]);
        $inherent = [];
        $impls = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$type, $method, $trait]) {
            if ($trait === null) {
                $inherent[(string) $type][] = (string) $method;
            } else {
                $impls[(string) $method] = [(string) $type, self::traitName((string) $trait)];
            }
        }
        if ($impls === []) {
            return [];
        }
        if ($budget !== null && $budget->stopReason() !== null) {
            return [];
        }
        $statement = $pdo->prepare(
            "SELECT e.source_id, t.canonical_name FROM edges e JOIN nodes t ON t.id = e.target_id WHERE e.project_id = :project AND e.kind = 'implements' AND t.origin = 'ast'",
        );
        $statement->execute(['project' => $projectId]);
        $projectTraits = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$type, $trait]) {
            $projectTraits[(string) $type][self::traitName((string) $trait)] = true;
        }
        $found = [];
        foreach ($impls as $method => [$type, $trait]) {
            if (!isset($projectTraits[$type][$trait])) {
                $found[(string) $method] = [$type, ...($inherent[$type] ?? [])];
            }
        }

        return $found;
    }

    /** A trait's last path segment without its arguments: `syn::visit::Visit<'_>` is `Visit`. */
    private static function traitName(string $path): string
    {
        $path = (string) preg_replace('/<.*$/s', '', $path);
        $at = strrpos($path, '::');

        return trim($at === false ? $path : substr($path, $at + 2));
    }
}
