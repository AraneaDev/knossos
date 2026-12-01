<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;

/**
 * Which of a graph's cycles are new against a baseline, and how they are
 * listed: the one rule the quality gate counts by and the branch comparison
 * lists by, over the cycles {@see SnapshotMetrics} finds.
 */
final class NewCycles
{
    private function __construct() {}

    /**
     * The baseline's components a cycle member could be told apart from after a
     * move: every identity key sharing a cycle member's
     * {@see RenameMatching::moveSignature()}, by that signature.
     *
     * {@see self::of()} needs no more of the baseline than this to
     * decide whether a moved member's source is unique and gone.
     *
     * @param array<string, int> $cycleOf a cycle index ({@see SnapshotMetrics::cycleIndex()})
     * @param iterable<string> $keys every identity key of the same graph
     * @return array<string, list<string>>
     */
    public static function kin(array $cycleOf, iterable $keys): array
    {
        $signatures = [];
        foreach (array_keys($cycleOf) as $key) {
            $signatures[RenameMatching::moveSignature((string) $key)] = true;
        }
        $kin = [];
        foreach ($keys as $key) {
            $signature = RenameMatching::moveSignature($key);
            if (isset($signatures[$signature])) {
                $kin[$signature][] = $key;
            }
        }
        return $kin;
    }

    /**
     * The active graph's cycles that are new: a cycle is new unless all its
     * members (by identity key) were in one baseline cycle.
     *
     * A member that only moved counts as the baseline component it moved
     * from, so a refactor that moves a recursion to another module is not a
     * new cycle. A member moved when its key is absent from the baseline, the
     * key of exactly one baseline component of the same
     * {@see RenameMatching::moveSignature()} is absent from the active graph,
     * and no other active component of that signature is new
     * ({@see RenameMatching::uniquePairs()}, unique on both sides). A
     * component present in both graphs keeps its identity, and a cycle that
     * gained a new member or joined two baseline cycles is still new.
     *
     * The quality gate counts these and the branch comparison lists them, so
     * the two agree on what a new cycle is. A count difference, which the gate
     * used before, read 0 when two cycles merged into one or when one cycle
     * was broken while another was made.
     *
     * @param array<string, int> $baseCycleOf the baseline's cycle index ({@see SnapshotMetrics::cycleIndex()})
     * @param list<list<string>> $afterSccs the active graph's strongly connected components
     * @param array<string, string> $keysNow the active graph's identity keys by id
     * @param array<string, list<string>> $baseCycleKin the baseline's {@see self::kin()}; none follows no move
     * @return list<list<string>> each new cycle's member ids
     */
    public static function of(array $baseCycleOf, array $afterSccs, array $keysNow, array $baseCycleKin = []): array
    {
        $movedFrom = self::movedFrom($baseCycleKin, $keysNow);
        $new = [];
        foreach ($afterSccs as $members) {
            if (count($members) < 2) {
                continue;
            }
            $old = array_unique(array_map(static function (string $member) use ($baseCycleOf, $keysNow, $movedFrom): int {
                $key = $keysNow[$member];
                return $baseCycleOf[$movedFrom[$key] ?? $key] ?? -1;
            }, $members));
            if (count($old) > 1 || $old[array_key_first($old)] < 0) {
                $new[] = $members;
            }
        }

        return $new;
    }

    /**
     * The baseline key each active key moved from, for the signatures a
     * baseline cycle member has: removed and added are the keys of that
     * signature present in one graph only.
     *
     * @param array<string, list<string>> $baseCycleKin
     * @param array<string, string> $keysNow
     * @return array<string, string> baseline keys by active key
     */
    private static function movedFrom(array $baseCycleKin, array $keysNow): array
    {
        if ($baseCycleKin === []) {
            return [];
        }
        $nowKin = self::kin(array_fill_keys(array_merge(...array_values($baseCycleKin)), 0), $keysNow);
        $removed = [];
        $added = [];
        foreach ($baseCycleKin as $signature => $was) {
            $now = $nowKin[$signature] ?? [];
            $removed += array_fill_keys(array_diff($was, $now), $signature);
            $added += array_fill_keys(array_diff($now, $was), $signature);
        }
        return array_flip(RenameMatching::uniquePairs($removed, $added, true));
    }

    /**
     * New cycles as the gate and the branch comparison list them: largest
     * first, each with its size and its first `$limit` members by full name.
     *
     * @param list<list<string>> $cycles member ids ({@see self::of()})
     * @param array<string, array{canonical_name: string}> $nodes {@see SnapshotMetrics::placedNodes()}
     * @param array<string, string> $keys identity keys by id
     * @param Closure(string): array<string, mixed> $item how a member is listed
     * @return list<array{size: int, members: list<array<string, mixed>>}>
     */
    public static function named(array $cycles, array $nodes, array $keys, Closure $item, int $limit): array
    {
        $named = [];
        foreach ($cycles as $members) {
            usort($members, static fn(string $a, string $b): int => [$nodes[$a]['canonical_name'], $keys[$a]] <=> [$nodes[$b]['canonical_name'], $keys[$b]]);
            $named[] = ['size' => count($members), 'members' => array_map($item, array_slice($members, 0, $limit))];
        }
        usort($named, static fn(array $a, array $b): int => [$b['size'], $a['members'][0]['canonical_name']] <=> [$a['size'], $b['members'][0]['canonical_name']]);

        return $named;
    }
}
