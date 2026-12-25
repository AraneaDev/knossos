<?php

declare(strict_types=1);

namespace Knossos\Query\GodClasses;

use Knossos\Classification\ExampleModuleRule;
use Knossos\Configuration\GodClassLimits;
use Knossos\Query\RenameMatching;
use Knossos\Query\ReportableComponent;
use PDO;

/**
 * The classes of one snapshot measured for the quality gate, and which of a
 * graph's god classes are new against a baseline.
 *
 * The measures are kept, not a verdict: the baseline's are cached, and both
 * graphs have to be judged by the limits `knossos.json` holds now, or raising
 * the bar would charge a change for classes it never touched.
 *
 * Each class's three measures are packed in one integer, because the gate holds
 * two graphs at once and an array for each class would not fit beside them.
 */
final class GodClassSnapshot
{
    /**
     * The packed measures of every reportable class of a snapshot, by identity key.
     *
     * Reportable as everywhere: the project's own, and no test.
     *
     * @param array<string, list<array<string, mixed>>> $facts
     * @param array<string, string> $keys {@see \Knossos\Query\SnapshotMetrics::identityKeys()}
     * @return array<string, int>
     */
    public static function measures(array $facts, array $keys): array
    {
        $paths = array_column($facts['files'] ?? [], 'relative_path', 'id');
        $tests = [];
        foreach ($facts['classifications'] ?? [] as $classification) {
            if ($classification['role'] === ReportableComponent::TEST_ROLE) {
                $tests[$classification['node_id']] = true;
            }
        }
        $nodes = $reportable = [];
        foreach ($facts['nodes'] ?? [] as $node) {
            if ($node['kind'] === GodClassRule::KIND ? !ExampleModuleRule::isExamplePath($paths[$node['file_id'] ?? ''] ?? '') : $node['kind'] === 'method') {
                $nodes[$node['id']] = $node;
                if (!isset($tests[$node['id']]) && !ReportableComponent::isExternal((string) $node['kind'], $node['origin'] ?? null)) {
                    $reportable[$node['id']] = true;
                }
            }
        }
        $owners = [];
        foreach ($facts['edges'] ?? [] as $edge) {
            if ($edge['kind'] === 'contains') {
                $owners[$edge['target_id']] = $edge['source_id'];
            }
        }
        $measured = [];
        // The rule passes over the relationships that are no use of a class.
        foreach (GodClassRule::measure($nodes, $owners, $facts['edges'] ?? [], $reportable) as $id => $values) {
            $measured[$keys[$id]] = self::pack($values);
        }

        return $measured;
    }

    /**
     * The identity keys of the classes that carry too much now and did not in the baseline, with their measures.
     *
     * One that only moved is the baseline's own, as for a new cycle
     * ({@see \Knossos\Query\NewCycles::of()}).
     *
     * @param array<string, int> $before
     * @param array<string, int> $after
     * @return array<string, array{lines: int, methods: int, fan_out: int}>
     */
    public static function added(array $before, array $after, GodClassSettings $settings): array
    {
        $new = [];
        foreach ($after as $key => $packed) {
            $values = self::unpack($packed);
            if ($settings->limits->judges($values) && !(isset($before[$key]) && $settings->limits->judges(self::unpack($before[$key]))) && !$settings->suppresses(self::nameIn($key))) {
                $new[$key] = $values;
            }
        }
        if ($new === []) {
            return [];
        }
        $signatures = static fn(array $keys): array => array_combine($keys, array_map(RenameMatching::moveSignature(...), $keys));
        $moved = RenameMatching::uniquePairs($signatures(array_keys(array_diff_key($before, $after))), $signatures(array_keys(array_diff_key($after, $before))), true);
        foreach ($moved as $was => $is) {
            if (isset($new[$is]) && $settings->limits->judges(self::unpack($before[$was]))) {
                unset($new[$is]);
            }
        }
        ksort($new);

        return $new;
    }

    /**
     * The first of these classes as the gate names them, with where each stands in the active graph.
     *
     * @param array<string, array{lines: int, methods: int, fan_out: int}> $added {@see self::added()}
     * @return list<array<string, mixed>>
     */
    public static function named(PDO $pdo, string $projectId, array $added, GodClassLimits $limits, int $limit): array
    {
        $place = $pdo->prepare('SELECT f.relative_path AS path, n.start_line AS line FROM nodes n LEFT JOIN files f ON f.id = n.file_id WHERE n.project_id = ? AND n.canonical_name = ? AND n.kind = ? AND n.language = ?');
        $named = [];
        foreach (array_slice($added, 0, $limit, true) as $key => $values) {
            $place->execute([$projectId, self::nameIn($key), GodClassRule::KIND, explode("\0", $key, 2)[0]]);
            $at = $place->fetch(PDO::FETCH_ASSOC);
            $named[] = ['component' => self::nameIn($key), 'path' => $at['path'] ?? null, 'line' => (int) ($at['line'] ?? 0), ...$values, 'reached' => $limits->reachedBy($values)];
        }

        return $named;
    }

    /** The canonical name an identity key ends in. */
    private static function nameIn(string $key): string
    {
        return explode("\0", $key, 3)[2] ?? '';
    }

    /**
     * Lines above 32 bits, methods and classes used in 16 bits each, neither past what those hold.
     *
     * @param array{lines: int, methods: int, fan_out: int} $values
     */
    private static function pack(array $values): int
    {
        return $values['lines'] << 32 | min($values['methods'], 0xFFFF) << 16 | min($values['fan_out'], 0xFFFF);
    }

    /**
     * The measures {@see self::pack()} packed.
     *
     * @return array{lines: int, methods: int, fan_out: int}
     */
    private static function unpack(int $packed): array
    {
        return ['lines' => $packed >> 32, 'methods' => $packed >> 16 & 0xFFFF, 'fan_out' => $packed & 0xFFFF];
    }
}
