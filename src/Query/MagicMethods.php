<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Store\ChunkedInQuery;
use PDO;

/**
 * For each PHP magic method of a project class or enum, the stand-ins whose
 * reach reaches it: the code that makes an instance of the type (a
 * `constructs` or `injects` edge into it or into a subclass) and the type's
 * other methods. PHP runs `__destruct` when an object goes, `__toString` on
 * a string cast, `__get` on a missing property, and so on, so no code calls
 * one by name and the graph holds no edge to it. Each needs an instance, so
 * the type itself is no stand-in: reading its constant or naming it in a
 * signature is a `references` edge to the type, and makes none. The two PHP
 * runs on the class, `__callStatic` and `__set_state`, have the type too.
 * An enum's cases and a class a container hands out by `Foo::class` are
 * `references` only, so their magic methods are reached through another
 * method alone.
 * `__construct` is left to {@see ConstructedClasses}, which has the edge.
 * PHP only: Python's dunders are not credited here.
 * Part of {@see UnseenDispatch}, which both test walks read.
 *
 * Read from the type's `contains` edges to its methods.
 */
final class MagicMethods
{
    /** The magic methods PHP calls without the name being written. */
    public const NAMES = [
        '__destruct', '__toString', '__invoke', '__get', '__set', '__isset', '__unset', '__call', '__callStatic',
        '__serialize', '__unserialize', '__sleep', '__wakeup', '__clone', '__debugInfo', '__set_state',
    ];

    /** The edge kinds that hand code an instance of their target. */
    private const INSTANCE_EDGE_KINDS = ['constructs', 'injects'];

    /** Bound on the subclass walk, as {@see ConstructedClasses} bounds its own. */
    private const MAX_DEPTH = 20;

    /** The magic methods PHP runs on the class, with no instance: their type is a stand-in too. */
    private const STATIC_NAMES = ['__callstatic', '__set_state'];

