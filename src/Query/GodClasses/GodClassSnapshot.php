<?php

declare(strict_types=1);

namespace Knossos\Query\GodClasses;

use Knossos\Classification\ExampleModuleRule;
use Knossos\Query\RenameMatching;

/**
 * The classes of one snapshot measured for the quality gate, and which of a
 * graph's god classes are new against a baseline.
 *
 * The measures are kept, not a verdict: the baseline's are cached, and both
 * graphs have to be judged by the limits `knossos.json` holds now, or raising
 * the bar would charge a change for classes it never touched.
 *
 * @phpstan-type Measured array{component: string, path: ?string, line: int, lines: int, methods: int, fan_out: int}
 */
final class GodClassSnapshot
{
    /**
     * Every reportable class of a snapshot, by identity key.
     *
     * @param array<string, list<array<string, mixed>>> $facts
     * @param array<string, true> $reportable
     * @param array<string, string> $keys {@see \Knossos\Query\SnapshotMetrics::identityKeys()}
     * @return array<string, Measured>
     */
    public static function measures(array $facts, array $reportable, array $keys): array
    {
        $paths = array_column($facts['files'] ?? [], 'relative_path', 'id');
        $nodes = [];
        foreach ($facts['nodes'] ?? [] as $node) {
            if ($node['kind'] === GodClassRule::KIND ? !ExampleModuleRule::isExamplePath($paths[$node['file_id'] ?? ''] ?? '') : $node['kind'] === 'method') {
                $nodes[$node['id']] = $node;
            }
        }
        $owners = $uses = [];
        foreach ($facts['edges'] ?? [] as $edge) {
            if ($edge['kind'] === 'contains') {
                $owners[$edge['target_id']] = $edge['source_id'];
            } else {
                $uses[] = $edge;
            }
        }
        $measured = [];
        foreach (GodClassRule::measure($nodes, $owners, $uses, $reportable) as $id => $values) {
            $node = $nodes[$id];
            $measured[$keys[$id]] = ['component' => (string) $node['canonical_name'], 'path' => $paths[$node['file_id'] ?? ''] ?? null, 'line' => (int) $node['start_line'], ...$values];
        }

        return $measured;
    }

    /**
     * The classes that carry too much now and did not in the baseline, by name.
     *
     * One that only moved is the baseline's own, as for a new cycle
     * ({@see \Knossos\Query\NewCycles::of()}).
     *
     * @param array<string, Measured> $before
     * @param array<string, Measured> $after
     * @return list<array<string, mixed>>
     */
    public static function added(array $before, array $after, GodClassSettings $settings): array
    {
        $signatures = static fn(array $keys): array => array_combine($keys, array_map(RenameMatching::moveSignature(...), $keys));
        $movedFrom = array_flip(RenameMatching::uniquePairs(
            $signatures(array_keys(array_diff_key($before, $after))),
            $signatures(array_keys(array_diff_key($after, $before))),
            true,
        ));
        $added = [];
        foreach ($after as $key => $class) {
            $was = $before[$movedFrom[$key] ?? $key] ?? null;
            if ($settings->limits->judges($class) && !$settings->suppresses($class['component']) && ($was === null || !$settings->limits->judges($was))) {
                $added[] = [...$class, 'reached' => $settings->limits->reachedBy($class)];
            }
        }
        usort($added, static fn(array $a, array $b): int => $a['component'] <=> $b['component']);

        return $added;
    }
}
