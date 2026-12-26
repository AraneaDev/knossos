<?php

declare(strict_types=1);

namespace Knossos\Query\Verdict;

/**
 * What got worse and what got better between two lists of findings
 * ({@see FindingCollector}), said once per finding.
 *
 * A finding is matched by name, never by line: code that moved down its file
 * is the same finding, and so is one whose name went while the same short
 * name came. A list either side could not finish is not compared, since an
 * item missing from it says nothing.
 *
 * @phpstan-type Place array{0: string, 1: int, 2: int}
 * @phpstan-type Findings array{dead: array<string, Place>, cycles: list<list<string>>, violations: array<string, Place>, gods: array<string, Place>, long: array<string, Place>, dependents: array<string, array{0: int, 1: string, 2: int}>, partial: list<string>}
 * @phpstan-type Line array{type: string, change: string, name: string, path: string|null, line: int|null, from?: int, to?: int, members?: list<string>, removed?: bool}
 */
final class VerdictComparison
{
    /** What a function or class already over its limit gains before it counts: a tenth of its lines. */
    private const GROWTH_PERCENT = 10;

    /** What a component's dependents gain before it is said: this many files and this share. */
    private const REACH = 5;
    private const REACH_PERCENT = 25;

    private function __construct() {}

    /**
     * The lines that got worse, those that got better, and the components more files came to depend on.
     *
     * @param Findings $before
     * @param Findings $now
     * @param array<string, true> $there which of the names either list holds the graph still has
     * @param array<string, true> $marked the components marked intentional or a false positive
     * @return array{worse: list<Line>, better: list<Line>, reach: list<Line>}
     */
    public static function of(array $before, array $now, array $there, array $marked): array
    {
        $said = ['worse' => [], 'better' => [], 'reach' => []];
        $cut = array_fill_keys([...$before['partial'], ...$now['partial']], true);
        if (!isset($cut['cycles'])) {
            self::cycles($before['cycles'], $now['cycles'], $there, $marked, $said);
        }
        foreach (['violations' => 'boundary', 'gods' => 'god', 'long' => 'long', 'dead' => 'dead'] as $list => $type) {
            if (!isset($cut[$list])) {
                self::listed($type, $before[$list], $now[$list], $there, $marked, $said);
            }
        }
        if (!isset($cut['dependents'])) {
            $said['reach'] = self::reach($before['dependents'], $now['dependents'], $there);
        }

        return $said;
    }

    /**
     * One list of findings by name.
     *
     * @param array<string, Place> $before
     * @param array<string, Place> $now
     * @param array<string, true> $there
     * @param array<string, true> $marked
     * @param array{worse: list<Line>, better: list<Line>, reach: list<Line>} $said
     */
    private static function listed(string $type, array $before, array $now, array $there, array $marked, array &$said): void
    {
        $was = self::moves(array_keys($before), array_keys($now), $there);
        foreach ($now as $name => [$path, $line, $lines]) {
            $name = (string) $name;
            if (isset($marked[$name])) {
                continue;
            }
            $at = ['type' => $type, 'change' => 'new', 'name' => $name, 'path' => $path, 'line' => $line];
            $old = $before[$was[$name] ?? $name] ?? null;
            if ($old === null) {
                $said['worse'][] = $lines > 0 ? $at + ['to' => $lines] : $at;
            } elseif (self::grew($old[2], $lines)) {
                $said['worse'][] = ['change' => 'grew'] + $at + ['from' => $old[2], 'to' => $lines];
            } elseif (self::grew($lines, $old[2])) {
                $said['better'][] = ['change' => 'shrank'] + $at + ['from' => $old[2], 'to' => $lines];
            }
        }
        $kept = $now + array_fill_keys(array_values($was), true);
        foreach ($before as $name => [$path, $line]) {
            $name = (string) $name;
            if (!isset($kept[$name]) && !isset($marked[$name])) {
                $said['better'][] = ['type' => $type, 'change' => 'gone', 'name' => $name, 'path' => $path, 'line' => $line, 'removed' => !isset($there[$name])];
            }
        }
    }

    /** Whether `$to` lines is clearly more than `$from`; a list that counts no lines (0) never grows. */
    private static function grew(int $from, int $to): bool
    {
        return $from > 0 && ($to - $from) * 100 >= $from * self::GROWTH_PERCENT;
    }