    /**
     * Each magic method of the project's PHP classes and enums, with the
     * code that makes an instance of its type and that type's other methods.
     *
     * @return array<string, list<string>> method id => stand-in ids
     */
    public static function of(PDO $pdo, string $projectId): array
    {
        $statement = $pdo->prepare(
            'SELECT e.source_id, m.id, m.canonical_name FROM edges e JOIN nodes c ON c.id = e.source_id JOIN nodes m ON m.id = e.target_id '
            . "WHERE e.project_id = :project AND e.kind = 'contains' AND c.kind IN ('class', 'enum') AND c.language = 'php' AND m.kind = 'method'",
        );
        $statement->execute(['project' => $projectId]);
        $members = [];
        $magic = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$type, $member, $name]) {
            $members[(string) $type][(string) $member] = (string) $name;
            if (self::isMagic((string) $name)) {
                $magic[(string) $member] = [(string) $type, (string) $name];
            }
        }

        return self::standIns($pdo, $projectId, $magic, $members);
    }

    /**
     * The same for some magic methods only, each type's methods sought from
     * the type.
     *
     * @param array<string, array{0: string, 1: string}> $magic method id => its PHP type's id and its canonical name
     * @return array<string, list<string>> method id => stand-in ids
     */
    public static function forMethods(PDO $pdo, string $projectId, array $magic, ?RequestBudget $budget = null): array
    {
        if ($magic === []) {
            return [];
        }
        $sql = 'SELECT e.source_id, e.target_id, m.canonical_name FROM edges e INDEXED BY edges_project_source_idx JOIN nodes m ON m.id = e.target_id '
            . "WHERE e.project_id = ? AND e.kind = 'contains' AND m.kind = 'method' AND e.source_id IN (%s)";
        $members = [];
        foreach (ChunkedInQuery::rows($pdo, $sql, array_values(array_unique(array_column($magic, 0))), [$projectId], mode: PDO::FETCH_NUM, stopReason: $budget?->checkpoint()) as [$type, $member, $name]) {
            $members[(string) $type][(string) $member] = (string) $name;
        }

        return self::standIns($pdo, $projectId, $magic, $members, $budget);
    }

    /**
     * Whether a method's canonical name (`App\Handle::__destruct`) names a
     * magic method, in any case, as PHP matches method names.
     */
    public static function isMagic(string $name): bool
    {
        return in_array(self::shortName($name), array_map('strtolower', self::NAMES), true);
    }

    /**
     * Each magic method's stand-ins: the code making an instance of its
     * type, the type itself for one PHP runs on the class, and the type's
     * other methods, bar those PHP runs on the class, which make no instance.
     *
     * @param array<string, array{0: string, 1: string}> $magic method id => type id and canonical name
     * @param array<string, array<string, string>> $members type id => method id => canonical name
     * @return array<string, list<string>>
     */
    private static function standIns(PDO $pdo, string $projectId, array $magic, array $members, ?RequestBudget $budget = null): array
    {
        $makers = self::instanceMakers($pdo, $projectId, array_values(array_unique(array_column($magic, 0))), $budget);
        $found = [];
        foreach ($magic as $method => [$type, $name]) {
            $others = array_map('strval', array_keys(array_filter(
                $members[$type] ?? [],
                static fn(string $other, string $id): bool => $id !== (string) $method && !in_array(self::shortName($other), self::STATIC_NAMES, true),
                ARRAY_FILTER_USE_BOTH,
            )));
            $static = in_array(self::shortName($name), self::STATIC_NAMES, true) ? [$type] : [];
            $found[(string) $method] = [...$static, ...$makers[$type] ?? [], ...$others];
        }

        return $found;
    }

    /** The lower-cased method name after the last `::`, or '' for none. */
    private static function shortName(string $name): string
    {
        $at = strrpos($name, '::');

        return $at === false ? '' : strtolower(substr($name, $at + 2));
    }

    /**
     * For each type, the sources of the instance edges into it or into a
     * class extending it, whose instances run its inherited magic methods.
     *
     * @param list<string> $types
     * @return array<string, list<string>> type id => source ids
     */
    private static function instanceMakers(PDO $pdo, string $projectId, array $types, ?RequestBudget $budget = null): array
    {
        if ($types === []) {
            return [];
        }
        $children = EdgeWalk::reach($pdo, $projectId, ['extends'], Direction::Incoming, $types, self::MAX_DEPTH, budget: $budget);
        $kinds = "'" . implode("', '", self::INSTANCE_EDGE_KINDS) . "'";
        $sql = "SELECT target_id, source_id FROM edges INDEXED BY edges_project_target_idx WHERE project_id = ? AND kind IN ({$kinds}) AND target_id IN (%s)";
        $all = array_values(array_unique([...$types, ...array_merge(...array_values($children) ?: [[]])]));
        $sources = [];
        foreach (ChunkedInQuery::rows($pdo, $sql, $all, [$projectId], mode: PDO::FETCH_NUM, stopReason: $budget?->checkpoint()) as [$target, $source]) {
            $sources[(string) $target][(string) $source] = true;
        }
        $makers = [];
        foreach ($types as $type) {
            $made = [];
            foreach (self::withSubclasses($type, $children) as $class) {
                $made += $sources[$class] ?? [];
            }
            $makers[$type] = array_map('strval', array_keys($made));
        }

        return $makers;
    }

    /**
     * `$type` and every class the `extends` links read lead down to.
     *
     * @param array<string, list<string>> $children
     * @return list<string>
     */
    private static function withSubclasses(string $type, array $children): array
    {
        $seen = [$type => true];
        $queue = [$type];
        while ($queue !== []) {
            foreach ($children[array_shift($queue)] ?? [] as $child) {
                if (!isset($seen[$child])) {
                    $seen[$child] = true;
                    $queue[] = $child;
                }
            }
        }

        return array_map('strval', array_keys($seen));
    }
}
