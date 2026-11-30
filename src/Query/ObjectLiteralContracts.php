<?php

declare(strict_types=1);

namespace Knossos\Query;

use PDO;

/**
 * For each method of an object literal that is a declared type's value, the
 * code that builds the literal: the stand-in whose reach reaches the method.
 *
 * A TypeScript literal returned from a function that declares its return
 * type, or passed at a parameter that declares its type, is called through
 * that type (`client.input(chunk)` on a `Client`), which leaves no edge to
 * the literal's `input`. The worker marks such a literal's `implements` edge
 * to a project interface or type alias with `declared_as` and the `members`
 * of the type its methods fulfil. Each such method is credited when the
 * node that `contains` the literal, the function returning it or the code
 * passing it, is reached: building the literal hands it out. A method the
 * type does not declare, a literal no declared type meets and one whose type
 * is outside the project credit nothing. {@see UntestedQueryService} reads
 * it forward from the tests, {@see TestReachSearch} backward from a change.
 */
final class ObjectLiteralContracts
{
    /**
     * Each method of a literal of a declared project type, with the nodes
     * that build the literal.
     *
     * @return array<string, list<string>> method id => holder ids
     */
    public static function of(PDO $pdo, string $projectId): array
    {
        $statement = $pdo->prepare(
            'SELECT h.source_id, m.id, m.display_name, e.attributes_json FROM edges e JOIN nodes o ON o.id = e.source_id JOIN nodes t ON t.id = e.target_id '
            . "JOIN edges c ON c.project_id = e.project_id AND c.source_id = o.id AND c.kind = 'contains' JOIN nodes m ON m.id = c.target_id "
            . "JOIN edges h ON h.project_id = e.project_id AND h.target_id = o.id AND h.kind = 'contains' "
            . "WHERE e.project_id = :project AND e.kind = 'implements' AND o.kind = 'object' AND m.kind = 'method' AND t.origin = 'ast' "
            . "AND t.kind IN ('interface', 'type_alias') AND json_extract(e.attributes_json, '$.declared_as') IN ('return', 'parameter')",
        );
        $statement->execute(['project' => $projectId]);
        $found = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$holder, $method, $name, $attributes]) {
            $decoded = json_decode((string) $attributes, true);
            $members = is_array($decoded) && is_array($decoded['members'] ?? null) ? $decoded['members'] : [];
            if (in_array((string) $name, $members, true) && !in_array((string) $holder, $found[(string) $method] ?? [], true)) {
                $found[(string) $method][] = (string) $holder;
            }
        }

        return $found;
    }
}
