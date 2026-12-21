<?php

declare(strict_types=1);

namespace Knossos\Query;

use InvalidArgumentException;
use Knossos\Git\CouplingIndex;
use Knossos\Git\HistoryIndex;
use Knossos\Scanner\Protocol\ConfidenceRank;
use RuntimeException;

/**
 * Rank only observed tests. A direct_changed_member candidate requires
 * explicit member-level evidence. A file selection supplies none.
 *
 * @phpstan-type Candidate array{path:string,distance:int,via:list<string>,reason_code:string,path_confidence:string,start_line:?int,test?:string,edge_kind?:string,target_id?:string}
 * @phpstan-import-type Pair from CouplingIndex
 */
final class TestRelevance
{
    /** Wiring has a separate tier even when it takes fewer hops. */
    private const TIER = ['direct_changed_member' => 0, 'structural' => 1, 'wiring' => 2];

    /**
     * Keep the strongest observation per file, preserving other declarations
     * from the same tier. Only an eligible seed can supply a tiebreaker.
     * @param list<Candidate> $candidates
     * @param list<string> $seeds
     * @param array<string,list<Pair>> $coupling
     * @return list<array<string,mixed>>
     */
    public static function rank(array $candidates, array $seeds, array $coupling): array
    {
        $best = $names = [];
        foreach ($candidates as $row) {
            $path = $row['path'];
            $tier = $row['reason_code'];
            foreach ($row['via'] as $name) {
                $names[$path][$tier][$name] = $name;
            }
            $order = isset($best[$path]) ? self::structure($row, $best[$path]) : -1;
            if ($order < 0 || ($order === 0 && ($row['edge_kind'] ?? '') === 'calls' && ($best[$path]['edge_kind'] ?? '') !== 'calls')) {
                $best[$path] = $row;
            }
        }
        foreach ($best as $path => $entry) {
            $via = array_values($names[$path][$entry['reason_code']]);
            sort($via, SORT_STRING);
            $best[$path]['via'] = $via;
        }
        sort($seeds, SORT_STRING);
        foreach ($seeds as $seed) {
            foreach ($coupling[$seed] ?? [] as $pair) {
                $path = $pair['path'];
                if (isset($best[$path]) && self::pair($pair, $best[$path]) < 0) {
                    $best[$path] = ['seed_path' => $seed] + $pair + $best[$path];
                }
            }
        }
        $rows = array_values($best);
        usort($rows, static fn(array $a, array $b): int => self::structure($a, $b) ?: self::pair($a, $b) ?: strcmp($a['path'], $b['path']));
        return $rows;
    }

    /**
     * Prefer the strongest path before considering its length.
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    private static function structure(array $a, array $b): int
    {
        return (self::TIER[$a['reason_code']] <=> self::TIER[$b['reason_code']])
            ?: (ConfidenceRank::rank($b['path_confidence']) <=> ConfidenceRank::rank($a['path_confidence']))
            ?: ($a['distance'] <=> $b['distance']);
    }

    /**
     * Compare the exact fractions before the supporting counts.
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    private static function pair(array $a, array $b): int
    {
        $left = $a['shared_commits'] ?? 0;
        $right = $b['shared_commits'] ?? 0;
        return ($right * ($a['union_commits'] ?? 1) <=> $left * ($b['union_commits'] ?? 1)) ?: ($right <=> $left);
    }

    /**
     * One publication for the whole ranking. Drop all pairs on interruption
     * so seed order cannot decide which files benefit from a slow read.
     * @param list<Candidate> $candidates
     * @param list<string> $seeds
     * @return array{array<string,list<Pair>>,?string}
     */
    public static function history(?HistoryIndex $index, string $project, string $root, array $candidates, array $seeds, RequestBudget $budget): array
    {
        if ($index === null || $candidates === [] || $seeds === [] || $budget->stopReason() !== null) {
            return [[], null];
        }
        $paths = array_fill_keys(array_column($candidates, 'path'), true);
        $view = $index->status($project, $root, $budget, [...$seeds, ...array_map('strval', array_keys($paths))]);
        if ($view->state !== 'current') {
            return [[], null];
        }
        try {
            $days = $index->configuredDays($root);
        } catch (RuntimeException|InvalidArgumentException) {
            return [[], null];
        }
        $coupling = new CouplingIndex();
        $pairs = [];
        $remaining = QueryBounds::MAX_NODES;
        foreach ($seeds as $seed) {
            if (isset($view->excluded[$seed])) {
                continue;
            }
            $history = $coupling->related($view, $seed, $days, $budget);
            if (!$history['available']) {
                return [[], null];
            }
            foreach ($history['related'] as $pair) {
                if (isset($paths[$pair['path']]) && !isset($view->excluded[$pair['path']])) {
                    if (--$remaining < 0) {
                        return [[], null];
                    }
                    $pairs[$seed][] = $pair + [
                        'covered_days' => $history['covered_days'], 'history_reasons' => $history['reasons'],
                    ] + ($history['exclusions'] ?? []);
                }
            }
        }
        return [$pairs, $pairs === [] ? null : $view->id];
    }
}
