<?php

declare(strict_types=1);

namespace Knossos\Git;

use InvalidArgumentException;
use Knossos\Query\QueryBounds;
use Knossos\Query\RequestBudget;
use RuntimeException;

/**
 * Temporal associations for one seed. Persist only linear membership
 * contributions, never a quadratic table of pairs.
 *
 * @phpstan-type Pair array{path:string,seed_commits:int,related_commits:int,shared_commits:int,union_commits:int,score:float}
 */
final class CouplingIndex
{
    public const ELIGIBLE = 0;
    public const BULK = 1;
    public const FORMATTING = 2;
    public const UNCLASSIFIED = 3;

    /**
     * Exclusions cover the entire observed window. Unclassified edits
     * remain eligible since only confirmed whitespace edits can be removed.
     * An interrupted projection cannot establish denominators or a zero.
     *
     * @return array{available:bool,state:string,generation:?string,requested_days:int,covered_days:?int,cutoff:?int,commits_examined:?int,seed_commits:?int,related:list<Pair>,exclusions:?array{bulk_commits:int,formatting_edits:int,unclassified_edits:int},reasons:list<string>}
     */
    public function related(HistoryGeneration $generation, string $path, int $days, RequestBudget $budget): array
    {
        if ($days < 1 || $days > 3650) {
            throw new InvalidArgumentException('History window must be between 1 and 3650 days.');
        }
        $missing = [
            'available' => false, 'generation' => null, 'requested_days' => $days, 'covered_days' => null,
            'cutoff' => null, 'commits_examined' => null, 'seed_commits' => null, 'related' => [], 'exclusions' => null,
        ];
        $reasons = $generation->reasons;
        if ($generation->state !== 'current' || $generation->cutoff === null) {
            return $missing + ['state' => $generation->state, 'reasons' => $reasons ?: [$generation->state]];
        }
        if (isset($generation->excluded[$path])) {
            return $missing + ['state' => 'excluded', 'reasons' => [...$reasons, 'history_excluded']];
        }
        $now = time();
        $since = max($generation->cutoff, $now - $days * 86400);
        if ($since > $now - $days * 86400) {
            $reasons[] = 'window_limit';
        }
        $stop = $budget->stopReason();
        if ($stop !== null) {
            return $missing + ['state' => 'interrupted', 'reasons' => [...$reasons, $stop]];
        }
        try {
            [$sets, $total, $exclusions] = $this->contributions($generation, $since, $budget);
            $seed = $sets[$path] ?? [];
            unset($sets[$path]);
            $pairs = $this->pairs($seed, $sets, $budget);
            self::check($budget);
        } catch (RuntimeException $error) {
            $reason = $budget->spent() || $error instanceof GitTimeout ? 'time_limit' : ($error instanceof GitOutputLimitExceeded ? 'capped' : 'interrupted');
            return $missing + ['state' => 'interrupted', 'reasons' => [...$reasons, $reason]];
        }
        if ($exclusions['unclassified_edits'] > 0) {
            $reasons[] = 'unclassified';
        }
        return [
            'available' => true, 'state' => 'current', 'generation' => $generation->id,
            'requested_days' => $days, 'covered_days' => max(0, intdiv($now - $since, 86400)), 'cutoff' => $since,
            'commits_examined' => $total, 'seed_commits' => count($seed), 'related' => $pairs,
            'exclusions' => $exclusions, 'reasons' => $reasons,
        ];
    }

    /**
     * Use compact traversal ordinals instead of retaining Git ids. Set union
     * reconciles concurrent edits of a rename source without double counting.
     * Bound transient storage independently of structural query allowances.
     *
     * @return array{array<string|int,array<int,true>>,int,array{bulk_commits:int,formatting_edits:int,unclassified_edits:int}}
     */
    private function contributions(HistoryGeneration $generation, int $since, RequestBudget $budget): array
    {
        $sets = [];
        $commit = null;
        $total = $rows = $bytes = 0;
        $exclusions = ['bulk_commits' => 0, 'formatting_edits' => 0, 'unclassified_edits' => 0];
        foreach ($generation->lifetimes($budget) as [$row, $name, $source]) {
            $bytes += strlen($row['path']) + strlen($row['from_path'] ?? '');
            if (++$rows > QueryBounds::MAX_NODES || $bytes > 16_777_216) {
                throw new GitOutputLimitExceeded('Coupling work limit.');
            }
            if ($row['timestamp'] >= $since) {
                if ($commit !== $row['commit_id']) {
                    $commit = $row['commit_id'];
                    ++$total;
                    if ($row['coupling'] === self::BULK) {
                        ++$exclusions['bulk_commits'];
                    }
                }
                if ($row['coupling'] === self::FORMATTING) {
                    ++$exclusions['formatting_edits'];
                } elseif ($row['coupling'] === self::UNCLASSIFIED) {
                    ++$exclusions['unclassified_edits'];
                }
                if ($name !== false && in_array($row['coupling'], [self::ELIGIBLE, self::UNCLASSIFIED], true)) {
                    $sets[$name][$total] = true;
                }
            }
            if ($source !== null && isset($sets[$source])) {
                if ($name !== false) {
                    $sets[$name] = ($sets[$name] ?? []) + $sets[$source];
                }
                unset($sets[$source]);
            }
        }
        return [$sets, $total, $exclusions];
    }

    /**
     * Intersect each other identity with the seed in time linear in the
     * total membership count. Compare fractions before the path tie-break.
     * @param array<int,true> $seed
     * @param array<string|int,array<int,true>> $sets
     * @return list<Pair>
     */
    private function pairs(array $seed, array $sets, RequestBudget $budget): array
    {
        $pairs = [];
        if (count($seed) < 3) {
            return [];
        }
        foreach ($sets as $path => $commits) {
            self::check($budget);
            $shared = count(array_intersect_key($commits, $seed));
            if ($shared < 3) {
                continue;
            }
            $union = count($seed) + count($commits) - $shared;
            $pairs[] = [
                'path' => (string) $path, 'seed_commits' => count($seed), 'related_commits' => count($commits),
                'shared_commits' => $shared, 'union_commits' => $union, 'score' => (float) $shared / $union,
            ];
        }
        usort($pairs, static function (array $a, array $b) use ($budget): int {
            self::check($budget);
            return $b['shared_commits'] * $a['union_commits'] <=> $a['shared_commits'] * $b['union_commits']
                ?: $b['shared_commits'] <=> $a['shared_commits']
                ?: strcmp($a['path'], $b['path']);
        });
        return $pairs;
    }

    /** Abandon the entire result when the parent runs out of work time. */
    private static function check(RequestBudget $budget): void
    {
        if ($budget->spent()) {
            throw new GitTimeout('Coupling request timed out.');
        }
    }
}
