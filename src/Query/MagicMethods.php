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
 * signature is a `references` edge to the type, and makes none.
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
            $members[(string) $type][] = (string) $member;
            if (self::isMagic((string) $name)) {
                $magic[(string) $member] = (string) $type;
            }
        }
        $makers = self::instanceMakers($pdo, $projectId, array_values(array_unique($magic)));
        $found = [];
        foreach ($magic as $method => $type) {
            $others = array_values(array_filter($members[$type], static fn(string $id): bool => $id !== $method));
            $found[(string) $method] = [...$makers[$type] ?? [], ...$others];
        }

        return $found;
    }

    /**
     * For each type, the sources of the instance edges into it or into a
     * class extending it, whose instances run its inherited magic methods.
     *
     * @param list<string> $types
     * @return array<string, list<string>> type id => source ids
     */
    private static function instanceMakers(PDO $pdo, string $projectId, array $types): array
    {
        if ($types === []) {
            return [];
        }
        $children = EdgeWalk::reach($pdo, $projectId, ['extends'], Direction::Incoming, $types, self::MAX_DEPTH);
        $kinds = "'" . implode("', '", self::INSTANCE_EDGE_KINDS) . "'";
        $sql = "SELECT target_id, source_id FROM edges WHERE project_id = ? AND kind IN ({$kinds}) AND target_id IN (%s)";
        $all = array_values(array_unique([...$types, ...array_merge(...array_values($children) ?: [[]])]));
        $sources = [];
        foreach (ChunkedInQuery::rows($pdo, $sql, $all, [$projectId], mode: PDO::FETCH_NUM) as [$target, $source]) {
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

    /**
     * Whether a method's canonical name (`App\Handle::__destruct`) names a
     * magic method, in any case, as PHP matches method names.
     */
    private static function isMagic(string $name): bool
    {
        $at = strrpos($name, '::');

        return $at !== false && in_array(strtolower(substr($name, $at + 2)), array_map('strtolower', self::NAMES), true);
    }
}
