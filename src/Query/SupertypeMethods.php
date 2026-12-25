<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Store\ChunkedInQuery;
use PDO;

/**
 * The supertype methods a method fulfils: the methods of the same name that
 * the ancestors of its class declare, over `extends`, `implements` and
 * `uses_trait`. A trait is a supertype here: a method the trait declares
 * (abstract or not) and calls on `$this` runs the using class's method of the
 * same name, so the class's method fulfils it. A call through an interface,
 * a parent or a trait goes to the supertype method in the graph, so a walk
 * over dependants passes through these to reach the
 * implementation that may run (as {@see InheritanceGraph} lets dead-code
 * analysis keep such a method alive). {@see self::implementationsOf()} walks
 * the other way, for a flow that goes forward through such a call.
 *
 * A class may also take its implementation from a trait: a trait's method
 * fulfils the same-named methods of the supertypes of each class using it,
 * directly or through traits that use traits, unless that class (or a trait
 * in between) declares the method itself. A trait only classes outside a
 * supertype's hierarchy use fulfils nothing of it.
 *
 * A method's class is the class-like component that `contains` it. The
 * ancestor walk is bounded at {@see self::MAX_DEPTH} levels and stops on a
 * cycle; an external ancestor declares no members here and adds nothing.
 */
final class SupertypeMethods
{
    /** Bound on the ancestor walk, as {@see InheritanceGraph} bounds its own. */
    private const MAX_DEPTH = 20;

    /** The edges from a class to its supertypes. */
    private const EDGE_KINDS = ['extends', 'implements', 'uses_trait'];

    /** The kinds whose methods can fulfil a supertype's. */
    private const CLASS_KINDS = ['class', 'interface', 'trait', 'enum'];

    /**
     * For each of `$nodeIds` that is a method fulfilling a supertype method,
     * the ids of the methods it fulfils.
     *
     * @param list<string> $nodeIds
     * @return array<string, list<string>> method id => supertype method ids
     */
    public static function of(PDO $pdo, string $projectId, array $nodeIds, ?RequestBudget $budget = null): array
    {
        return self::related($pdo, $projectId, $nodeIds, Direction::Outgoing, $budget);
    }

    /**
     * The inverse: for each of `$nodeIds` that is a method some subtype
     * implements or overrides, the ids of those methods, the ones a call to it
     * may run instead.
     *
     * @param list<string> $nodeIds
     * @return array<string, list<string>> method id => implementing method ids
     */
    public static function implementationsOf(PDO $pdo, string $projectId, array $nodeIds): array
    {
        return self::related($pdo, $projectId, $nodeIds, Direction::Incoming);
    }

    /**
     * The methods of the same name in the classes related to each method's
     * class over {@see self::EDGE_KINDS}, walked in `$direction`: outgoing,
     * child to parent, for supertypes; incoming, parent to child, for
     * implementations.
     *
     * @param list<string> $nodeIds
     * @return array<string, list<string>>
     */
    private static function related(PDO $pdo, string $projectId, array $nodeIds, Direction $direction, ?RequestBudget $budget = null): array
    {
        if ($nodeIds === []) {
            return [];
        }
        $kinds = "'" . implode("', '", self::CLASS_KINDS) . "'";
        // The class of each method, and its name.
        $owners = [];
        $sql = 'SELECT e.target_id, e.source_id, m.display_name FROM edges e JOIN nodes c ON c.id = e.source_id JOIN nodes m ON m.id = e.target_id '
            . "WHERE e.project_id = ? AND e.kind = 'contains' AND m.kind = 'method' AND c.kind IN ({$kinds}) AND e.target_id IN (%s)";
        foreach (ChunkedInQuery::rows($pdo, $sql, array_values(array_unique($nodeIds)), [$projectId], mode: PDO::FETCH_NUM, stopReason: $budget?->checkpoint()) as [$method, $class, $name]) {
            $owners[(string) $method] = [(string) $class, (string) $name];
        }
        if ($owners === []) {
            return [];
        }
        // Every class's related classes, level by level from the methods' classes.
        $links = EdgeWalk::reach($pdo, $projectId, self::EDGE_KINDS, $direction, array_values(array_unique(array_column($owners, 0))), self::MAX_DEPTH, budget: $budget);
        $reached = [];
        foreach (array_unique(array_column($owners, 0)) as $class) {
            $reached[$class] = EdgeWalk::closure($class, $links);
        }
        // The related classes' methods, by name.
        $declared = self::declared($pdo, $projectId, array_values(array_unique(array_merge(...array_values($reached) ?: [[]]))), $budget);
        $fromTraits = $direction === Direction::Outgoing
            ? self::throughTraitUsers($pdo, $projectId, $owners, $declared, $budget)
            : self::traitImplementations($pdo, $projectId, $owners, $reached, $declared);
        $matches = [];
        foreach ($owners as $method => [$class, $name]) {
            $found = [];
            foreach ($reached[$class] as $related) {
                array_push($found, ...($declared[$related][$name] ?? []));
            }
            $found = array_values(array_unique(array_diff(array_merge($found, $fromTraits[$method] ?? []), [$method])));
            if ($found !== []) {
                $matches[$method] = $found;
            }
        }

        return $matches;
    }

