<?php

declare(strict_types=1);

namespace Knossos\Query;

use InvalidArgumentException;
use Knossos\Git\CouplingIndex;
use Knossos\Git\HistoryIndex;
use Knossos\Result\Presentation;
use Knossos\Result\ResultEnvelope;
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
    /** The default warning, abbreviated alongside the minimal test preview. */
    public const LIMITATION = 'Test impact is a static lower bound: run these first, not only these. Data-driven tests, fixtures, and glob-only discovery are not visible to the graph, and the test search is bounded; see answer.reasons and presentation.';

    /**
     * Keep the strongest observation per file, preserving other declarations
     * with the same reason. Only an eligible seed can supply a tiebreaker.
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
            $reason = $row['reason_code'];
            foreach ($row['via'] as $name) {
                $names[$path][$reason][$name] = $name;
            }
            if (!isset($best[$path]) || self::betterSupport($row, $best[$path])) {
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
     * Keep the supporting test and declaration count in every preview and
     * continuation. A large file must never require a page-sized row.
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function summary(array $row): array
    {
        $row['declaration_count'] = count($row['via']);
        unset($row['via'], $row['target_id']);
        return $row;
    }

    /**
     * Give multi-declaration files a separate pageable list in rank order.
     * Full profiles also show the first three names beside each test.
     */
    public static function preview(ResultEnvelope $result, bool $compact): ResultEnvelope
    {
        $ranked = $result->ranked;
        $data = $result->data;
        $presentation = $result->presentation;
        $declarations = [];
        foreach (['test_files', 'test_files_via_wiring'] as $list) {
            foreach ($ranked[$list] ?? [] as $i => $row) {
                if (count($row['via']) > 1) {
                    foreach ($row['via'] as $name) {
                        $declarations[] = ['path' => $row['path'], 'test' => $name];
                    }
                }
                if ($compact) {
                    $row = self::summary($row);
                    unset($presentation["$list.$i.via"]);
                } else {
                    $row['declaration_count'] = count($row['via']);
                    $row['via'] = array_slice($row['via'], 0, 3);
                }
                $ranked[$list][$i] = $row;
                if (isset($data[$list][$i])) {
                    $data[$list][$i] = $row;
                }
            }
        }
        if ($declarations !== []) {
            $ranked['test_declarations'] = $declarations;
            $data['test_declarations'] = [];
            $presentation['test_declarations'] = Presentation::list(count($declarations), 0);
        }
        return $result->withData($data, $ranked)->with(presentation: $presentation);
    }

    /**
     * Pick a witness for one declaration or file. Prefer calls on exact
     * ties without displacing history as the tiebreaker between files.
     * @param array<string,mixed> $candidate
     * @param array<string,mixed> $old
     */
    public static function betterSupport(array $candidate, array $old): bool
    {
        $order = self::structure($candidate, $old);
        return $order < 0 || ($order === 0 && ($candidate['edge_kind'] ?? '') === 'calls' && ($old['edge_kind'] ?? '') !== 'calls');
    }

    /**
     * Keep certain direct evidence, including the changed test itself,
     * ahead of probable direct calls. Both precede indirect paths.
     * A possible call or probable import alone earns no such priority.
     * @param array<string,mixed> $row
     */
    private static function tier(array $row): int
    {
        return match ($row['reason_code']) {
            'direct_changed_member' => 0,
            'structural' => match (true) {
                $row['distance'] <= 1 && $row['path_confidence'] === 'certain' => 1,
                $row['distance'] === 1 && $row['path_confidence'] === 'probable' && ($row['edge_kind'] ?? '') === 'calls' => 1,
                default => 2,
            },
            'wiring' => 3,
            default => throw new InvalidArgumentException('Unknown test relevance reason.'),
        };
    }

    /**
     * Within each tier prefer the strongest path before considering its length.
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    private static function structure(array $a, array $b): int
    {
        return (self::tier($a) <=> self::tier($b))
            ?: (ConfidenceRank::rank($b['path_confidence']) <=> ConfidenceRank::rank($a['path_confidence']))
            ?: ($a['distance'] <=> $b['distance']);
    }

    /**
     * Compare the exact fractions before the supporting counts.
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    public static function pair(array $a, array $b): int
    {
        $left = $a['shared_commits'] ?? 0;
        $right = $b['shared_commits'] ?? 0;
        return ($right * ($a['union_commits'] ?? 1) <=> $left * ($b['union_commits'] ?? 1)) ?: ($right <=> $left);
    }

    /**
     * Carry only ranking warnings to other views of the same selection.
     * @return list<string>
     */
    public static function rankingWarnings(ResultEnvelope $tests): array
    {
        return array_values(array_diff($tests->warnings, [self::LIMITATION]));
    }

    /**
     * Only comparable, distinct files could have changed places. Check the
     * grouped ranking before its preview hides any tied alternatives.
     * @param list<array<string,mixed>> $rows
     */
    public static function fallbackWarning(array $rows, ?string $reason): ?string
    {
        if ($reason !== null) {
            foreach ($rows as $i => $row) {
                if ($i > 0 && self::structure($rows[$i - 1], $row) === 0) {
                    return "Test ranking used path order for ties (history $reason).";
                }
            }
        }
        return null;
    }

    /**
     * One publication for the whole ranking. Drop all pairs on interruption
     * so seed order cannot decide which files benefit from a slow read.
     * @param list<Candidate> $candidates
     * @param list<string> $seeds
     * @return array{array<string,list<Pair>>,?string,?string} pairs, generation and fallback reason
     */
    public static function history(?HistoryIndex $index, string $project, string $root, array $candidates, array $seeds, RequestBudget $budget): array
    {
        if ($candidates === [] || $seeds === []) {
            return [[], null, null];
        }
        if ($index === null || ($stop = $budget->stopReason()) !== null) {
            return [[], null, $stop ?? 'unavailable'];
        }
        $paths = array_fill_keys(array_column($candidates, 'path'), true);
        $view = $index->status($project, $root, $budget, [...$seeds, ...array_map('strval', array_keys($paths))]);
        if ($view->state !== 'current') {
            return [[], null, $view->state];
        }
        try {
            $days = $index->configuredDays($root);
        } catch (RuntimeException|InvalidArgumentException) {
            return [[], null, 'unavailable'];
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
                return [[], null, $history['state']];
            }
            foreach ($history['related'] as $pair) {
                if (isset($paths[$pair['path']]) && !isset($view->excluded[$pair['path']])) {
                    if (--$remaining < 0) {
                        return [[], null, 'capped'];
                    }
                    $pairs[$seed][] = $pair + [
                        'covered_days' => $history['covered_days'], 'history_reasons' => $history['reasons'],
                    ] + ($history['exclusions'] ?? []);
                }
            }
        }
        return [$pairs, $pairs === [] ? null : $view->id, null];
    }
}
