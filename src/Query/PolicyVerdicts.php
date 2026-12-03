<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;

/**
 * Which declared policies one edge breaks, and why, decided from ids alone.
 *
 * A verdict depends on nothing but the edge's kind, its source's boundaries
 * and its target's boundaries (or `@external` / `@unassigned` for a target in
 * none), so each distinct combination is judged once: on this repository's
 * graph 123k edges came to 470 combinations. The target's kind and `external`
 * flag are asked for only when it has no boundary, through `$outside`, and
 * only the first time that target is seen: for a chunk of edges at once
 * through {@see self::lookAhead()}.
 */
final class PolicyVerdicts
{
    /** @var array<string, array<int, array{id: string, from_id: string, allow: list<string>, deny: list<string>, edge_kinds: list<string>}>> the policies a source boundary set falls under, by the set's key */
    private array $applicable = [];

    /** @var array<string, list<array{0: string, 1: list<array{type: string, targets: list<string>}>}>> each judged combination's broken policies and reasons */
    private array $memo = [];

    /** @var array<string, string> `@external` or `@unassigned` for each boundary-less target seen */
    private array $outsiders = [];

    /** @var array<string, string> each member node's boundary ids, comma-joined, the key of its set */
    private array $keys = [];

    /** @var array<string, array<int, array{id: string, from_id: string, allow: list<string>, deny: list<string>, edge_kinds: list<string>}>> */
    private readonly array $governing;

    /** @var array<string, int> each boundary's place in the listing order */
    private readonly array $rank;

    /**
     * @param list<array{id: string, from_id: string, allow: list<string>, deny: list<string>, edge_kinds: list<string>}> $compiled
     * @param array<string, list<string>> $memberships each node's boundary ids, in any one order per set
     * @param list<string> $order the boundary ids in the order the check lists a component's boundaries
     * @param Closure(list<string>): array<string, string> $outside boundary-less targets' reserved names, `@external` or `@unassigned`, by id
     */
    public function __construct(array $compiled, private readonly array $memberships, array $order, private readonly Closure $outside)
    {
        $this->rank = array_flip($order);
        // Each policy under the boundary it governs, keyed by its place in the list: an edge is
        // weighed only against the policies of its source's boundaries, in the list's order.
        $governing = [];
        foreach ($compiled as $index => $policy) {
            $governing[$policy['from_id']][$index] = $policy;
        }
        $this->governing = $governing;
    }

    /**
     * Look up together the targets these edges reach that have no boundary and
     * have not been seen, for the edges a policy governs; {@see self::of()}
     * then finds them known. An id the lookup does not return is `@unassigned`,
     * as it is when looked up alone.
     *
     * @param list<array<string, mixed>> $edges rows with `source_id` and `target_id`
     */
    public function lookAhead(array $edges): void
    {
        $wanted = [];
        foreach ($edges as $edge) {
            $targetId = (string) $edge['target_id'];
            if (isset($this->memberships[$targetId]) || isset($this->outsiders[$targetId]) || isset($wanted[$targetId]) || $this->policiesOf((string) $edge['source_id']) === []) {
                continue;
            }
            $wanted[$targetId] = $targetId;
        }
        if ($wanted === []) {
            return;
        }
        $names = ($this->outside)(array_values($wanted));
        foreach ($wanted as $targetId) {
            $this->outsiders[$targetId] = $names[$targetId] ?? '@unassigned';
        }
    }

    /**
     * The policies the edge breaks, in the policy list's order, each with its reasons.
     *
     * @return list<array{0: string, 1: list<array{type: string, targets: list<string>}>}> policy id and reasons
     */
    public function of(string $kind, string $sourceId, string $targetId): array
    {
        $applicable = $this->policiesOf($sourceId);
        if ($applicable === []) {
            return [];
        }
        if (isset($this->memberships[$targetId])) {
            $targets = $this->memberships[$targetId];
            $targetKey = $this->keys[$targetId] ??= implode(',', $targets);
        } else {
            $targetKey = $this->outsiders[$targetId] ??= ($this->outside)([$targetId])[$targetId] ?? '@unassigned';
            $targets = [$targetKey];
        }

        return $this->memo[$kind . "\0" . $this->keys[$sourceId] . "\0" . $targetKey] ??= $this->judge($applicable, $kind, $this->memberships[$sourceId], $targets);
    }