    /**
     * For each method a trait declares, the same-named methods of the
     * supertypes of each class taking it from the trait, directly or through
     * traits that use traits: the abstract or interface methods it implements
     * there. A class or trait in between declaring the method itself keeps it,
     * and is not walked past.
     *
     * @param array<string, array{0: string, 1: string}> $owners method id => [class id, name]
     * @param array<string, array<string, list<string>>> $declared class id => name => method ids
     * @return array<string, list<string>>
     */
    private static function throughTraitUsers(PDO $pdo, string $projectId, array $owners, array $declared, ?RequestBudget $budget = null): array
    {
        $classes = array_values(array_unique(array_column($owners, 0)));
        $userLinks = EdgeWalk::reach($pdo, $projectId, ['uses_trait'], Direction::Incoming, $classes, self::MAX_DEPTH, budget: $budget);
        if ($userLinks === []) {
            return [];
        }
        $declared += self::declared($pdo, $projectId, array_values(array_diff(array_unique(array_merge(...array_values($userLinks))), array_keys($declared))), $budget);
        $users = [];
        foreach ($owners as $method => [$class, $name]) {
            if (isset($userLinks[$class])) {
                $users[$method] = self::walkTo($class, $name, $userLinks, $declared)[0];
            }
        }
        $all = array_values(array_unique(array_merge(...array_values($users) ?: [[]])));
        if ($all === []) {
            return [];
        }
        $links = EdgeWalk::reach($pdo, $projectId, self::EDGE_KINDS, Direction::Outgoing, $all, self::MAX_DEPTH, budget: $budget);
        $declared += self::declared($pdo, $projectId, array_values(array_diff(array_unique(array_merge(...array_values($links) ?: [[]])), array_keys($declared))), $budget);
        $matches = [];
        foreach ($users as $method => $methodUsers) {
            $name = $owners[$method][1];
            foreach ($methodUsers as $user) {
                foreach (EdgeWalk::closure($user, $links) as $supertype) {
                    $matches[$method] = array_merge($matches[$method] ?? [], $declared[$supertype][$name] ?? []);
                }
            }
        }

        return $matches;
    }

    /**
     * For each method, the same-named methods of the traits a subtype not
     * declaring the method itself takes it from, directly or through traits
     * that use traits. The first trait on a path declaring it wins.
     *
     * @param array<string, array{0: string, 1: string}> $owners method id => [class id, name]
     * @param array<string, list<string>> $reached class id => its subtypes
     * @param array<string, array<string, list<string>>> $declared class id => name => method ids
     * @return array<string, list<string>>
     */
    private static function traitImplementations(PDO $pdo, string $projectId, array $owners, array $reached, array $declared): array
    {
        $subtypes = array_values(array_unique(array_merge(...array_values($reached) ?: [[]])));
        if ($subtypes === []) {
            return [];
        }
        $traitLinks = EdgeWalk::reach($pdo, $projectId, ['uses_trait'], Direction::Outgoing, $subtypes, self::MAX_DEPTH);
        if ($traitLinks === []) {
            return [];
        }
        $declared += self::declared($pdo, $projectId, array_values(array_diff(array_unique(array_merge(...array_values($traitLinks))), array_keys($declared))));
        $matches = [];
        foreach ($owners as $method => [$class, $name]) {
            foreach ($reached[$class] as $subtype) {
                if (isset($declared[$subtype][$name])) {
                    continue;
                }
                foreach (self::walkTo($subtype, $name, $traitLinks, $declared)[1] as $trait) {
                    $matches[$method] = array_merge($matches[$method] ?? [], $declared[$trait][$name]);
                }
            }
        }

        return $matches;
    }

    /**
     * The methods each of `$classes` declares, by name.
     *
     * @param list<string> $classes
     * @return array<string, array<string, list<string>>> class id => name => method ids
     */
    private static function declared(PDO $pdo, string $projectId, array $classes, ?RequestBudget $budget = null): array
    {
        if ($classes === []) {
            return [];
        }
        $declared = array_fill_keys($classes, []);
        $sql = 'SELECT e.source_id, e.target_id, m.display_name FROM edges e JOIN nodes m ON m.id = e.target_id '
            . "WHERE e.project_id = ? AND e.kind = 'contains' AND m.kind = 'method' AND e.source_id IN (%s)";
        foreach (ChunkedInQuery::rows($pdo, $sql, $classes, [$projectId], mode: PDO::FETCH_NUM, stopReason: $budget?->checkpoint()) as [$class, $method, $name]) {
            $declared[(string) $class][(string) $name][] = (string) $method;
        }

        return $declared;
    }

    /**
     * A depth-first walk from `$start` over `$links` that stops at each node
     * declaring a method named `$name`: the nodes passed through, and the
     * nodes it stopped at, `$start` itself in neither.
     *
     * @param array<string, list<string>> $links
     * @param array<string, array<string, list<string>>> $declared class id => name => method ids
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function walkTo(string $start, string $name, array $links, array $declared): array
    {
        $seen = [$start => true];
        $stack = $links[$start] ?? [];
        $passed = [];
        $declaring = [];
        while ($stack !== []) {
            $node = array_pop($stack);
            if (isset($seen[$node])) {
                continue;
            }
            $seen[$node] = true;
            if (isset($declared[$node][$name])) {
                $declaring[] = $node;
                continue;
            }
            $passed[] = $node;
            array_push($stack, ...($links[$node] ?? []));
        }

        return [$passed, $declaring];
    }
}
