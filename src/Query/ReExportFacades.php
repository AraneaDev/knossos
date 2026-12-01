<?php

declare(strict_types=1);

namespace Knossos\Query;

/**
 * Which edges a re-export facade adds, the one definition both cycle searches
 * leave out ({@see DependencyCycleQuery} and {@see SnapshotMetrics}), so a
 * cycle the quality gate counts is one `dependency_cycles` lists.
 *
 * A facade edge is a `re_exports` edge, or an `imports` edge between a module
 * and one of its own ancestors, as the `contains` edges between modules place
 * them. A parent that re-exports its children (`pub use child::Item;`) while
 * they import what they share back through it (`use super::Shared;`) is the
 * idiomatic layout, not a tangle, whether or not the parent declares items of
 * its own; with those edges every such parent and child read as one cycle,
 * and a real one between siblings was swallowed into it. On #558 the gate kept
 * these edges and failed on a parent and its child that `dependency_cycles`
 * left out; both now leave them out.
 */
final readonly class ReExportFacades
{
    /** @param array<string, string> $parents module id => the module containing it */
    private function __construct(private array $parents) {}

    /**
     * The facades the `contains` edges between two modules describe.
     *
     * @param iterable<array{0: string, 1: string}> $contains each [parent module id, child module id]
     */
    public static function fromContains(iterable $contains): self
    {
        $parents = [];
        foreach ($contains as [$parent, $child]) {
            $parents[(string) $child] ??= (string) $parent;
        }

        return new self($parents);
    }

    /**
     * The facades of a graph read whole, as {@see SnapshotGraphReader} rows.
     *
     * @param array<string, list<array<string, mixed>>> $facts
     */
    public static function fromFacts(array $facts): self
    {
        $kinds = array_column($facts['nodes'] ?? [], 'kind', 'id');
        $contains = [];
        foreach ($facts['edges'] ?? [] as $edge) {
            if ($edge['kind'] === 'contains' && ($kinds[$edge['source_id']] ?? null) === 'module' && ($kinds[$edge['target_id']] ?? null) === 'module') {
                $contains[] = [(string) $edge['source_id'], (string) $edge['target_id']];
            }
        }

        return self::fromContains($contains);
    }

    /** Whether an edge is one a re-export facade adds. */
    public function isFacadeEdge(string $kind, string $source, string $target): bool
    {
        if ($kind === 're_exports') {
            return true;
        }
        if ($kind !== 'imports') {
            return false;
        }

        return $this->isAncestor($target, $source) || $this->isAncestor($source, $target);
    }

    /**
     * Whether `$ancestor` contains `$module`, directly or through modules
     * between them; bounded, so a malformed containment loop ends.
     */
    private function isAncestor(string $ancestor, string $module): bool
    {
        $current = $module;
        for ($depth = 0; $depth < 64; ++$depth) {
            $parent = $this->parents[$current] ?? null;
            if ($parent === null) {
                return false;
            }
            if ($parent === $ancestor) {
                return true;
            }
            $current = $parent;
        }

        return false;
    }
}
