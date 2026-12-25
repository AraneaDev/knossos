<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Query\GodClasses\GodClassSnapshot;
use Knossos\Scanner\Protocol\DeferredImportEdge;
use Knossos\Scanner\Protocol\ErasedTypeEdge;
use Knossos\Scanner\Protocol\NameStringEdge;
use Knossos\Store\SharedNodeKinds;

/**
 * The figures a snapshot's graph yields for the quality gate, the branch
 * comparison and the trends: reportable components, degree, cycles,
 * diagnostics and unreferenced candidates, computed from the facts alone.
 *
 * Nothing here reads the database; every figure is a function of the facts
 * a caller hands in, which is what lets {@see SnapshotMetricsCache} keep the
 * figures of a retained archive for as long as the archive and this code
 * are unchanged. It extends the query base for the shared edge-kind sets and
 * cycle search, so these figures and `dependency_cycles` agree on both.
 */
final readonly class SnapshotMetrics extends AbstractArchitectureQueryService
{
    /** Relationships by which a type takes on another type's members. */
    private const CONTRACT_EDGE_KINDS = ['implements', 'extends', 'uses_trait'];

    /**
     * A snapshot's fact counts and quality metrics, as a trend reports them.
     *
     * @param array<string, list<array<string, mixed>>> $facts
     * @return array{counts: array<string, int>, metrics: array<string, int>}
     */
    public function snapshotFigures(array $facts): array
    {
        return [
            'counts' => [
                'components' => count($facts['nodes'] ?? []), 'relationships' => count($facts['edges'] ?? []),
                'roles' => count($facts['classifications'] ?? []), 'boundaries' => count($facts['boundaries'] ?? []),
                'diagnostics' => count($facts['diagnostics'] ?? []),
            ],
            'metrics' => self::qualityMetrics($this->snapshotAnalysis($facts)),
        ];
    }

    /**
     * What a branch comparison asks of the base graph, by identity key (see
     * {@see self::identityKeys()}): its impact edges (`source\0target`), the cycle each member of one was in,
     * the components a cycle member could have moved to ({@see NewCycles::kin()}),
     * how many reportable components depended on each one, and the
     * unreferenced candidates.
     *
     * @param array<string, list<array<string, mixed>>> $facts
     * @return array{edges: array<string, true>, cycle_of: array<string, int>, cycle_kin: array<string, list<string>>, in: array<string, int>, dead: array<string, true>}
     */
    public function baseFigures(array $facts): array
    {
        $before = $this->snapshotAnalysis($facts);
        $names = self::identityKeys($facts);
        unset($facts);
        $cycleOf = self::cycleIndex($before['sccs'], $names);

        return [
            'edges' => self::edgePairs($before['adjacency'], $names),
            'cycle_of' => $cycleOf,
            'cycle_kin' => NewCycles::kin($cycleOf, $names),
            'in' => self::inDegrees($before, $names),
            'dead' => array_fill_keys(array_map(static fn(string $id): string => $names[$id], $before['unreferenced']), true),
        ];
    }

    /**
     * What the quality gate compares of one graph: its metrics, its public
     * surface, which cycle each cycle member is in (by identity key) and the
     * components a member could have moved to, and, given the baseline's
     * figures, how many of its cycles are new. Its classes are measured, not
     * judged ({@see GodClassSnapshot}), and only without `$base`: the gate compares
     * those of the active graph itself, before this.
     *
     * @param array<string, list<array<string, mixed>>> $facts
     * @param array{cycle_of: array<string, int>, cycle_kin: array<string, list<string>>}|null $base the baseline's figures, for the active graph
     * @return array{metrics: array<string, int>, surface: array<string, true>, cycle_of: array<string, int>, cycle_kin: array<string, list<string>>, god_classes: array<string, int>, new_cycles: list<array{size: int, members: list<array<string, mixed>>}>}
     */
    public function gateFigures(array $facts, ?array $base = null, ?int $deadline = null): array
    {
        $analysis = $this->snapshotAnalysis($facts, $deadline);
        $keys = self::identityKeys($facts);
        $cycleOf = self::cycleIndex($analysis['sccs'], $keys);
        $new = $base === null ? [] : NewCycles::of($base['cycle_of'], $analysis['sccs'], $keys, $base['cycle_kin']);
        $nodes = $new === [] ? [] : self::placedNodes($facts);

        $this->checkTime($deadline);
        $metrics = self::qualityMetrics($analysis);
        $reportable = $analysis['reportable'];
        // The graph's edges both ways are the largest thing held, and nothing below reads them.
        unset($analysis);

        return [
            'god_classes' => $base === null ? GodClassSnapshot::byKey(GodClassSnapshot::measures($facts, $reportable), $keys) : [],
            'metrics' => $metrics, 'surface' => self::surfaceIds($facts),
            'cycle_of' => $cycleOf, 'cycle_kin' => NewCycles::kin($cycleOf, $keys),
            'new_cycles' => NewCycles::named($new, $nodes, $keys, static fn(string $id): array => $nodes[$id], 20),
        ];
    }

    /**
     * The packed measures of one graph's classes, by identity key.
     *
     * @param array<string, list<array<string, mixed>>> $facts
     * @return array<string, int>
     */
    public function classMeasures(array $facts, ?int $deadline = null): array
    {
        $measures = GodClassSnapshot::measures($facts, $this->reportable($facts, $this->snapshotRoles($facts), $deadline));

        return GodClassSnapshot::byKey($measures, self::identityKeys($facts));
    }

    /**
     * One snapshot's graph read for the gate and the branch comparison: the
     * reportable components, each one's degree among them and its impact
     * edges both ways, the strongly connected components, the diagnostics by
     * severity, and the unreferenced candidates the gate counts.
     *
     * @param array<string, list<array<string, mixed>>> $facts
     * @return array{reportable: array<string, true>, degree: array<string, int>, adjacency: array<string, list<string>>, reverse: array<string, list<string>>, sccs: list<list<string>>, errors: int, warnings: int, unreferenced: list<string>}
     */
    public function snapshotAnalysis(array $facts, ?int $deadline = null): array
    {
        $deadline ??= $this->budget?->deadline(GraphSizedBudget::MAX_MS);
        $this->checkTime($deadline);
        if ($this->budget?->charge('nodes', count($facts['nodes'] ?? [])) === false) {
            throw new MetricsLimit('node_limit');
        }
        if ($this->budget?->charge('edges', count($facts['edges'] ?? [])) === false) {
            throw new MetricsLimit('edge_limit');
        }
        $roles = $this->snapshotRoles($facts);
        $reportable = $this->reportable($facts, $roles, $deadline);
        $graph = $this->graphIndex($facts, $reportable, $deadline);
        $errors = $warnings = 0;
        foreach ($facts['diagnostics'] ?? [] as $diagnostic) {
            $errors += $diagnostic['severity'] === 'error' ? 1 : 0;
            $warnings += $diagnostic['severity'] === 'warning' ? 1 : 0;
        }

        return ['reportable' => $reportable, 'degree' => $graph['degree'], 'adjacency' => $graph['adjacency'], 'reverse' => $graph['reverse'],
            'sccs' => $this->cycles($facts, $graph, $deadline), 'errors' => $errors, 'warnings' => $warnings,
            'unreferenced' => $this->unreferenced($facts, $roles, $reportable, $graph)];
    }

    /**
     * The components the figures are about. Hub scope: vendor code and test
     * code are not this architecture.
     *
     * @param array<string, list<array<string, mixed>>> $facts
     * @param array<string, list<string>> $roles
     * @return array<string, true>
     */
    private function reportable(array $facts, array $roles, ?int $deadline): array
    {
        $reportable = [];
        foreach ($facts['nodes'] ?? [] as $index => $node) {
            if ($index % 256 === 0) {
                $this->checkTime($deadline);
            }
            if (!ReportableComponent::isExternal((string) $node['kind'], $node['origin'] ?? null)
                && !ReportableComponent::isTest($roles[$node['id']] ?? [])) {
                $reportable[$node['id']] = true;
            }
        }

        return $reportable;
    }

    /**
     * The snapshot's edges indexed for the analysis: impact adjacency both
     * ways, each component's degree among the reportable ones, which type
     * holds each member and which contracts each type carries, and the
     * erased type-only imports per pair.
     *
     * @param array<string, list<array<string, mixed>>> $facts
     * @param array<string, true> $reportable
     * @return array{adjacency: array<string, list<string>>, reverse: array<string, list<string>>, degree: array<string, int>, members: array<string, list<string>>, contracts: array<string, list<string>>, inheritance_in_degree: array<string, int>, erased: array<string, array<string, int>>, declaring_type: array<string, string>}
     */
    private function graphIndex(array $facts, array $reportable, ?int $deadline): array
    {
        $nodes = array_fill_keys(array_column($facts['nodes'] ?? [], 'id'), true);
        $adjacency = $reverse = [];
        $degree = array_fill_keys(array_keys($nodes), 0);
        foreach (array_keys($nodes) as $id) {
            $adjacency[$id] = $reverse[$id] = [];
        }
        // `contains` is not an impact relationship, so it never contributes a
        // degree, but it is what says which type a method belongs to — needed
        // below to tell a contract member from an orphan.
        $members = $contracts = $inheritanceInDegree = [];
        // Erased type-only imports, deferred imports and re-export facade
        // edges, counted per pair: they stay in the adjacency (reachability,
        // degrees, crossings) but not in the cycle search, as in
        // dependency_cycles by default.
        $erased = [];
        $facades = ReExportFacades::fromFacts($facts);
        foreach ($facts['edges'] ?? [] as $index => $edge) {
            if ($index % 256 === 0) {
                $this->checkTime($deadline);
            }
            if (!isset($nodes[$edge['source_id']], $nodes[$edge['target_id']])) {
                continue;
            }
            if ($edge['kind'] === 'contains') {
                $members[$edge['source_id']][] = $edge['target_id'];
            }
            if (in_array($edge['kind'], self::CONTRACT_EDGE_KINDS, true)) {
                $contracts[$edge['source_id']][] = $edge['target_id'];
                $inheritanceInDegree[$edge['target_id']] = ($inheritanceInDegree[$edge['target_id']] ?? 0) + 1;
            }
            if (!in_array($edge['kind'], self::IMPACT_EDGE_KINDS, true)) {
                continue;
            }
            $adjacency[$edge['source_id']][] = $edge['target_id'];
            $reverse[$edge['target_id']][] = $edge['source_id'];
            if (ErasedTypeEdge::matches($edge) || DeferredImportEdge::matches($edge) || NameStringEdge::matches($edge) || $facades->isFacadeEdge((string) $edge['kind'], (string) $edge['source_id'], (string) $edge['target_id'])) {
                $erased[$edge['source_id']][$edge['target_id']] = ($erased[$edge['source_id']][$edge['target_id']] ?? 0) + 1;
            }
            // Only a relationship between two reportable components is part of
            // the architecture this degree describes. Excluding test and vendor
            // components from BEING hubs was not enough on its own: a test
            // referencing a production hub still raised that hub's degree, so a
            // commit that only added tests spent hub_degree_growth it had no way
            // to reclaim, which is the failure the scope comment above exists to
            // prevent. Found by running this gate against Knossos itself, where
            // adding twenty-five test files moved the budget by 57.
            //
            // Reachability is deliberately left alone: $adjacency and $reverse
            // still record the edge, so a component a test references stays
            // referenced rather than becoming an unreferenced candidate.
            if (isset($reportable[$edge['source_id']], $reportable[$edge['target_id']])) {
                ++$degree[$edge['source_id']];
                ++$degree[$edge['target_id']];
            }
        }
        $declaringType = [];
        foreach ($members as $type => $held) {
            foreach ($held as $member) {
                $declaringType[$member] = $type;
            }
        }

        return ['adjacency' => $adjacency, 'reverse' => $reverse, 'degree' => $degree, 'members' => $members, 'contracts' => $contracts,
            'inheritance_in_degree' => $inheritanceInDegree, 'erased' => $erased, 'declaring_type' => $declaringType];
    }

    /**
     * The strongly connected components the gate counts as cycles, found
     * without the erased type-only edges and the re-export facade edges.
     *
     * @param array<string, list<array<string, mixed>>> $facts
     * @param array{adjacency: array<string, list<string>>, reverse: array<string, list<string>>, erased: array<string, array<string, int>>, declaring_type: array<string, string>} $graph
     * @return list<list<string>>
     */
    private function cycles(array $facts, array $graph, ?int $deadline): array
    {
        // Self-loops are ordinary recursion, not architectural cycles;
        // dependency_cycles excludes them by default, so mirror that here.
        $this->checkTime($deadline);
        [$forward, $reverse] = $graph['erased'] === []
            ? [$graph['adjacency'], $graph['reverse']]
            : self::withoutErased($graph['adjacency'], $graph['erased']);
        $scan = $this->stronglyConnectedComponents($forward, $reverse, $deadline);
        if ($scan['timed_out']) {
            throw new MetricsLimit('time_limit');
        }
        $this->checkTime($deadline);
        $sccs = $scan['components'];
        // Recursion inside one type is not an architectural cycle either; as in dependency_cycles.
        $kinds = array_column($facts['nodes'] ?? [], 'kind', 'id');
        $typeOf = array_filter($graph['declaring_type'], static fn(string $type): bool => in_array($kinds[$type] ?? null, OneTypeCycles::TYPE_KINDS, true));

        return array_values(array_filter($sccs, static fn(array $component): bool => !OneTypeCycles::withinOneType(array_values($component), $typeOf)));
    }

    /**
     * The unreferenced candidates the gate counts.
     *
     * Counts only the declaration kinds architecture_health treats as
     * dead-code candidates, and only the components it reports on at all —
     * see ReportableComponent for why counting the rest made this budget
     * unusable rather than merely imprecise. Health layers further,
     * database-backed exclusions on top (inherited and contract members,
     * annotations, suppressions), so among components with NO inbound edge
     * this count is the larger of the two by design; what it may not do is
     * count a component health drops for a reason this loop can see for
     * itself, which is why both ask
     * {@see ReportableComponent::graphLocalExclusion()}.
     *
     * Health also reports a class this budget deliberately does not charge
     * for: a component reached only from test code is `test_only` there and
     * referenced here. It is worth deleting, but it is not a regression the
     * way a newly orphaned component is, and a budget that moved when a
     * caller was replaced by a test would punish the wrong change.
     *
     * @param array<string, list<array<string, mixed>>> $facts
     * @param array<string, list<string>> $roles
     * @param array<string, true> $reportable
     * @param array{reverse: array<string, list<string>>, members: array<string, list<string>>, contracts: array<string, list<string>>, inheritance_in_degree: array<string, int>, declaring_type: array<string, string>} $graph
     * @return list<string>
     */
    private function unreferenced(array $facts, array $roles, array $reportable, array $graph): array
    {
        $displayNames = [];
        foreach ($facts['nodes'] ?? [] as $node) {
            $displayNames[$node['id']] = (string) $node['display_name'];
        }
        $candidateKinds = ['class', 'interface', 'trait', 'enum', 'function', 'method', 'module'];
        $unreferenced = [];
        foreach ($facts['nodes'] ?? [] as $node) {
            if (($graph['reverse'][$node['id']] ?? []) !== [] || !isset($reportable[$node['id']])) {
                continue;
            }
            if (!in_array($node['kind'], $candidateKinds, true)) {
                continue;
            }
            // A runtime-invoked lifecycle method has no inbound edge by
            // construction, and neither has anything the shared exclusions
            // name, so counting it would charge the budget for something no
            // maintainer can act on.
            if (ReportableComponent::isRuntimeLifecycleMethod((string) $node['kind'], (string) $node['display_name'])
                || ReportableComponent::graphLocalExclusion($node, $roles[$node['id']] ?? []) !== null) {
                continue;
            }
            if ($this->isContractMemberOfUsedType($node, $graph['declaring_type'], $graph['contracts'], $graph['members'], $displayNames, $graph['reverse'], $graph['inheritance_in_degree'])) {
                continue;
            }
            $unreferenced[] = (string) $node['id'];
        }

        return $unreferenced;
    }

    /**
     * Which cycle each member of a cycle is in, by identity key.
     *
     * @param list<list<string>> $sccs
     * @param array<string, string> $keys identity keys by id
     * @return array<string, int>
     */
    private static function cycleIndex(array $sccs, array $keys): array
    {
        $cycleOf = [];
        foreach ($sccs as $index => $members) {
            if (count($members) > 1) {
                foreach ($members as $member) {
                    $cycleOf[$keys[$member]] = $index;
                }
            }
        }

        return $cycleOf;
    }

    /**
     * Each node's identity across two graphs, by id: `language\0kind\0canonical_name`.
     *
     * This is the tuple a node id is a hash of ({@see \Knossos\Store\StableId::symbol()},
     * with the project), so it names the same component across two graphs
     * that the id does, and can be printed and compared without the hash.
     * The defect it replaces was keying by the full name alone: a module and
     * a package, or a class and a function, can share one, and keying by it
     * merged two components into one in every comparison.
     *
     * @param array<string, list<array<string, mixed>>> $facts
     * @return array<string, string>
     */
    public static function identityKeys(array $facts): array
    {
        $keys = [];
        foreach ($facts['nodes'] ?? [] as $node) {
            $keys[(string) $node['id']] = (string) ($node['language'] ?? '') . "\0" . (string) $node['kind'] . "\0" . (string) $node['canonical_name'];
        }
        return $keys;
    }

    /**
     * Each node as the pane opens it, by id: its shown and full name, kind, file and line.
     *
     * @param array<string, list<array<string, mixed>>> $facts
     * @return array<string, array{name: string, canonical_name: string, kind: string, path: string|null, line: int|null}>
     */
    public static function placedNodes(array $facts): array
    {
        $paths = [];
        foreach ($facts['files'] ?? [] as $file) {
            $paths[(string) $file['id']] = (string) $file['relative_path'];
        }
        $nodes = [];
        foreach ($facts['nodes'] ?? [] as $node) {
            $nodes[(string) $node['id']] = [
                'name' => (string) $node['display_name'], 'canonical_name' => (string) $node['canonical_name'], 'kind' => (string) $node['kind'],
                'path' => SharedNodeKinds::isSharedByDesign((string) $node['kind']) ? null : ($paths[(string) ($node['file_id'] ?? '')] ?? null), 'line' => isset($node['start_line']) ? (int) $node['start_line'] : null,
            ];
        }
        return $nodes;
    }

    /**
     * The impact edges as pairs of identity keys, `source\0target`.
     *
     * @param array<string, list<string>> $adjacency
     * @param array<string, string> $names
     * @return array<string, true>
     */
    private static function edgePairs(array $adjacency, array $names): array
    {
        $pairs = [];
        foreach ($adjacency as $source => $targets) {
            foreach ($targets as $target) {
                $pairs[$names[$source] . "\0" . $names[$target]] = true;
            }
        }
        return $pairs;
    }

    /**
     * How many reportable components depend on each reportable one, by identity key.
     *
     * @param array{reportable: array<string, true>, reverse: array<string, list<string>>} $analysis
     * @param array<string, string> $names
     * @return array<string, int>
     */
    public static function inDegrees(array $analysis, array $names): array
    {
        $degrees = [];
        foreach ($analysis['reverse'] as $target => $sources) {
            if (isset($analysis['reportable'][$target])) {
                $degrees[$names[$target]] = count(array_filter(array_unique($sources), static fn(string $s): bool => isset($analysis['reportable'][$s])));
            }
        }
        return $degrees;
    }

    /**
     * The roles each of the snapshot's nodes carries, keyed by node id.
     *
     * @param array<string, list<array<string, mixed>>> $facts @return array<string, list<string>>
     */
    private function snapshotRoles(array $facts): array
    {
        $roles = [];
        foreach ($facts['classifications'] ?? [] as $classification) {
            $roles[$classification['node_id']][] = (string) $classification['role'];
        }

        return $roles;
    }

    /**
     * Whether a method is reached through a contract its type carries.
     *
     * A call to an interface method lands on the interface's declaration, so
     * every implementation of it has an in-degree of zero however heavily the
     * interface is used. `architecture_health` discounts these; counting them
     * here charged the budget for every implementation of every interface,
     * which no maintainer could pay down without deleting the contract.
     *
     * Gated on the declaring type being used for something other than being
     * implemented, exactly as health gates it: when nothing else references
     * the interface, the interface is the unit worth deleting and its members
     * stay reportable.
     *
     * @param array<string, mixed> $node
     * @param array<string, string> $declaringType
     * @param array<string, list<string>> $contracts
     * @param array<string, list<string>> $members
     * @param array<string, string> $displayNames
     * @param array<string, list<string>> $reverse
     * @param array<string, int> $inheritanceInDegree
     */
    private function isContractMemberOfUsedType(
        array $node,
        array $declaringType,
        array $contracts,
        array $members,
        array $displayNames,
        array $reverse,
        array $inheritanceInDegree,
    ): bool {
        if ($node['kind'] !== 'method') {
            return false;
        }
        $owner = $declaringType[$node['id']] ?? null;
        if ($owner === null) {
            return false;
        }
        $name = (string) $node['display_name'];
        foreach ($contracts[$owner] ?? [] as $contract) {
            $declares = false;
            foreach ($members[$contract] ?? [] as $member) {
                if (($displayNames[$member] ?? null) === $name) {
                    $declares = true;
                    break;
                }
            }
            if (!$declares) {
                continue;
            }
            $uses = count($reverse[$contract] ?? []) - ($inheritanceInDegree[$contract] ?? 0);
            if ($uses > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The metrics a snapshot reports: cycles, diagnostics, hub degree, unreferenced candidates.
     *
     * @param array{reportable: array<string, true>, degree: array<string, int>, sccs: list<list<string>>, errors: int, warnings: int, unreferenced: list<string>} $analysis
     * @return array<string, int>
     */
    private static function qualityMetrics(array $analysis): array
    {
        $cycles = count(array_filter($analysis['sccs'], static fn(array $component): bool => count($component) > 1));
        // Hub size is likewise a statement about the architecture, so a test-only
        // hub must not move it: otherwise every commit that adds tests spends
        // hub_degree_growth budget it has no way to reclaim.
        $reportableDegrees = array_intersect_key($analysis['degree'], $analysis['reportable']);
        return ['cycles' => $cycles, 'max_degree' => $reportableDegrees === [] ? 0 : max($reportableDegrees), 'error_diagnostics' => $analysis['errors'],
            'warning_diagnostics' => $analysis['warnings'], 'unreferenced_candidates' => count($analysis['unreferenced'])];
    }

    /**
     * The impact graph without its erased type-only and facade edges, both ways, for the cycle search.
     *
     * Built only when such edges exist, so a graph without them shares its
     * adjacency with the analysis instead of holding a second copy.
     *
     * @param array<string, list<string>> $adjacency
     * @param array<string, array<string, int>> $erased how many erased or facade edges join each source and target
     * @return array{0: array<string, list<string>>, 1: array<string, list<string>>}
     */
    private static function withoutErased(array $adjacency, array $erased): array
    {
        $forward = $reverse = array_fill_keys(array_keys($adjacency), []);
        foreach ($adjacency as $source => $targets) {
            foreach ($targets as $target) {
                if (($erased[$source][$target] ?? 0) > 0) {
                    --$erased[$source][$target];
                    continue;
                }
                $forward[$source][] = $target;
                $reverse[$target][] = $source;
            }
        }

        return [$forward, $reverse];
    }

    /**
     * The ids of a graph's public API surface, the components whose addition or removal is most likely to break a consumer.
     *
     * @param array<string, list<array<string, mixed>>> $facts
     * @return array<string, true>
     */
    private static function surfaceIds(array $facts): array
    {
        $ids = [];
        foreach ($facts['nodes'] ?? [] as $node) {
            if (in_array($node['kind'], ['route', 'command', 'endpoint', 'export'], true)) {
                $ids[(string) $node['id']] = true;
            }
        }
        foreach ($facts['classifications'] ?? [] as $role) {
            if (str_contains($role['role'], 'entry_point') || str_contains($role['role'], 'public')) {
                $ids[(string) $role['node_id']] = true;
            }
        }

        return $ids;
    }

    /** Never treat a prefix of the graph as a complete snapshot. */
    private function checkTime(?int $deadline): void
    {
        if ($deadline !== null && $this->now() >= $deadline) {
            throw new MetricsLimit('time_limit');
        }
    }
}
