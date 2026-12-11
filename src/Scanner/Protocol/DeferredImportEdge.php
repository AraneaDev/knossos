<?php

declare(strict_types=1);

namespace Knossos\Scanner\Protocol;

/**
 * Whether an import runs only when the code around it is called, not when its module loads.
 *
 * Python runs an `import` inside a function or method body when that
 * function is called, so it closes no cycle at load time; moving an import
 * into the function that needs it is how a project breaks an import cycle on
 * purpose. A worker marks such an edge `deferred`. On a Python backend
 * built that way `dependency_cycles` reported seven cycles, the largest of
 * twenty-four modules, each closed only through such an import.
 *
 * The core collapses the edges of a scan to one per kind, source, target and
 * owner ({@see \Knossos\Reconciliation\EdgeCollapse}), and keeps `deferred`
 * only when every occurrence carried it, so one module-level import among
 * several statements keeps the dependency a load-time one.
 *
 * A class of its own, as {@see ErasedTypeEdge} is, so that code fed rows by
 * {@see \Knossos\Query\SnapshotGraphReader}, as well as the query services,
 * applies the one definition.
 */
final readonly class DeferredImportEdge
{
    /**
     * Whether this edge row is a deferred import.
     *
     * @param array<string, mixed> $edge An edge row carrying `kind` and `attributes_json`.
     */
    public static function matches(array $edge): bool
    {
        if (($edge['kind'] ?? null) !== 'imports') {
            return false;
        }
        $attributes = $edge['attributes_json'] ?? null;
        if (!is_string($attributes)) {
            return false;
        }
        $decoded = json_decode($attributes, true);

        return is_array($decoded) && ($decoded['deferred'] ?? false) === true;
    }
}
