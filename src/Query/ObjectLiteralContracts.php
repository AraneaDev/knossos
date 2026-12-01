<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Store\ChunkedInQuery;
use PDO;

/**
 * For each method of an object literal that is a declared type's value, the
 * stand-in whose reach reaches the method: the declared interface's member of
 * that name, or for a type alias, the code that builds the literal.
 *
 * A TypeScript literal returned from a function that declares its return
 * type, or passed at a parameter that declares its type, is called through
 * that type (`client.input(chunk)` on a `Client`), which leaves no edge to
 * the literal's `input`. The worker marks such a literal's `implements` edge
 * to a project interface or type alias with `declared_as` and the `members`
 * of the type its methods fulfil.
 *
 * An interface's members are nodes, and a call through the interface has an
 * edge to the member, so the literal's method is reached through that member,
 * as {@see SupertypeMethods} reaches a class's implementation: a member nobody
 * calls credits nothing. A type alias's members (`type Client = { input(): void }`)
 * are no nodes, and a call through one leaves no edge at all, so there the
 * method is credited when the node that `contains` the literal, the function
 * returning it or the code passing it, is reached: building the literal hands
 * it out, and that is the last thing the graph sees. A method the
 * type does not declare, a literal no declared type meets and one whose type
 * is outside the project credit nothing. {@see UntestedQueryService} reads
 * it forward from the tests, {@see TestReachSearch} backward from a change.
 */
final class ObjectLiteralContracts
{
    /**
     * Each method of a literal of a declared project type, with its
     * stand-ins: of every literal of the project, or with `$objects` only of
     * those literals, each read from its own edges.
     *
     * @param list<string>|null $objects the literals' `object` node ids
     * @return array<string, list<string>> method id => stand-in ids
     */
    public static function of(PDO $pdo, string $projectId, ?array $objects = null): array
    {
        if ($objects === []) {
            return [];
        }
        // Seeded, each literal's edges are sought from it; whole, the project's `implements` edges are read.
        [$index, $seed] = $objects === null ? ['', ''] : [' INDEXED BY edges_project_source_idx', ' AND e.source_id IN (' . implode(', ', array_fill(0, count($objects), '?')) . ')'];
        $statement = $pdo->prepare(
            "SELECT h.source_id, m.id, m.display_name, e.attributes_json, t.kind, t.id FROM edges e{$index} JOIN nodes o ON o.id = e.source_id JOIN nodes t ON t.id = e.target_id "
            . "JOIN edges c ON c.project_id = e.project_id AND c.source_id = o.id AND c.kind = 'contains' JOIN nodes m ON m.id = c.target_id "
            . "JOIN edges h ON h.project_id = e.project_id AND h.target_id = o.id AND h.kind = 'contains' "
            . "WHERE e.project_id = ? AND e.kind = 'implements' AND o.kind = 'object' AND m.kind = 'method' AND t.origin = 'ast' "
            . "AND t.kind IN ('interface', 'type_alias') AND json_extract(e.attributes_json, '$.declared_as') IN ('return', 'parameter'){$seed}",
        );
        $statement->execute([$projectId, ...$objects ?? []]);
        $rows = $statement->fetchAll(PDO::FETCH_NUM);
        $interfaceMembers = self::interfaceMembers($pdo, $projectId, array_values(array_unique(array_map(
            static fn(array $row): string => (string) $row[5],
            array_filter($rows, static fn(array $row): bool => $row[4] === 'interface'),
        ))));
        $found = [];
        foreach ($rows as [$holder, $method, $name, $attributes, $kind, $type]) {
            $decoded = json_decode((string) $attributes, true);
            $members = is_array($decoded) && is_array($decoded['members'] ?? null) ? $decoded['members'] : [];
            if (!in_array((string) $name, $members, true)) {
                continue;
            }
            $stands = $kind === 'interface' ? $interfaceMembers[(string) $type][(string) $name] ?? [] : [(string) $holder];
            $found[(string) $method] = array_values(array_unique([...$found[(string) $method] ?? [], ...$stands]));
        }

        return array_filter($found, static fn(array $stands): bool => $stands !== []);
    }

    /**
     * The members some project interfaces declare, by interface and name.
     *
     * @param list<string> $interfaces
     * @return array<string, array<string, list<string>>> interface id => name => member ids
     */
    private static function interfaceMembers(PDO $pdo, string $projectId, array $interfaces): array
    {
        if ($interfaces === []) {
            return [];
        }
        $sql = 'SELECT e.source_id, m.id, m.display_name FROM edges e INDEXED BY edges_project_source_idx JOIN nodes m ON m.id = e.target_id '
            . "WHERE e.project_id = ? AND e.kind = 'contains' AND e.source_id IN (%s)";
        $members = [];
        foreach (ChunkedInQuery::rows($pdo, $sql, $interfaces, [$projectId], mode: PDO::FETCH_NUM) as [$interface, $member, $name]) {
            $members[(string) $interface][(string) $name][] = (string) $member;
        }

        return $members;
    }
}
