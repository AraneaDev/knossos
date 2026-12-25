<?php

declare(strict_types=1);

namespace Knossos\Scanner\Protocol;

/**
 * Whether a reference is only a string that spells the target's name.
 *
 * A dispatch table reaches a function by such a string, so the Python worker
 * records one as a `possible` reference marked `name_string`: enough to not
 * call the function dead. It is no dependency, though. On this repository
 * `dependency_cycles` reported two cycles closed by nothing else, one through
 * a comparison with `"__init__"`, so a cycle never runs over such an edge.
 *
 * The core keeps the mark only when every merged occurrence carried it
 * ({@see \Knossos\Reconciliation\EdgeCollapse}), so one real use beside the
 * string makes the reference a dependency.
 */
final readonly class NameStringEdge
{
    /** The SQL condition on an unaliased `attributes_json` that finds these rows, to read no other reference's attributes. */
    public const SQL = "attributes_json LIKE '%\"name_string\":true%'";

    /**
     * Whether this edge row is a string spelling a name.
     *
     * @param array<string, mixed> $edge An edge row carrying `kind` and `attributes_json`.
     */
    public static function matches(array $edge): bool
    {
        $attributes = $edge['attributes_json'] ?? null;
        if (($edge['kind'] ?? null) !== 'references' || !is_string($attributes)) {
            return false;
        }
        $decoded = json_decode($attributes, true);

        return is_array($decoded) && ($decoded['name_string'] ?? false) === true;
    }
}
