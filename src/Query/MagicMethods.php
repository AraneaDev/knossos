<?php

declare(strict_types=1);

namespace Knossos\Query;

use PDO;

/**
 * For each PHP magic method of a project class or enum, the type and its
 * other members: the stand-ins whose reach reaches it. PHP runs `__destruct`
 * when an object goes, `__toString` on a string cast, `__get` on a missing
 * property, and so on, so no code calls one by name and the graph holds no
 * edge to it. A type nothing reaches credits none of them.
 * `__construct` is left to {@see ConstructedClasses}, which has the edge.
 * {@see UntestedQueryService} reads it forward from the tests.
 *
 * Read from the type's `contains` edges to its members.
 */
final class MagicMethods
{
    /** The magic methods PHP calls without the name being written. */
    public const NAMES = [
        '__destruct', '__toString', '__invoke', '__get', '__set', '__isset', '__unset', '__call', '__callStatic',
        '__serialize', '__unserialize', '__sleep', '__wakeup', '__clone', '__debugInfo', '__set_state',
    ];

    /**
     * Each magic method of the project's PHP classes and enums, with the
     * type that holds it and that type's other members.
     *
     * @return array<string, list<string>> method id => type id and member ids
     */
    public static function of(PDO $pdo, string $projectId): array
    {
        $statement = $pdo->prepare(
            'SELECT e.source_id, m.id, m.kind, m.canonical_name FROM edges e JOIN nodes c ON c.id = e.source_id JOIN nodes m ON m.id = e.target_id '
            . "WHERE e.project_id = :project AND e.kind = 'contains' AND c.kind IN ('class', 'enum') AND c.language = 'php'",
        );
        $statement->execute(['project' => $projectId]);
        $members = [];
        $magic = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$type, $member, $kind, $name]) {
            $members[(string) $type][] = (string) $member;
            if ($kind === 'method' && self::isMagic((string) $name)) {
                $magic[(string) $member] = (string) $type;
            }
        }
        $found = [];
        foreach ($magic as $method => $type) {
            $others = array_values(array_filter($members[$type], static fn(string $id): bool => $id !== $method));
            $found[(string) $method] = [$type, ...$others];
        }

        return $found;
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
