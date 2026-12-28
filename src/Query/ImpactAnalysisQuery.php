<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use Generator;
use InvalidArgumentException;
use Knossos\Result\ResultEnvelope;
use Knossos\Scanner\Protocol\ConfidenceRank;
use Knossos\Store\NodeQueries;

/**
 * What depends on a component: `impact_analysis`'s conservative static blast radius.
 *
 * Walk backwards across dependency kinds, sharing a deadline across
 * the conservative impact estimates for every changed component.
 */
final readonly class ImpactAnalysisQuery extends AbstractArchitectureQueryService
{
    /** The most members of a class or module the walk starts from. */
    private const MAX_MEMBERS = 500;

    /** Upper bound for pane rings. MCP imposes a smaller limit. */
    public const MAX_LIMIT = 1500;

    /**
     * Conservative static blast radius of changing a symbol; over-reports by design and says so.
     * @param list<string> $edgeKinds
     * @param bool $seedMembers start the walk from a class's or module's members too, each dependant found
     *                          through one naming it as `via_member`
     * @param bool $frameworkHooks count what uses a class as depending on the framework hooks it declares
     *                             ({@see FrameworkHookMethods}): the framework calls them whenever the class is used
     * @param bool $rings add `rings`: the dependants counted one hop out, two, and further, tests apart
     * @param array<string, string>|null $paths collect declaration paths for change ranking when requested
     * @param-out ?string $overflowId the additional observed dependant for deduplication across walks
     * @param bool $links add `links`: every edge the walk read, as `[source id, target id]`, rediscoveries included
     * @param bool $byFile group the dependants by file ({@see CallersByFile}); false lists them one per row, up to $limit
     */
    public function impactAnalysis(string $projectId, string $symbol, int $maxDepth = 6, int $limit = 100, array $edgeKinds = [], string $minConfidence = 'possible', int $timeoutMs = 1000, ?int $deadline = null, bool $seedMembers = true, bool $frameworkHooks = true, bool $rings = false, bool $links = false, ?string &$overflowId = null, ?array &$paths = null, bool $byFile = true): ResultEnvelope
    {
        $walk = $this->impactWalk($projectId, $symbol, $maxDepth, $limit, $edgeKinds, $minConfidence, $timeoutMs, $deadline, $seedMembers, $frameworkHooks, $rings, $links, $paths, $byFile);
        $walk->next();
        [$result, $overflowId] = $walk->getReturn();
        return $result;
    }

    /**
     * Pause once before deeper work so sibling components can read their direct edges first.
     * @param list<string> $edgeKinds
     * @param array<string, string>|null $paths
     * @return Generator<int, null, void, array{ResultEnvelope, ?string}>
     */
    public function impactWalk(string $projectId, string $symbol, int $maxDepth, int $limit, array $edgeKinds, string $minConfidence, int $timeoutMs, ?int $deadline, bool $seedMembers = true, bool $frameworkHooks = true, bool $rings = false, bool $links = false, ?array &$paths = null, bool $byFile = false): Generator
    {
        $overflowId = null;
        $project = $this->project($projectId);
        if ($maxDepth < 1 || $maxDepth > 8) {
            throw new InvalidArgumentException('max_depth must be between 1 and 8.');
        }
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException(sprintf('Limit must be between 1 and %d.', self::MAX_LIMIT));
        }
        $confidenceRank = $this->confidenceThreshold($timeoutMs, $minConfidence);
        $edgeKinds = self::selectedEdgeKinds($edgeKinds, self::IMPACT_EDGE_KINDS, 'impact');
        $candidates = $this->resolve($projectId, $symbol);
        if (count($candidates) !== 1) {
            return [ImpactReport::unresolved($project, $symbol, $candidates), null];
        }
        $target = $candidates[0];
        if ($paths !== null && !$this->budget?->spent()) {
            $paths = NodeQueries::paths($this->pdo, [(string) $target['id']]);
        }
        // A caller (e.g. changed_files_impact fanning out over many components)
        // can pass one shared deadline so the whole request is bounded, instead
        // of each analysis resetting its own timeout.
        $deadline ??= $this->deadline($timeoutMs);
        $truncation = new Truncation();
        // Grouped by file, a dependant costs a name instead of a row, so the
        // walk finishes the depth it was asked for.
        $limit = $byFile ? self::MAX_LIMIT : $limit;
        $search = yield from $this->searchDependants($projectId, [$target], $maxDepth, $limit, $edgeKinds, $confidenceRank[$minConfidence], $deadline, $truncation, $seedMembers, $frameworkHooks);

        if (count($search['dependants']) > $limit) {
            $overflow = array_pop($search['dependants']);
            $overflowId = (string) $overflow['node']['id'];
        }
        if ($paths !== null) {
            $paths += $search['paths'];
        }
        $report = new ImpactReport($this->pdo, $this->clock, $this->budget);
        $envelope = $report->envelope(
            $project,
            $target,
            $search['dependants'],
            ['max_depth' => $maxDepth, 'limit' => $limit, 'timeout_ms' => $timeoutMs, 'visited_states' => $search['visited']],
            $truncation,
            $overflow ?? null,
        );
        if (!$rings && !$links && !$byFile && !isset($search['recovery'])) {
            return [$envelope, $overflowId];
        }
        $data = $envelope->data;
        if (isset($search['recovery'])) {
            $data['recovery'] = $search['recovery'];
        }
        if ($rings) {
            $data['rings'] = $report->rings($data['dependants'], $search['tests']);
        }
        if ($links) {
            $data['links'] = $search['links'];
        }

        $envelope = $envelope->withData($data);

        return [$byFile ? CallersByFile::present($envelope, $search['paths'], $search['tests']) : $envelope, $overflowId];
    }

    /**
     * Read all incoming edges under one deadline, starting from every changed
     * component and its members. Exclude sources from the result and retain
     * the first hop among paths tied on distance and confidence.
     *
     * @param non-empty-list<array<string, mixed>> $components node rows (`id`, `kind`, `canonical_name`, `display_name`, `confidence`)
     * @param list<string> $edgeKinds
     * @return array{dependants: list<array<string, mixed>>, truncation_reasons: list<string>, recovery?: array<string, mixed>}
     *         `node`, `distance`, `path_confidence`, `via` and (reached through a member that is no component) `via_member`, in walk order
     */
    public function changeReach(string $projectId, array $components, int $maxDepth, array $edgeKinds, string $minConfidence, int $deadline): array
    {
        $truncation = new Truncation();
        $walk = $this->searchDependants(
            $projectId,
            $components,
            $maxDepth,
            null,
            self::selectedEdgeKinds($edgeKinds, self::IMPACT_EDGE_KINDS, 'impact'),
            ConfidenceRank::rank($minConfidence),
            $deadline,
            $truncation,
            true,
            true,
            true,
        );

        $walk->next();
        $search = $walk->getReturn();
        return ['dependants' => $search['dependants'], 'truncation_reasons' => $truncation->reasons()]
            + array_intersect_key($search, ['recovery' => true]);
    }

    /**
     * The breadth-first walk outward from the targets along inbound edges,
     * each dependant recorded at its shortest distance with the strongest
     * confidence any path of that length gives it.
     *
     * @param non-empty-list<array<string, mixed>> $targets the walk's sources, all at distance 0
     * @param list<string> $edgeKinds
     * @param bool $wholePages read every edge into a node ({@see EdgePage::fetchAll()}), up to the deadline
     *                         and remaining allowance, rather than a page of {@see EdgePage::LIMIT}
     * @return Generator<int, null, void, array{dependants: list<array<string, mixed>>, visited: int, paths: array<string, string>, tests: array<string, true>, links: list<array{0: string, 1: string}>, recovery?: array<string, mixed>}>
     */
    private function searchDependants(string $projectId, array $targets, int $maxDepth, ?int $limit, array $edgeKinds, int $minimumRank, int $deadline, Truncation $truncation, bool $seedMembers, bool $frameworkHooks, bool $wholePages = false): Generator
    {
        [$queue, $seen, $bestRank, $throughMember] = $this->seedQueue($projectId, $targets, $seedMembers);
        $targetIds = array_fill_keys(array_map(static fn(array $target): string => (string) $target['id'], $targets), true);
        $expired = $wholePages ? fn(): bool => $this->now() > $deadline : null;
        // Read at most once per walk, and only once it meets a trait impl's method.
        $traitImpls = new ExternalTraitImpls($this->pdo);
        $head = 0;
        $dependants = [];
        $recordIndex = $paths = $tests = [];
        // Kept apart so a per-node cut is reported after whatever stopped the walk.
        $edgePageTruncation = new Truncation();
        $visited = 0;
        // Every edge read, by "source>target", into the node it counts for.
        $links = [];
        $beforeRecovery = null;
        $direct = true;
        while (isset($queue[$head])) {
            if ($direct && $queue[$head][1] > 0) {
                $direct = false;
                unset($edges, $edge, $node);
                yield;
            }
            // Accepted dependants are queued once each, plus the seeds.
            $now = $this->now();
            if ($now > $deadline || $this->budget?->spent() || $this->budget?->fallbackClaimed()) {
                $truncation->add('time_limit');
                break;
            }
            $limitReason = $this->budget?->workLimit();
            if ($limitReason !== null) {
                $truncation->add($limitReason);
                break;
            }
            if ($direct && $maxDepth > 1 && $this->budget?->directWindow($now, $deadline)) {
                $truncation->add('time_limit');
                if (!$this->budget->claimFallback()) {
                    break;
                }
                $beforeRecovery = count($dependants);
            }
            $this->budget?->charge('nodes', 1);
            [$current, $distance] = $queue[$head];
            unset($queue[$head]);
            ++$head;
            $pathConfidence = $bestRank[$current['id']];
            ++$visited;
            if ($beforeRecovery !== null) {
                // One capped incoming page only. No stand-ins, hooks or deeper queries.
                $edges = $this->impactEdges($projectId, $current['id'], $edgeKinds, $minimumRank, $edgePageTruncation);
            } else {
                $edges = $this->dependantEdges($projectId, $current, $edgeKinds, $minimumRank, $frameworkHooks, $traitImpls, $edgePageTruncation, $expired);
            }
            foreach ($edges as $edge) {
                if ($distance >= $maxDepth) {
                    if (!isset($seen[$edge['source_id']])) {
                        $truncation->add('depth_horizon');
                        break;
                    }
                    continue;
                }
                if (!isset($targetIds[$edge['source_id']])) {
                    $links[$edge['source_id'] . '>' . $current['id']] = [(string) $edge['source_id'], (string) $current['id']];
                }
                // Keep containment depth on the actual hop, including stronger replacement hops.
                if (isset($current['member_depth']) && $edge['target_id'] === $current['id']) {
                    $edge['member_depth'] = $current['member_depth'];
                }
                if (isset($seen[$edge['source_id']])) {
                    $this->relaxRank($edge, $distance, $pathConfidence, $bestRank, $dependants, $recordIndex);
                    continue;
                }
                $node = [
                    'id' => $edge['source_id'], 'kind' => $edge['source_kind'], 'canonical_name' => $edge['source_canonical_name'],
                    'display_name' => $edge['source_name'], 'confidence' => $edge['source_confidence'],
                ];
                if ($this->budget?->charge('paths', 1) === false) {
                    $truncation->add('path_limit');
                    break 2;
                }
                $seen[$node['id']] = true;
                if ($edge['source_test']) {
                    $tests[$node['id']] = true;
                }
                if ($edge['source_path'] !== null) {
                    $paths[$node['id']] = (string) $edge['source_path'];
                }
                $dependants[] = $this->recordDependant($node, $edge, $current, $distance, $pathConfidence, $bestRank, $throughMember);
                // Keep the overflow row until the caller records its identity.
                if ($limit !== null && count($dependants) > $limit) {
                    $truncation->add('result_limit');
                    break 2;
                }
                $recordIndex[$node['id']] = array_key_last($dependants);
                $queue[] = [$node, $distance + 1];
            }
        }
        // Preserve any per-node edge cut alongside the global stop reason.
        $truncation->add(...$edgePageTruncation->reasons());

        $result = ['dependants' => $dependants, 'visited' => $visited, 'paths' => $paths, 'tests' => $tests, 'links' => array_values($links)];
        if ($beforeRecovery !== null) {
            $result['recovery'] = ['strategy' => 'direct_only', 'recovered_dependants' => count($dependants) - $beforeRecovery, 'remaining_reasons' => $truncation->reasons()];
        }
        return $result;
    }

    /**
     * For a method of a type's impl of a trait outside the project, the type and its inherent methods
     * ({@see ExternalTraitImpls}), else none. Only a trait impl's method is named with its impl (`Calls::<impl
     * Visit<'_>>::visit_expr_call`), so a walk that meets none, as in a project with no Rust, reads no impls.
     *
     * @param array<string, mixed> $node
     * @return list<string>
     */
    private function hookOf(string $projectId, array $node, ExternalTraitImpls $traitImpls): array
    {
        if ($node['kind'] !== 'method' || !str_contains((string) $node['canonical_name'], '<impl ')) {
            return [];
        }

        return $traitImpls->of($projectId, $this->budget)[(string) $node['id']] ?? [];
    }

    /**
     * The walk's starting state: the targets, then their members when the
     * walk seeds them, all at distance 0 and certain. A member that is itself
     * a target is a target, never reached through another.
     *
     * @param non-empty-list<array<string, mixed>> $targets
     * @return array{0: list<array{0: array<string, mixed>, 1: int}>, 1: array<string, true>, 2: array<string, int>, 3: array<string, string>}
     *         the queue, the seen ids, the best rank per id, and the member each seeded id was reached through
     */
    private function seedQueue(string $projectId, array $targets, bool $seedMembers): array
    {
        $queue = [];
        $seen = [];
        // FIFO order settles all shortest-path rank upgrades before dequeue.
        $bestRank = [];
        foreach ($targets as $target) {
            if (!isset($seen[$target['id']])) {
                $queue[] = [$target, 0];
                $seen[$target['id']] = true;
                $bestRank[$target['id']] = 3;
            }
        }
        // A class or module is changed through its members too: the walk starts from
        // each of them as well, and what it finds through one names that member.
        $throughMember = [];
        foreach ($seedMembers ? $targets : [] as $target) {
            if ($this->budget?->stopReason() !== null) {
                break;
            }
            foreach ($this->members($projectId, $target) as $member) {
                if (isset($seen[$member['id']])) {
                    continue;
                }
                $queue[] = [$member, 0];
                $seen[$member['id']] = true;
                $bestRank[$member['id']] = 3;
                $throughMember[$member['id']] = (string) $member['canonical_name'];
            }
        }

        return [$queue, $seen, $bestRank, $throughMember];
    }

    /**
     * The edges into one dequeued node, and those read through its stand-ins.
     *
     * @param array<string, mixed> $current
     * @param list<string> $edgeKinds
     * @param (Closure(): bool)|null $expired every edge of each node, until this says the deadline passed; null, a page
     * @return Generator<int, array<string, mixed>>
     */
    private function dependantEdges(string $projectId, array $current, array $edgeKinds, int $minimumRank, bool $frameworkHooks, ExternalTraitImpls $traitImpls, Truncation $edgePageTruncation, ?Closure $expired = null): Generator
    {
        // A call through an interface or a parent goes to the supertype's method, so what calls that may
        // run this one: its edges count as this node's, the supertype method itself never listed for it.
        // A typed PHP property fetch is an edge to the property, but an untyped receiver, a chained fetch and
        // the other languages record none: the class's methods may read it, so what uses the class may use it.
        // Which implementation runs, or which use touches the property, is a guess, so such an edge is
        // probable at best.
        yield from $this->impactEdges($projectId, $current['id'], $edgeKinds, $minimumRank, $edgePageTruncation, expired: $expired);
        if (!$this->canExpand($edgePageTruncation)) {
            return;
        }
        // Save the direct page before looking up implicit calls from a trait's default methods.
        $infer = $minimumRank <= StandInExpansion::INFERRED_RANK;
        $hookOf = $infer && in_array('calls', $edgeKinds, true) ? $this->hookOf($projectId, $current, $traitImpls) : [];
        if (!$this->canExpand($edgePageTruncation)) {
            return;
        }
        $standIns = StandInExpansion::of($this->pdo, $projectId, [(string) $current['id']], $edgeKinds, $this->budget, $infer);
        if (!$this->canExpand($edgePageTruncation)) {
            return;
        }
        // A trait outside the project (syn's `Visit`) runs the type's hook from its default methods, which the
        // graph cannot see: the type depends on the hook, through the impl it holds, and what uses the type or
        // one of its inherent methods may run it. Which use runs it is a guess.
        if ($hookOf !== []) {
            foreach ($this->impactEdges($projectId, (string) $current['id'], ['contains'], $minimumRank, $edgePageTruncation, expired: $expired) as $edge) {
                if ($edge['source_id'] === $hookOf[0]) {
                    yield StandInExpansion::downgradeCertain($edge);
                }
            }
        }
        foreach ([...array_column($standIns['through'], 0), ...$hookOf] as $standIn) {
            if (!$this->canExpand($edgePageTruncation)) {
                return;
            }
            foreach ($this->impactEdges($projectId, (string) $standIn, $edgeKinds, $minimumRank, $edgePageTruncation, expired: $expired) as $edge) {
                yield StandInExpansion::downgradeCertain($edge);
            }
        }
        // Constructing a class runs its constructor, and the graph records that against the class: what
        // constructs it is this constructor's dependant, at the construction's own confidence. Only that edge:
        // a type in a signature constructs nothing. The class itself is never listed for it.
        foreach ($standIns['constructed'] as [$class]) {
            if (!$this->canExpand($edgePageTruncation)) {
                return;
            }
            yield from $this->impactEdges($projectId, $class, [ConstructedClasses::EDGE_KIND], $minimumRank, $edgePageTruncation, expired: $expired);
        }
        // The framework calls a hook (`booted`, `newFactory`) whenever its class is used, so nothing names it:
        // what uses the class or one of its members depends on the hook. Which use runs it is a guess.
        if ($infer && $this->canExpand($edgePageTruncation) && $frameworkHooks && $current['kind'] === 'method' && FrameworkHookMethods::isHookName((string) $current['display_name'])) {
            $hooks = FrameworkHookMethods::among($this->pdo, $projectId, [(string) $current['id']], $this->budget);
            if (!$this->canExpand($edgePageTruncation)) {
                return;
            }
            foreach ($hooks as $class) {
                foreach ($this->impactEdges($projectId, $class, $edgeKinds, $minimumRank, $edgePageTruncation, withMembers: true, expired: $expired) as $edge) {
                    if ($edge['source_id'] !== $current['id']) {
                        yield StandInExpansion::downgradeCertain($edge);
                    }
                }
            }
        }
    }

    /**
     * Admit the next expansion only after the previous page has been retained.
     * @phpstan-impure
     */
    private function canExpand(Truncation $truncation): bool
    {
        $reason = $this->budget?->stopReason();
        if ($reason !== null) {
            $truncation->add($reason);
            return false;
        }
        return true;
    }

    /**
     * Raise an already recorded dependant when an alternate path of the same
     * length carries a higher confidence (max per distance) rather than
     * keeping the first-discovered, weaker value.
     *
     * @param array<string, mixed> $edge
     * @param array<array-key, int> $bestRank
     * @param list<array<string, mixed>> $dependants
     * @param array<string, int> $recordIndex
     */
    private function relaxRank(array $edge, int $distance, int $pathConfidence, array &$bestRank, array &$dependants, array $recordIndex): void
    {
        $existingIndex = $recordIndex[$edge['source_id']] ?? null;
        if ($existingIndex === null || $dependants[$existingIndex]['distance'] !== $distance + 1) {
            return;
        }
        $candidateRank = min($pathConfidence, self::CONFIDENCE_RANK[$edge['confidence']]);
        if ($candidateRank > $bestRank[$edge['source_id']]) {
            // Raise the record, the hop that justifies it (and
            // so its evidence), and the rank its own dependants
            // inherit together, so the three never disagree.
            $bestRank[$edge['source_id']] = $candidateRank;
            $dependants[$existingIndex]['path_confidence'] = self::rankName($candidateRank);
            $dependants[$existingIndex]['via'] = $this->impactHop($edge);
        }
    }

    /**
     * A newly found dependant's record, its rank and the member it was
     * reached through remembered for its own dependants.
     *
     * @param array<string, mixed> $node
     * @param array<string, mixed> $edge
     * @param array<string, mixed> $current
     * @param array<array-key, int> $bestRank
     * @param array<array-key, string> $throughMember
     * @return array<string, mixed>
     */
    private function recordDependant(array $node, array $edge, array $current, int $distance, int $pathConfidence, array &$bestRank, array &$throughMember): array
    {
        $bestRank[$node['id']] = min($pathConfidence, self::CONFIDENCE_RANK[$edge['confidence']]);
        $member = $throughMember[$current['id']] ?? null;
        if ($member !== null) {
            $throughMember[$node['id']] = $member;
        }

        return [
            'node' => $node,
            'distance' => $distance + 1,
            'path_confidence' => self::rankName($bestRank[$node['id']]),
            'via' => $this->impactHop($edge),
        ] + ($member === null ? [] : ['via_member' => $member]);
    }

    /**
     * What a class-like or module target contains, down two levels (a module's
     * classes and their methods), at most {@see self::MAX_MEMBERS}. Empty for
     * any other kind.
     *
     * @param array<string, mixed> $target
     * @return list<array<string, mixed>>
     */
    private function members(string $projectId, array $target): array
    {
        if (!in_array($target['kind'], ['class', 'interface', 'trait', 'enum', 'module', 'file'], true)) {
            return [];
        }
        // Sought by parent: asked for in target order, SQLite read the
        // project's whole target index to spare sorting a few children.
        $statement = $this->pdo->prepare(
            "SELECT target_id FROM edges INDEXED BY edges_project_source_idx WHERE project_id = :project AND source_id = :source AND kind = 'contains' ORDER BY target_id",
        );
        $members = [];
        $frontier = [(string) $target['id']];
        for ($level = 0; $level < 2 && $frontier !== []; ++$level) {
            $next = [];
            foreach ($frontier as $parent) {
                $statement->execute(['project' => $projectId, 'source' => $parent]);
                foreach ($statement->fetchAll(\PDO::FETCH_COLUMN) as $child) {
                    $node = $this->node((string) $child);
                    if ($node === null) {
                        continue;
                    }
                    $members[] = $node + ['member_depth' => $level + 1];
                    $next[] = (string) $child;
                    if (count($members) >= self::MAX_MEMBERS) {
                        return $members;
                    }
                }
            }
            $frontier = $next;
        }

        return $members;
    }

    /**
     * The edges into `$targetId` of the dependency kinds impact reads, a wider set than flow.
     *
     * @param list<string> $edgeKinds
     * @param bool $withMembers also the edges into what `$targetId` contains
     * @param (Closure(): bool)|null $expired every edge, until this says the deadline passed; null, one page
     * @return list<array<string, mixed>>
     */
    private function impactEdges(string $projectId, string $targetId, array $edgeKinds, int $minimumConfidence, Truncation $truncation, bool $withMembers = false, ?Closure $expired = null): array
    {
        if ($this->budget?->spent()) {
            $truncation->add('time_limit');
            return [];
        }
        if ($this->budget?->allowance('edges') === 0) {
            $truncation->add('edge_limit');
            return [];
        }
        return $expired !== null
            ? EdgePage::fetchAll($this->pdo, $projectId, $targetId, $edgeKinds, $minimumConfidence, $expired, $truncation, $withMembers, $this->budget)
            : EdgePage::fetch($this->pdo, $projectId, Direction::Incoming, $targetId, $edgeKinds, $minimumConfidence, $truncation, $withMembers, $this->budget);
    }

    /**
     * One breadth-first step outward, carrying the weakest confidence seen along the path.
     *
     * @param array<string, mixed> $edge @return array<string, mixed>
     */
    private function impactHop(array $edge): array
    {
        $step = self::hopStep($edge['kind']);

        return [
            'edge_id' => $edge['id'], 'kind' => $edge['kind'], 'step' => $step, 'source_id' => $edge['source_id'],
            'target_id' => $edge['target_id'], 'origin' => $edge['origin'], 'confidence' => $edge['confidence'],
            'attributes' => self::decode($edge['attributes_json']),
            'explanation' => $step === 'identity'
                ? self::identityExplanation($edge)
                : sprintf('%s depends through --%s (%s, %s)--> %s', $edge['source_name'], $edge['kind'], $edge['confidence'], $edge['origin'], $edge['target_name']),
            'evidence' => $edge['relative_path'] === null ? null : [
                'path' => $edge['relative_path'], 'start_line' => $edge['start_line'], 'end_line' => $edge['end_line'],
            ],
        ] + (isset($edge['member_depth']) ? ['member_depth' => $edge['member_depth']] : []);
    }

    /**
     * The confidence name for a rank in {@see self::CONFIDENCE_RANK}.
     *
     * @param int $rank 1 (possible) to 3 (certain)
     */
    private static function rankName(int $rank): string
    {
        return (string) array_search($rank, self::CONFIDENCE_RANK, true);
    }
}