    /**
     * The policies governing the node's boundaries, judged once per distinct boundary set.
     *
     * @return array<int, array{id: string, from_id: string, allow: list<string>, deny: list<string>, edge_kinds: list<string>}>
     */
    private function policiesOf(string $sourceId): array
    {
        $sourceKey = $this->keys[$sourceId] ??= implode(',', $this->memberships[$sourceId] ?? []);

        return $this->applicable[$sourceKey] ??= $this->applicableTo($this->memberships[$sourceId] ?? []);
    }

    /**
     * The policies governing any of these boundaries, in the list's order.
     *
     * @param list<string> $boundaryIds
     * @return array<int, array{id: string, from_id: string, allow: list<string>, deny: list<string>, edge_kinds: list<string>}>
     */
    private function applicableTo(array $boundaryIds): array
    {
        $applicable = [];
        foreach ($boundaryIds as $boundaryId) {
            $applicable += $this->governing[$boundaryId] ?? [];
        }
        ksort($applicable);

        return $applicable;
    }

    /**
     * The policies one combination breaks, with their reasons, in the policy list's order.
     *
     * @param array<int, array{id: string, from_id: string, allow: list<string>, deny: list<string>, edge_kinds: list<string>}> $applicable
     * @param list<string> $sourceBoundaryIds
     * @param list<string> $effectiveTargets
     * @return list<array{0: string, 1: list<array{type: string, targets: list<string>}>}>
     */
    private function judge(array $applicable, string $kind, array $sourceBoundaryIds, array $effectiveTargets): array
    {
        // A reason names the targets in the order the record lists the target's boundaries.
        usort($effectiveTargets, fn(string $a, string $b): int => ($this->rank[$a] ?? PHP_INT_MAX) <=> ($this->rank[$b] ?? PHP_INT_MAX));
        $broken = [];
        foreach ($applicable as $policy) {
            $reasons = self::violationReasons($policy, $kind, $sourceBoundaryIds, $effectiveTargets);
            if ($reasons !== []) {
                $broken[] = [$policy['id'], $reasons];
            }
        }

        return $broken;
    }

    /**
     * Why one edge breaks one policy: a denied target it reaches, or a target
     * outside an allow list (an edge within the policy's own boundary is always
     * allowed). Empty when the policy does not govern the edge or it complies.
     *
     * @param array{id: string, from_id: string, allow: list<string>, deny: list<string>, edge_kinds: list<string>} $policy
     * @param list<string> $sourceBoundaryIds
     * @param list<string> $effectiveTargets the target's boundary ids, else `@external` or `@unassigned`
     * @return list<array{type: string, targets: list<string>}>
     */
    private static function violationReasons(array $policy, string $edgeKind, array $sourceBoundaryIds, array $effectiveTargets): array
    {
        if (!in_array($policy['from_id'], $sourceBoundaryIds, true) || !in_array($edgeKind, $policy['edge_kinds'], true)) {
            return [];
        }
        $reasons = [];
        $denied = array_values(array_intersect($effectiveTargets, $policy['deny']));
        if ($denied !== []) {
            $reasons[] = ['type' => 'denied_target', 'targets' => $denied];
        }
        $internal = in_array($policy['from_id'], $effectiveTargets, true);
        if ($policy['allow'] !== [] && !$internal && array_intersect($effectiveTargets, $policy['allow']) === []) {
            $reasons[] = ['type' => 'target_not_allowed', 'targets' => $effectiveTargets];
        }

        return $reasons;
    }
}
