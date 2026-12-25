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
 * to a project interface or type alias, or to a type from outside the
 * project (`ProxyHandler`), with `declared_as` and the `members` of the type
 * its methods fulfil; a literal an inline type literal meets carries the two
 * on its own node.
 *
 * An interface's members are nodes, and a call through the interface has an
 * edge to the member, so the literal's method is reached through that member,
 * as {@see SupertypeMethods} reaches a class's implementation: a member nobody
 * calls credits nothing. A type alias's members (`type Client = { input(): void }`)
 * are no nodes, and a call through one leaves no edge at all, so there the
 * method is credited when the node that `contains` the literal, the function
 * returning it or the code passing it, is reached: building the literal hands
 * it out, and that is the last thing the graph sees. So is a method of a
 * type from outside the project or an inline type literal, which the
 * library, the host or the project calls with no edge either. A method the
 * type does not declare and a literal no declared type meets credit nothing. {@see UntestedQueryService} reads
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
    public static function of(PDO $pdo, string $projectId, ?array $objects = null, ?RequestBudget $budget = null): array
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
            . "WHERE e.project_id = ? AND e.kind = 'implements' AND o.kind = 'object' AND m.kind = 'method' "
            . "AND (t.kind IN ('interface', 'type_alias') AND t.origin = 'ast' OR t.kind = 'external_class') "
            . "AND json_extract(e.attributes_json, '$.declared_as') IN ('return', 'parameter'){$seed}",
        );
        $statement->execute([$projectId, ...$objects ?? []]);
        $rows = [...$statement->fetchAll(PDO::FETCH_NUM), ...($budget?->stopReason() === null ? self::inlineTyped($pdo, $projectId, $objects) : [])];
        $interfaceMembers = self::interfaceMembers($pdo, $projectId, array_values(array_unique(array_map(
            static fn(array $row): string => (string) $row[5],
            array_filter($rows, static fn(array $row): bool => $row[4] === 'interface'),
        ))), $budget);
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
     * The same rows for the literals an inline type literal meets, read from
     * the literal's own node, which carries `declared_as` and `members`:
     * those credit through the holder, as a type alias's do.
     *
     * @param list<string>|null $objects
     * @return list<array{0: mixed, 1: mixed, 2: mixed, 3: mixed, 4: string, 5: string}>
     */
    private static function inlineTyped(PDO $pdo, string $projectId, ?array $objects): array
    {
        // Seeded, each literal is sought by its id (`+o.kind` keeps the kind index out); whole, the project's literals are read.
        [$kind, $seed] = $objects === null ? ['o.kind', ''] : ['+o.kind', ' AND o.id IN (' . implode(', ', array_fill(0, count($objects), '?')) . ')'];
        $statement = $pdo->prepare(
            'SELECT h.source_id, m.id, m.display_name, o.attributes_json FROM nodes o '
            . "JOIN edges c ON c.project_id = o.project_id AND c.source_id = o.id AND c.kind = 'contains' JOIN nodes m ON m.id = c.target_id "
            . "JOIN edges h ON h.project_id = o.project_id AND h.target_id = o.id AND h.kind = 'contains' "
            . "WHERE o.project_id = ? AND {$kind} = 'object' AND m.kind = 'method' AND json_extract(o.attributes_json, '$.declared_as') IN ('return', 'parameter'){$seed}",
        );
        $statement->execute([$projectId, ...$objects ?? []]);

        return array_map(static fn(array $row): array => [...$row, 'inline', ''], $statement->fetchAll(PDO::FETCH_NUM));
    }

    /**
     * The members some project interfaces declare or inherit, by interface
     * and name: those of the interfaces they `extend`, followed transitively.
     *
     * @param list<string> $interfaces
     * @return array<string, array<string, list<string>>> interface id => name => member ids
     */
    private static function interfaceMembers(PDO $pdo, string $projectId, array $interfaces, ?RequestBudget $budget = null): array
    {
        if ($interfaces === []) {
            return [];
        }
        // An `extends` edge is followed to whatever it names, an interface that
        // extends a class included: that class's members are inherited too, so
        // crediting them is deliberate. `seen` and `found` end any cycle.
        $sources = "SELECT e.source_id, e.target_id, e.kind FROM edges e INDEXED BY edges_project_source_idx WHERE e.project_id = ? AND e.kind IN ('contains', 'extends') AND e.source_id IN (%s)";
        $declared = [];
        $parents = [];
        $pending = $interfaces;
        $seen = array_fill_keys($interfaces, true);
        while ($pending !== []) {
            $next = [];
            foreach (ChunkedInQuery::rows($pdo, $sources, $pending, [$projectId], mode: PDO::FETCH_NUM, stopReason: $budget?->checkpoint()) as [$source, $target, $kind]) {
                if ($kind === 'contains') {
                    $declared[(string) $source][] = (string) $target;
                    continue;
                }
                $parents[(string) $source][] = (string) $target;
                if (!isset($seen[(string) $target])) {
                    $seen[(string) $target] = true;
                    $next[] = (string) $target;
                }
            }
            $pending = $next;
        }
        $names = [];
        foreach (ChunkedInQuery::rows($pdo, 'SELECT n.id, n.display_name FROM nodes n WHERE n.id IN (%s)', array_merge(...array_values($declared)) ?: [], mode: PDO::FETCH_NUM, stopReason: $budget?->checkpoint()) as [$member, $name]) {
            $names[(string) $member] = (string) $name;
        }
        $members = [];
        foreach ($interfaces as $interface) {
            foreach (self::ancestry($interface, $parents) as $each) {
                foreach ($declared[$each] ?? [] as $member) {
                    $members[$interface][$names[$member] ?? ''][] = $member;
                }
            }
        }

        return $members;
    }

    /**
     * An interface and every interface it extends, once each.
     *
     * @param array<string, list<string>> $parents interface id => the ids it extends
     * @return list<string>
     */
    private static function ancestry(string $interface, array $parents): array
    {
        $found = [$interface => true];
        $queue = [$interface];
        while ($queue !== []) {
            foreach ($parents[array_shift($queue)] ?? [] as $parent) {
                if (!isset($found[$parent])) {
                    $found[$parent] = true;
                    $queue[] = $parent;
                }
            }
        }

        return array_keys($found);
    }
}
