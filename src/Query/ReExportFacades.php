<?php

declare(strict_types=1);

namespace Knossos\Query;

/**
 * Which edges a re-export facade adds, the one definition both cycle searches
 * leave out ({@see DependencyCycleQuery} and {@see SnapshotMetrics}), so a
 * cycle the quality gate counts is one `dependency_cycles` lists.
 *
 * A facade edge is a `re_exports` edge, or an `imports` edge between a module
 * and one of its own ancestors when that ancestor declares nothing of its own:
 * every component it contains is a module. Such a parent (`mod.rs` holding
 * only `mod` and `pub use` lines, an `__init__.py` of imports) re-exports its
 * children while they import shared items back through it, and that is the
 * idiomatic layout, not a tangle. A parent that declares an item of its own
 * is no facade: a child importing it depends on it, so on #558 a parent
 * declaring `Declarations` and using its child's type alias, while the child
 * implemented `Declarations`, was one cycle, which the gate counted and
 * `dependency_cycles`, leaving every ancestor import out, did not list.
 */
final readonly class ReExportFacades
{
    /**
     * @param array<string, string> $parents module id => the module containing it
     * @param array<string, true> $declaring the modules that contain a component other than a module
     */
    private function __construct(private array $parents, private array $declaring) {}

    /**
     * The facades a graph's `contains` edges from a module describe.
     *
     * @param iterable<array{0: string, 1: string, 2: string}> $contains each module's contained component: [module id, component id, component kind]
     */
    public static function fromContains(iterable $contains): self
    {
        $parents = $declaring = [];
        foreach ($contains as [$module, $component, $kind]) {
            if ($kind === 'module') {
                $parents[$component] ??= $module;
            } else {
                $declaring[$module] = true;
            }
        }

        return new self($parents, $declaring);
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
            if ($edge['kind'] === 'contains' && ($kinds[$edge['source_id']] ?? null) === 'module' && isset($kinds[$edge['target_id']])) {
                $contains[] = [(string) $edge['source_id'], (string) $edge['target_id'], (string) $kinds[$edge['target_id']]];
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

        return $this->isFacadeAncestor($target, $source) || $this->isFacadeAncestor($source, $target);
    }

    /**
     * Whether `$ancestor` contains `$module`, directly or through modules
     * between them, and declares nothing of its own; bounded, so a malformed
     * containment loop ends.
     */
    private function isFacadeAncestor(string $ancestor, string $module): bool
    {
        if (isset($this->declaring[$ancestor])) {
            return false;
        }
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