    /**
     * The cycles by their members: one is new when none before shares two of its members.
     *
     * @param list<list<string>> $before
     * @param list<list<string>> $now
     * @param array<string, true> $there
     * @param array<string, true> $marked
     * @param array{worse: list<Line>, better: list<Line>, reach: list<Line>} $said
     */
    private static function cycles(array $before, array $now, array $there, array $marked, array &$said): void
    {
        $was = self::moves(array_merge([], ...$before), array_merge([], ...$now), $there);
        $old = array_map(static fn(array $members): array => array_fill_keys($members, true), $before);
        $met = [];
        foreach ($now as $members) {
            $size = 0;
            foreach ($old as $i => $held) {
                $shared = count(array_filter($members, static fn(string $m): bool => isset($held[$was[$m] ?? $m])));
                if ($shared >= 2) {
                    $met[$i] = true;
                    $size = max($size, count($held));
                }
            }
            if ($size === count($members) || self::allMarked($members, $marked)) {
                continue;
            }
            $line = self::cycle($size === 0 ? 'new' : ($size < count($members) ? 'grew' : 'shrank'), $members);
            $said[$line['change'] === 'shrank' ? 'better' : 'worse'][] = $size === 0 ? $line : $line + ['from' => $size, 'to' => count($members)];
        }
        foreach ($before as $i => $members) {
            if (!isset($met[$i]) && !self::allMarked($members, $marked)) {
                $said['better'][] = self::cycle('gone', $members) + ['removed' => array_intersect_key($there, $old[$i]) === []];
            }
        }
    }

    /**
     * A cycle's line, named by its first member.
     *
     * @param list<string> $members
     * @return Line
     */
    private static function cycle(string $change, array $members): array
    {
        sort($members, SORT_STRING);

        return ['type' => 'cycle', 'change' => $change, 'name' => $members[0], 'path' => null, 'line' => null, 'members' => $members];
    }

    /**
     * Whether every member carries a mark, as marking a whole cycle does.
     *
     * @param list<string> $members
     * @param array<string, true> $marked
     */
    private static function allMarked(array $members, array $marked): bool
    {
        return array_filter($members, static fn(string $m): bool => !isset($marked[$m])) === [];
    }

    /**
     * The components clearly more files depend on, the most gained first, one a file: a file and what it exports grow as one.
     *
     * @param array<string, array{0: int, 1: string, 2: int}> $before
     * @param array<string, array{0: int, 1: string, 2: int}> $now
     * @param array<string, true> $there
     * @return list<Line>
     */
    private static function reach(array $before, array $now, array $there): array
    {
        $was = self::moves(array_keys($before), array_keys($now), $there);
        $best = [];
        foreach ($now as $name => [$count, $path, $line]) {
            $name = (string) $name;
            $from = $before[$was[$name] ?? $name][0] ?? null;
            if ($from === null || $count - $from < self::REACH || ($count - $from) * 100 < $from * self::REACH_PERCENT) {
                continue;
            }
            $held = $best[$path] ?? null;
            // On a tie the export, which names what is used, over the file itself.
            if ($held === null || $count - $from > $held['to'] - $held['from'] || ($count - $from === $held['to'] - $held['from'] && strlen($name) > strlen($held['name']))) {
                $best[$path] = ['type' => 'dependents', 'change' => 'grew', 'name' => $name, 'path' => $path, 'line' => $line, 'from' => $from, 'to' => $count];
            }
        }
        $best = array_values($best);
        usort($best, static fn(array $a, array $b): int => [$b['to'] - $b['from'], $a['name']] <=> [$a['to'] - $a['from'], $b['name']]);

        return $best;
    }

    /**
     * The name each of `$now` had before, where it moved: one name that went and one that came, sharing their short name.
     *
     * @param list<array-key> $before
     * @param list<array-key> $now
     * @param array<string, true> $there
     * @return array<string, string>
     */
    private static function moves(array $before, array $now, array $there): array
    {
        $held = array_fill_keys($before, true);
        $still = array_fill_keys($now, true);
        $came = $went = [];
        foreach ($now as $name) {
            if (!isset($held[$name])) {
                $came[self::short((string) $name)][(string) $name] = true;
            }
        }
        foreach ($before as $name) {
            if (!isset($there[$name]) && !isset($still[$name])) {
                $went[self::short((string) $name)][(string) $name] = true;
            }
        }
        $moves = [];
        foreach ($came as $short => $names) {
            if (count($names) === 1 && count($went[$short] ?? []) === 1) {
                $moves[(string) array_key_first($names)] = (string) array_key_first($went[$short]);
            }
        }

        return $moves;
    }

    /** The last part of a name: `helper` of `src/a.ts#helper`, `run` of `App\Job::run`; of a violation (`policy|source|target`) each part's. */
    private static function short(string $name): string
    {
        return implode('|', array_map(static function (string $part): string {
            $at = strcspn(strrev($part), '#:\\/');

            return $at === 0 ? $part : substr($part, -$at);
        }, explode('|', $name)));
    }
}
