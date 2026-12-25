<?php

declare(strict_types=1);

namespace Knossos\Query\GodClasses;

use Knossos\Configuration\GodClassLimits;
use Knossos\Scanner\Protocol\NameStringEdge;

/**
 * Measures how much each class carries: its lines, its methods, and how many
 * other classes it uses.
 *
 * The health answer reads its rows from the active graph and the quality gate
 * from two snapshots. Both hand them to this one definition, so a class the
 * list names is one the gate counts.
 *
 * @phpstan-import-type Measures from GodClassLimits
 */
final class GodClassRule
{
    /** The node kind judged and counted, in every language. */
    public const KIND = 'class';

    /** The relationships by which a class uses another; an import alone is none. */
    public const USES = ['calls', 'constructs', 'injects', 'depends_on', 'references', 'extends', 'implements', 'uses_trait'];

    /** How far a member is followed to the class around it: a function in a method in a class. */
    public const MAX_DEPTH = 8;

    /**
     * The measures of every reportable class whose lines are known, by node id.
     *
     * A class's lines are its own span plus its methods written outside it, as
     * Rust's `impl` blocks are, in the same file or another.
     *
     * Yielded one at a time from plain counters: a graph may hold hundreds of
     * thousands of classes, and an array for each is what runs out of memory.
     *
     * @param array<string, array<string, mixed>> $nodes by id: `kind`, `file_id`, `start_line` and `end_line`
     * @param array<string, string> $owners what contains each node, by id
     * @param iterable<array<string, mixed>> $uses edge rows of the kinds in {@see self::USES}; others are passed over
     * @param array<string, true> $reportable the nodes the architecture is about
     * @return iterable<string, Measures>
     */
    public static function measure(array $nodes, array $owners, iterable $uses, array $reportable): iterable
    {
        $lines = $methods = $fanOut = $places = [];
        foreach ($nodes as $id => $node) {
            if ($node['kind'] === self::KIND && isset($reportable[$id], $node['start_line'], $node['end_line'])) {
                $lines[$id] = $node['end_line'] - $node['start_line'] + 1;
                $places[$id] = count($places);
            }
        }
        foreach ($owners as $member => $owner) {
            if (isset($lines[$owner]) && ($nodes[$member]['kind'] ?? null) === 'method') {
                $methods[$owner] = ($methods[$owner] ?? 0) + 1;
                $lines[$owner] += self::linesOutside($nodes[$member], $nodes[$owner]);
            }
        }
        // Each pair of classes is one integer, so a pair seen before costs no nested array.
        $seen = [];
        $classes = count($places);
        foreach ($uses as $edge) {
            if (!in_array($edge['kind'], self::USES, true) || NameStringEdge::matches($edge)) {
                continue;
            }
            $source = self::classOf((string) $edge['source_id'], $owners, $places);
            $target = self::classOf((string) $edge['target_id'], $owners, $places);
            if ($source === null || $target === null || $source === $target) {
                continue;
            }
            $pair = $places[$source] * $classes + $places[$target];
            if (!isset($seen[$pair])) {
                $seen[$pair] = true;
                $fanOut[$source] = ($fanOut[$source] ?? 0) + 1;
            }
        }
        unset($seen, $places);
        foreach ($lines as $id => $count) {
            yield $id => ['lines' => $count, 'methods' => $methods[$id] ?? 0, 'fan_out' => $fanOut[$id] ?? 0];
        }
    }

    /**
     * The measured class a node is, or is a member of.
     *
     * @param array<string, string> $owners
     * @param array<string, mixed> $classes the measured classes, by id
     */
    private static function classOf(string $id, array $owners, array $classes): ?string
    {
        for ($depth = 0; $depth < self::MAX_DEPTH; ++$depth) {
            if (isset($classes[$id])) {
                return $id;
            }
            if (!isset($owners[$id])) {
                return null;
            }
            $id = $owners[$id];
        }

        return null;
    }

    /**
     * How many lines a method adds to its class: none inside the class's own span, all of them in an `impl` block elsewhere.
     *
     * @param array<string, mixed> $method
     * @param array<string, mixed> $class
     */
    private static function linesOutside(array $method, array $class): int
    {
        if (!isset($method['start_line'], $method['end_line'])) {
            return 0;
        }
        $inside = $method['file_id'] === $class['file_id'] && $method['start_line'] >= $class['start_line'] && $method['end_line'] <= $class['end_line'];

        return $inside ? 0 : $method['end_line'] - $method['start_line'] + 1;
    }
}
