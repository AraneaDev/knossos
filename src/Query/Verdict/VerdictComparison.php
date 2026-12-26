<?php

declare(strict_types=1);

namespace Knossos\Query\Verdict;

/**
 * What got worse and what got better between two lists of findings
 * ({@see FindingCollector}), said once per finding.
 *
 * A finding is matched by name, never by line: code that moved down its file
 * is the same finding. One whose name left the graph while a like one came is
 * the same finding renamed or moved: a missing line is better than one that
 * says finished work was thrown away and begun again. A list either side
 * could not finish, or read with other settings, is not compared, since an
 * item missing from it says nothing.
 *
 * @phpstan-type Place array{0: string, 1: int, 2: int, 3?: bool}
 * @phpstan-type Findings array{maybe: list<string>, settings: array<string, string>, dead: array<string, Place>, cycles: list<list<string>>, violations: array<string, Place>, gods: array<string, Place>, long: array<string, Place>, dependents: array<string, array{0: int, 1: string, 2: int}>, partial: list<string>}
 * @phpstan-type Line array{type: string, change: string, name: string, path: string|null, line: int|null, from?: int, to?: int, members?: list<string>, removed?: bool, tests?: bool}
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
     * @param array<string, true> $marked the components marked intentional, a false positive or confirmed dead
     * @param array<string, true> $meantLong the ones whose length is marked as meant
     * @return array{worse: list<Line>, better: list<Line>, reach: list<Line>}
     */
    public static function of(array $before, array $now, array $there, array $marked, array $meantLong = []): array
    {
        $said = ['worse' => [], 'better' => [], 'reach' => []];
        $cut = array_fill_keys(self::uncompared($before, $now), true);
        if (!isset($cut['cycles'])) {
            self::cycles($before['cycles'], $now['cycles'], $there, $marked, $said);
        }
        foreach (['violations' => 'boundary', 'gods' => 'god', 'long' => 'long', 'dead' => 'dead'] as $list => $type) {
            if (!isset($cut[$list])) {
                $silent = $type === 'dead' ? [array_fill_keys($before['maybe'], true), array_fill_keys($now['maybe'], true)] : [[], []];
                self::listed($type, $before[$list], $now[$list], $there, $type === 'long' ? $marked + $meantLong : $marked, $silent, $said);
            }
        }
        if (!isset($cut['dependents'])) {
            $said['reach'] = self::reach($before['dependents'], $now['dependents'], $marked);
        }

        return $said;
    }

    /**
     * The lists that say nothing: one either side cut short, or read with other settings than the other.
     *
     * @param Findings $before
     * @param Findings $now
     * @return list<string>
     */
    public static function uncompared(array $before, array $now): array
    {
        $changed = array_keys(array_diff_assoc($now['settings'], $before['settings']));

        return array_values(array_unique([...$before['partial'], ...$now['partial'], ...$changed]));
    }

    /**
     * One list of findings by name.
     *
     * @param array<string, Place> $before
     * @param array<string, Place> $now
     * @param array<string, true> $there
     * @param array<string, true> $marked
     * @param array{0: array<string, true>, 1: array<string, true>} $silent the names either side is not sure enough of to list
     * @param array{worse: list<Line>, better: list<Line>, reach: list<Line>} $said
     */
    private static function listed(string $type, array $before, array $now, array $there, array $marked, array $silent, array &$said): void
    {
        $was = self::renamed($type, $before, $now, $there);
        foreach ($now as $name => $place) {
            [$path, $line, $lines] = $place;
            $name = (string) $name;
            if (isset($silent[0][$name]) || self::isMarked($type, $name, $marked)) {
                continue;
            }
            $at = ['type' => $type, 'change' => 'new', 'name' => $name, 'path' => $path, 'line' => $line];
            $old = $before[$was[$name] ?? $name] ?? null;
            if ($old === null) {
                $said['worse'][] = $at + ($lines > 0 ? ['to' => $lines] : []) + (($place[3] ?? false) ? ['tests' => true] : []);
            } elseif (self::grew($old[2], $lines)) {
                $said['worse'][] = ['change' => 'grew'] + $at + ['from' => $old[2], 'to' => $lines];
            } elseif (self::grew($lines, $old[2])) {
                $said['better'][] = ['change' => 'shrank'] + $at + ['from' => $old[2], 'to' => $lines];
            }
        }
        $kept = $now + array_fill_keys(array_values($was), true);
        foreach ($before as $name => [$path, $line]) {
            $name = (string) $name;
            if (!isset($kept[$name]) && !isset($silent[1][$name]) && !self::isMarked($type, $name, $marked)) {
                $said['better'][] = ['type' => $type, 'change' => 'gone', 'name' => $name, 'path' => $path, 'line' => $line, 'removed' => self::left($type, $name, $there)];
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
        $known = array_fill_keys(array_merge([], ...$before), true);
        $met = [];
        foreach ($now as $members) {
            $size = 0;
            foreach ($old as $i => $held) {
                $shared = count(array_filter($members, static fn(string $m): bool => isset($held[$was[$m] ?? $m])));
                if ($shared === 1) {
                    // A member renamed, and its file with it, is known only by the place it left in the same cycle.
                    $shared += min(
                        count(array_diff_key($held, $there)),
                        count(array_filter($members, static fn(string $m): bool => !isset($held[$m]) && !isset($was[$m]) && !isset($known[$m]))),
                    );
                }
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
     * @param array<string, true> $marked
     * @return list<Line>
     */
    private static function reach(array $before, array $now, array $marked): array
    {
        $best = [];
        foreach ($now as $name => [$count, $path, $line]) {
            $name = (string) $name;
            $from = $before[$name][0] ?? null;
            if ($from === null || isset($marked[$name]) || $count - $from < self::REACH || ($count - $from) * 100 < $from * self::REACH_PERCENT) {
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
     * The name each new finding had before, where it was renamed or moved: a
     * finding whose code left the graph, and one that came with the same short
     * name, in the same file, or as long.
     *
     * @param array<string, Place> $before
     * @param array<string, Place> $now
     * @param array<string, true> $there
     * @return array<string, string>
     */
    private static function renamed(string $type, array $before, array $now, array $there): array
    {
        $came = array_diff_key($now, $before);
        $went = array_filter(array_diff_key($before, $now), static fn(int|string $name): bool => self::left($type, (string) $name, $there), ARRAY_FILTER_USE_KEY);
        $file = static fn(string $name, array $place): bool => $name === $place[0];
        $alike = [
            static fn(string $a, array $from, string $b, array $to): bool => self::short($a) === self::short($b) && self::near($from[2], $to[2], 50),
            static fn(string $a, array $from, string $b, array $to): bool => self::near($from[2], $to[2], 25)
                && ($from[0] === $to[0] || ($file($a, $from) && $file($b, $to) && dirname($from[0]) === dirname($to[0])))
                && ($type !== 'boundary' || strtok($a, '|') === strtok($b, '|')),
            static fn(string $a, array $from, string $b, array $to): bool => $from[2] > 0 && self::near($from[2], $to[2], 5),
        ];
        $was = [];
        foreach ($alike as $same) {
            foreach ($came as $name => $to) {
                foreach ($went as $old => $from) {
                    if ($same((string) $old, $from, (string) $name, $to)) {
                        $was[(string) $name] = (string) $old;
                        unset($came[$name], $went[$old]);
                        break;
                    }
                }
            }
        }

        return $was;
    }

    /** Whether two lengths differ by at most this share of the larger; a list that counts none always does. */
    private static function near(int $from, int $to, int $percent): bool
    {
        return abs($to - $from) * 100 <= max($from, $to) * $percent;
    }

    /**
     * Whether the code of a finding is no longer in the graph; of a violation, that of either end.
     *
     * @param array<string, true> $there
     */
    private static function left(string $type, string $name, array $there): bool
    {
        return array_filter(self::components($type, $name), static fn(string $part): bool => !isset($there[$part])) !== [];
    }

    /**
     * Whether a person or a model marked it; of a violation, either end.
     *
     * @param array<string, true> $marked
     */
    private static function isMarked(string $type, string $name, array $marked): bool
    {
        return array_filter(self::components($type, $name), static fn(string $part): bool => isset($marked[$part])) !== [];
    }

    /**
     * The components a finding is about: a violation (`policy|source|target`) has two.
     *
     * @return list<string>
     */
    private static function components(string $type, string $name): array
    {
        return $type === 'boundary' ? array_slice(explode('|', $name), 1) : [$name];
    }

    /**
     * The name each cycle member had before, where it moved: one that went and one that came, sharing their short name.
     *
     * @param list<string> $before
     * @param list<string> $now
     * @param array<string, true> $there
     * @return array<string, string>
     */
    private static function moves(array $before, array $now, array $there): array
    {
        $went = [];
        foreach (array_unique(array_diff($before, $now)) as $name) {
            if (!isset($there[$name])) {
                $went[self::short($name)][] = $name;
            }
        }
        $moves = [];
        foreach (array_unique(array_diff($now, $before)) as $name) {
            $short = self::short($name);
            if (($went[$short] ?? []) !== []) {
                $moves[$name] = array_shift($went[$short]);
            }
        }

        return $moves;
    }

    /** The last part of a name: `helper` of `src/a.ts#helper`, `run` of `App\Job::run` and of `pkg.job.run`; of a violation each part's. */
    private static function short(string $name): string
    {
        return implode('|', array_map(static function (string $part): string {
            // A dot parts a Python name, and only ends a file's.
            $file = preg_match('/\.(?:php|pyi?|[cm]?[jt]sx?|rs|vue|svelte)$/', $part) === 1;
            $at = strcspn(strrev($part), $file ? '#:\\/' : '#:\\/.');

            return $at === 0 ? $part : substr($part, -$at);
        }, explode('|', $name)));
    }
}
