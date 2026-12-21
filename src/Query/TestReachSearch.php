<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use Knossos\Scanner\Protocol\ConfidenceRank;
use Knossos\Store\ChunkedInQuery;
use Knossos\Store\NodeQueries;
use PDO;
use PDOStatement;

/**
 * Which test components statically reach a set of changed components.
 *
 * A reverse breadth-first search that visits every dependant, production and
 * test alike, because a test usually reaches changed code through production
 * code, and keeps only the components classified as test code. Production
 * dependants cost a visit but never take a result slot. test_impact used to
 * filter test roles out of an impact analysis capped at 100 dependants, so a
 * hub's production callers filled that window before any test was met and the
 * answer read "0 test files".
 *
 * The search is level-synchronous: each level's frontier is sorted by id and
 * read in chunks with one ordered query per chunk, so a node's distance is its
 * shortest hop count, and which nodes a bound cuts is the same on every run.
 * A `launches` hop costs no depth: a test that drives a script through another
 * process is as near the change as the script's own code, so the launching side
 * is read on the level of the script it launches.
 * A hook in a type's impl of a trait outside the project is reached as the
 * type is: the trait's default methods run it unseen. So is an object
 * literal's method handed out as a declared type, as the code building it is,
 * and an anonymous PHP class's vendor override, as the class is
 * ({@see UnseenDispatch}). A test that loads a Claude Code plugin's hooks
 * module through the engine's harness is a dependant of the module's
 * `register` ({@see PluginHarness}).
 * Its bounds are its own: visited nodes, edge rows examined and one deadline,
 * each named in `truncation_reasons` when it cut the walk. Stopping at the
 * depth horizon with dependants still unread is reported apart, as
 * `depth_horizon`, so a caller can say that tests further out were not looked for.
 *
 * A component reached only through a {@see CompositionRoots composition root}
 * is marked as reached through wiring, and so is everything reached only from
 * it: a test that builds the application reaches every service that way
 * without using one. Reached by any other edge on the same level, it is not.
 * A start component is never taken as a composition root: a change to the
 * wiring itself is what its tests exercise.
 *
 * @phpstan-type Routes array<string,array<string,array{bool,int}>>
 * @phpstan-type Walk array{rank: array<string,int>, support: array<string,array>, maxVisited: int, maxEdges: int, beforeRecovery?: array<string, true>, seen: array<string, true>, passed: array<string, string>, wired: array<string, bool>, tests: array<string, int>, details: array<string, array{?string, string}>, examined: int}
 */
final readonly class TestReachSearch extends AbstractArchitectureQueryService
{
    /** The largest node bound any query accepts (`max_nodes` in architecture_health). */
    public const MAX_VISITED = 50_000;

    /** The largest `max_edges` any query accepts. */
    public const MAX_EDGES = QueryBounds::MAX_EDGES;

    /** Frontier ids per query, well under SQLite's 999-variable floor with the edge kinds added. */
    private const CHUNK = 500;

    /** The edge kind whose source is read on the level of its target. */
    private const LAUNCH = 'launches';

    /** Most dependant rows the depth-horizon check reads before taking the horizon as reached. */
    private const HORIZON_ROWS = 10_000;

    /** Rows read between two clock reads, after the first row of every chunk. */
    private const CLOCK_EVERY = 64;

    /** Read once for every search this instance runs. */
    private UnseenDispatch $unseen;

    /** Each plugin's harness tests, read once for every search this instance runs. */
    private PluginHarness $harness;

    public function __construct(PDO $pdo, ?Closure $clock = null, private int $maxVisited = self::MAX_VISITED, private int $maxEdges = self::MAX_EDGES)
    {
        parent::__construct($pdo, $clock);
        $this->unseen = new UnseenDispatch($pdo);
        $this->harness = new PluginHarness($pdo);
    }

    /**
     * Walk dependants outward from the start components and collect the test-classified ones.
     *
     * @param list<string> $startIds direct components, distance 0
     * @param list<string> $edgeKinds validated impact edge kinds
     * @param bool $first stop after the level the first test is met at: enough to say whether any test reaches
     * @return array{support: array<string,array>, tests: array<string, int>, details: array<string, array{?string, string}>, wired: array<string, true>, visited: int, edges_examined: int, truncation_reasons: list<string>, depth_horizon: bool, recovery?: array<string, mixed>}
     *         tests: test-role node id => shortest distance; wired: the tests among them reached only through wiring;
     *         depth_horizon: the walk stopped at max_depth with a dependant of its last level still unread
     */
    public function search(string $projectId, array $startIds, int $maxDepth, array $edgeKinds, int $minimumRank, int $deadline, bool $first = false, ?RequestBudget $budget = null): array
    {
        $maxVisited = min($this->maxVisited, $budget?->allowance('nodes') ?? PHP_INT_MAX, $budget?->allowance('paths') ?? PHP_INT_MAX);
        $maxEdges = min($this->maxEdges, $budget?->allowance('edges') ?? PHP_INT_MAX);
        $seen = [];
        $frontier = [];
        $reason = null;
        // Visited node id => whether it was reached only through wiring.
        $wired = [];
        foreach ($startIds as $id) {
            if (isset($seen[$id])) {
                continue;
            }
            if (count($seen) >= $maxVisited) {
                $reason = 'visit_limit';
                break;
            }
            $seen[$id] = true;
            $wired[$id] = false;
            $frontier[] = $id;
        }
        $starts = array_fill_keys($frontier, true);
        $details = $this->startingTests($projectId, $frontier, $budget);
        $tests = array_fill_keys(array_keys($details), 0);
        $budget?->charge('nodes', count($seen));
        $budget?->charge('paths', count($seen));
        // `passed`: supertype methods and constructed classes already read through, apart from `seen`,
        // so one found later as a dependant in its own right still counts.
        $walk = ['rank' => array_fill_keys($frontier, 3), 'support' => [], 'maxVisited' => $maxVisited, 'maxEdges' => $maxEdges, 'seen' => $seen, 'passed' => [], 'wired' => $wired, 'tests' => $tests, 'details' => $details, 'examined' => 0];
        for ($level = 0; $reason === null && $level < $maxDepth && $frontier !== [] && !($first && $walk['tests'] !== []); ++$level) {
            [$frontier, $reason] = $this->readLevel($projectId, $frontier, $level, $starts, $edgeKinds, $minimumRank, $deadline, $walk, recover: $level === 0 && $maxDepth > 1, budget: $budget);
        }
        // The last level's launches spend no depth either: what launches one of its nodes is at the same distance.
        if ($reason === null && $frontier !== [] && $level >= $maxDepth && in_array(self::LAUNCH, $edgeKinds, true)) {
            $before = $walk['seen'];
            [, $reason] = $this->readLevel($projectId, $frontier, $maxDepth, $starts, [self::LAUNCH], $minimumRank, $deadline, $walk, launchesOnly: true, budget: $budget);
            $frontier = [...$frontier, ...array_map('strval', array_keys(array_diff_key($walk['seen'], $before)))];
        }
        // The walk stopped at max_depth with dependants of its last level still unread: tests may lie beyond it.
        $horizon = false;
        if ($reason === null && $frontier !== [] && $level >= $maxDepth) {
            [$horizon, $reason] = $this->hasUnreadDependant($projectId, $frontier, $edgeKinds, $minimumRank, $walk['seen'], $deadline, $walk['examined'], $maxEdges, $budget);
        }

        $wiredTests = [];
        foreach (array_keys($walk['tests']) as $id) {
            if (($walk['support'][$id]['reason_code'] ?? null) === 'wiring') {
                $wiredTests[(string) $id] = true;
            }
        }

        $result = ['support' => $walk['support'], 'tests' => $walk['tests'], 'details' => $walk['details'], 'wired' => $wiredTests, 'visited' => count($walk['seen']), 'edges_examined' => $walk['examined'], 'truncation_reasons' => $reason === null ? [] : [$reason], 'depth_horizon' => $horizon];
        if (isset($walk['beforeRecovery'])) {
            $result['recovery'] = [
                'strategy' => 'direct_only',
                'recovered_tests' => count(array_diff_key($walk['tests'], $walk['beforeRecovery'])),
                'remaining_reasons' => array_values(array_unique(['time_limit', ...$result['truncation_reasons']])),
            ];
            $result['truncation_reasons'] = $result['recovery']['remaining_reasons'];
        }
        return $result;
    }

    /**
     * Read the dependants of one level's frontier, and the next level it makes, with the bound that cut it if one did.
     *
     * A process launch hands the work to what it launches: the launching side is as far from the
     * change as the launched one, so it is read on this level, as often as launches lead on.
     *
     * @param list<string> $frontier the nodes at distance `$level`
     * @param array<string, true> $starts
     * @param list<string> $edgeKinds
     * @param Walk $walk
     * @param bool $launchesOnly read only the launches into the frontier, no stand-ins: the last level's launch hop
     * @return array{0: list<string>, 1: ?string} the next level's frontier, and the bound that stopped the walk
     */
    private function readLevel(string $projectId, array $frontier, int $level, array $starts, array $edgeKinds, int $minimumRank, int $deadline, array &$walk, bool $launchesOnly = false, bool $recover = false, ?RequestBudget $budget = null): array
    {
        $reason = null;
        // Next level's node id => true, so a launch met later on this level can take it back.
        $next = [];
        $found = [];
        for ($reading = $frontier; $reading !== [] && $reason === null;) {
            $reason = $this->admitChunk($walk, $deadline, $recover, $budget);
            if ($reason !== null) {
                break;
            }
            $launched = [];
            [$targets, $constructed, $routes] = $this->targets($projectId, $reading, $edgeKinds, $minimumRank, $walk, $launchesOnly, $budget);
            $roots = array_diff_key(CompositionRoots::of($this->pdo, $projectId, [...$targets, ...$constructed], $budget), $starts);
            $reads = [...array_map(static fn(array $chunk): array => [$chunk, $edgeKinds], array_chunk($targets, self::CHUNK)), ...array_map(static fn(array $chunk): array => [$chunk, [ConstructedClasses::EDGE_KIND]], array_chunk($constructed, self::CHUNK))];
            foreach ($reads as [$chunk, $kinds]) {
                $reason = $this->admitChunk($walk, $deadline, $recover, $budget, $reading, $chunk);
                if ($reason !== null) {
                    break;
                }
                $rows = $this->dependantRows($projectId, $chunk, $kinds, $minimumRank, isset($walk['beforeRecovery']));
                $row = 0;
                while (($edge = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                    [$targetId, $sourceId, $kind, $test, $path, $name, $confidence, $line] = $edge;
                    if ($row++ % self::CLOCK_EVERY === 0 && ($row > 1 || $budget === null) && $this->now() > $deadline) {
                        $reason = 'time_limit';
                        break;
                    }
                    if ($walk['examined'] >= $walk['maxEdges']) {
                        $reason = 'edge_limit';
                        break;
                    }
                    ++$walk['examined'];
                    $budget?->charge('edges', 1);
                    $sourceId = (string) $sourceId;
                    $launch = $kind === self::LAUNCH;
                    [$viaWiring, $standRank] = self::route($walk, $routes, (string) $targetId, $kind, isset($roots[(string) $targetId]));
                    self::observe($walk, $sourceId, (string) $targetId, (bool) $test, $viaWiring, $launch ? $level : $level + 1, isset($found[$sourceId]), $kind, $confidence, $line, $standRank);
                    if (isset($walk['seen'][$sourceId])) {
                        // Met again on the level it was found at: any edge that is not wiring makes it direct.
                        if (isset($found[$sourceId]) && !$viaWiring) {
                            $walk['wired'][$sourceId] = false;
                        }
                        // Found for the next level, then met over a launch: it belongs to this one.
                        if ($launch && isset($next[$sourceId])) {
                            unset($next[$sourceId]);
                            if ($test) {
                                $walk['tests'][$sourceId] = $level;
                            }
                            $launched[] = $sourceId;
                        }
                        continue;
                    }
                    if (count($walk['seen']) >= $walk['maxVisited']) {
                        $reason = 'visit_limit';
                        break;
                    }
                    $budget?->charge('nodes', 1);
                    $budget?->charge('paths', 1);
                    if ($test) {
                        $walk['details'][$sourceId] = self::declaration($path, $name);
                        $walk['tests'][$sourceId] = $launch ? $level : $level + 1;
                    }
                    $walk['seen'][$sourceId] = true;
                    $found[$sourceId] = true;
                    $walk['wired'][$sourceId] = $viaWiring;
                    if ($launch) {
                        $launched[] = $sourceId;
                    } else {
                        $next[$sourceId] = true;
                    }
                }
                // Abandoned mid-result when a bound stops the walk; SQLite holds
                // its read lock until the cursor is closed.
                $rows->closeCursor();
                if (isset($walk['beforeRecovery'])) {
                    $reason ??= 'time_limit';
                }
                if ($reason !== null) {
                    break;
                }
            }
            if ($reason === null && $budget?->spent()) {
                $reason = 'time_limit';
            }
            $reason ??= $launchesOnly ? null : $this->meetLoaders($projectId, $reading, $roots, $walk, $found, $next, $level + 1, $minimumRank, $budget);
            $reading = $launched;
        }
        // Also when a bound cut the level: what it did visit is reported.
        $next = array_map('strval', array_keys($next));

        return [$next, $reason];
    }

    /**
     * Never rewrite the traversal state already used to expand a level.
     * A later route can still be the best evidence for a test itself.
     * Harness observations have no recorded edge or coordinates.
     * @param Walk $walk
     */
    private static function observe(array &$walk, string $source, string $target, bool $test, bool $wired, int $distance, bool $sameLevel, ?string $kind = null, string $confidence = 'possible', ?int $line = null, ?int $standRank = null): void
    {
        $rank = min($standRank ?? $walk['rank'][$target] ?? 1, ConfidenceRank::NAMES[$confidence] ?? 1);
        $previous = $walk['wired'][$source] ?? false;
        if (!isset($walk['seen'][$source]) || $sameLevel) {
            if (!isset($walk['rank'][$source]) || ($wired !== $previous ? !$wired : $rank > $walk['rank'][$source])) {
                $walk['rank'][$source] = $rank;
            }
        }
        $old = $walk['support'][$source] ?? null;
        if (!$test || ($old === null && isset($walk['tests'][$source]))) {
            return; // A starting test is its own strongest evidence.
        }
        $candidate = [
            'distance' => $distance, 'path_confidence' => array_search($rank, ConfidenceRank::NAMES, true),
            'start_line' => $line, 'reason_code' => $wired ? 'wiring' : 'structural',
        ] + ($kind === null ? [] : ['edge_kind' => $kind, 'target_id' => $target]);
        if ($old === null || TestRelevance::betterSupport($candidate, $old)) {
            $walk['support'][$source] = $candidate;
        }
    }

    /**
     * Expand only a normal level. Direct recovery takes one chunk of the
     * actual frontier and still checks its composition roots for wiring.
     * @param list<string> $reading
     * @param list<string> $edgeKinds
     * @param Walk $walk
     * @return array{list<string>, list<string>, Routes}
     */
    private function targets(string $projectId, array $reading, array $edgeKinds, int $minimumRank, array &$walk, bool $launchesOnly, ?RequestBudget $budget): array
    {
        if (isset($walk['beforeRecovery'])) {
            sort($reading, SORT_STRING);
            $reading = array_slice($reading, 0, self::CHUNK);
        }
        // A call through an interface or a parent goes to the supertype's method, and a property use the scan
        // could not attribute to the property is recorded against its class: what calls the supertype method
        // or uses the property's class may reach the frontier's own,
        // so their dependants are read too, the stand-in passed through ({@see StandInExpansion}).
        // A node read through stands in for the frontier node it was read for, wired as that one is.
        $standIns = $launchesOnly || isset($walk['beforeRecovery']) ? ['through' => [], 'constructed' => []] : $this->standIns($projectId, $reading, $edgeKinds, $minimumRank, $budget);
        // Keep inferred ranks local. The same id may later be reached as a real node.
        $routes = [];
        $through = self::passThrough($standIns['through'], $walk, $routes);
        $targets = [...$reading, ...$through];
        sort($targets, SORT_STRING);
        // A constructor runs whenever its class is constructed, which the graph records against the class:
        // what constructs the class reaches the constructor, and nothing else that names the class does.
        $constructed = self::passThrough($standIns['constructed'], $walk, $routes, ConstructedClasses::EDGE_KIND);
        sort($constructed, SORT_STRING);
        return [$targets, $constructed, $routes];
    }

    /**
     * A fallback consumes the next unread chunk only. Snapshot its starting
     * nodes so a later test classification cannot inflate the recovered count.
     * @param Walk $walk
     * @param list<string> $reading actual frontier without stand-ins
     * @param list<string>|null $chunk next expanded chunk, narrowed on late recovery
     */
    private function admitChunk(array &$walk, int $deadline, bool $recover, ?RequestBudget $budget, array $reading = [], ?array &$chunk = null): ?string
    {
        if ($budget === null) {
            return null;
        }
        $now = $this->now();
        if ($now >= $deadline || $budget->spent() || ($budget->fallbackClaimed() && !isset($walk['beforeRecovery']))) {
            return 'time_limit';
        }
        // Auxiliary inheritance walks share these counters. Reconcile their
        // charges before we consume the next chunk.
        $walk['maxVisited'] = min($walk['maxVisited'], count($walk['seen']) + min($budget->allowance('nodes'), $budget->allowance('paths')));
        $walk['maxEdges'] = min($walk['maxEdges'], $walk['examined'] + $budget->allowance('edges'));
        if ($walk['examined'] >= $walk['maxEdges']) {
            return 'edge_limit';
        }
        if (count($walk['seen']) >= $walk['maxVisited']) {
            return 'visit_limit';
        }
        if ($recover && !isset($walk['beforeRecovery']) && $budget->directWindow($now, $deadline)) {
            // The window may have opened during expansion. A stand-in alone is never a direct retry.
            if ($chunk !== null) {
                $chunk = array_values(array_intersect($chunk, $reading));
            }
            if ($chunk === [] || !$budget->claimFallback()) {
                return 'time_limit';
            }
            $walk['beforeRecovery'] = $walk['seen'];
        }
        return null;
    }

    /**
     * Meet the tests that load a hooks entry among `$reading` through the
     * engine's harness ({@see PluginHarness}) as its dependants, on the next
     * level as a caller would be; the bound that cut it, or null.
     *
     * @param list<string> $reading
     * @param array<string, mixed> $roots the composition roots among what this level reads
     * @param Walk $walk
     * @param array<string, true> $found
     * @param array<string, true> $next
     */
    private function meetLoaders(string $projectId, array $reading, array $roots, array &$walk, array &$found, array &$next, int $distance, int $minimumRank, ?RequestBudget $budget): ?string
    {
        foreach ($this->harness->ofEntries($projectId, $reading, $budget, $minimumRank) as $entry => $loaders) {
            $viaWiring = isset($roots[$entry]) || ($walk['wired'][$entry] ?? false);
            foreach ($loaders as $test) {
                self::observe($walk, $test, (string) $entry, true, $viaWiring, $distance, isset($found[$test]));
                if (isset($walk['seen'][$test])) {
                    if (isset($found[$test]) && !$viaWiring) {
                        $walk['wired'][$test] = false;
                    }
                    continue;
                }
                if (count($walk['seen']) >= $walk['maxVisited']) {
                    return 'visit_limit';
                }
                $budget?->charge('nodes', 1);
                $budget?->charge('paths', 1);
                $walk['tests'][$test] = $distance;
                $walk['details'][$test] = $this->harness->details($projectId, $test);
                $walk['seen'][$test] = true;
                $found[$test] = true;
                $walk['wired'][$test] = $viaWiring;
                $next[$test] = true;
            }
        }

        return $budget?->stopReason();
    }

    /**
     * Whether a node of the last level read, or a stand-in for one, has a dependant the walk has not visited.
     *
     * A level of leaves ends the walk as surely as an empty one, so reaching max_depth on it cuts
     * nothing. Reads at most {@see self::HORIZON_ROWS} rows, and none once the deadline has passed; past
     * either it answers yes, the side that only costs a deeper search. Each row it reads is an edge
     * examined, counted against the walk's edge bound like the rest; when that runs out first, the
     * check stops with `edge_limit` and no answer.
     *
     * @param list<string> $frontier @param list<string> $edgeKinds @param array<string, true> $seen
     * @param int $examined the walk's edges examined so far, advanced by the rows read here
     * @return array{0: bool, 1: ?string} whether an unread dependant was met, and the bound that cut the check
     */
    private function hasUnreadDependant(string $projectId, array $frontier, array $edgeKinds, int $minimumRank, array $seen, int $deadline, int &$examined, int $maxEdges, ?RequestBudget $request): array
    {
        if ($this->now() > $deadline) {
            return [true, null];
        }
        foreach ($this->harness->ofEntries($projectId, $frontier, $request, $minimumRank) as $loaders) {
            if (array_diff_key(array_flip($loaders), $seen) !== []) {
                return [true, null];
            }
        }
        $standIns = $this->standIns($projectId, $frontier, $edgeKinds, $minimumRank, $request);
        $budget = self::HORIZON_ROWS;
        $reads = [
            [[...$frontier, ...array_column($standIns['through'], 0)], $edgeKinds],
            [array_column($standIns['constructed'], 0), [ConstructedClasses::EDGE_KIND]],
        ];
        foreach ($reads as [$ids, $kinds]) {
            $ids = array_values(array_unique(array_map('strval', $ids)));
            sort($ids, SORT_STRING);
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                if (($reason = $request?->stopReason()) !== null) {
                    return [false, $reason];
                }
                $rows = $this->dependantRows($projectId, $chunk, $kinds, $minimumRank);
                while (($edge = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                    if ($examined >= $maxEdges || $request?->charge('edges', 1) === false) {
                        $rows->closeCursor();

                        return [false, 'edge_limit'];
                    }
                    ++$examined;
                    if (!isset($seen[(string) $edge[1]]) || --$budget <= 0) {
                        $rows->closeCursor();

                        return [true, null];
                    }
                }
                $rows->closeCursor();
            }
        }

        return [false, null];
    }

    /**
     * The {@see StandInExpansion stand-ins} of a set of nodes, and for a method code outside the graph calls,
     * the stand-ins it is reached through ({@see UnseenDispatch}): for a hook in a type's impl of a trait
     * outside the project, the type and its inherent methods, since the trait's unseen default methods run it.
     *
     * @param list<string> $ids @param list<string> $edgeKinds
     * @return array{through: list<array{0: string, 1: string}>, constructed: list<array{0: string, 1: string}>}
     */
    private function standIns(string $projectId, array $ids, array $edgeKinds, int $minimumRank, ?RequestBudget $budget): array
    {
        $infer = $minimumRank <= StandInExpansion::INFERRED_RANK;
        $standIns = StandInExpansion::of($this->pdo, $projectId, $ids, $edgeKinds, $budget, $infer);
        if (!$infer) {
            return $standIns;
        }
        foreach ($this->unseen->ofMethods($projectId, $ids, $budget) as $method => $stands) {
            foreach ($stands as $id) {
                $standIns['through'][] = [$id, (string) $method];
            }
        }

        return $standIns;
    }

    /**
     * The stand-ins not yet visited nor read through, each marked passed and
     * wired as the node it stands in for.
     *
     * @param list<array{0: string, 1: string}> $standIns [stand-in id, id it stands in for]
     * @param Walk $walk
     * @param Routes $routes
     * @return list<string>
     */
    private static function passThrough(array $standIns, array &$walk, array &$routes, string $kind = '*'): array
    {
        $read = [];
        foreach ($standIns as [$id, $for]) {
            if (isset($walk['seen'][$id])) {
                continue;
            }
            // Reading only construction leaves all other kinds unread for a later property.
            $passed = $walk['passed'][$id] ?? null;
            if ($passed === null || ($passed !== '*' && $kind === '*')) {
                $walk['passed'][$id] = $kind;
                $read[] = $id;
            }
            $rank = $walk['rank'][$for];
            $candidate = [!$walk['wired'][$for], $kind === '*' ? min(StandInExpansion::INFERRED_RANK, $rank) : $rank];
            $routes[$id][$kind] = max($candidate, $routes[$id][$kind] ?? $candidate);
        }

        return $read;
    }

    /**
     * Prefer a structural route, then a stronger rank, keeping both facts together.
     * Only construction may also use the constructor's uncapped route.
     * @param Walk $walk
     * @param Routes $routes
     * @return array{bool, ?int} wiring status and stand-in rank
     */
    private static function route(array $walk, array $routes, string $id, string $kind, bool $root): array
    {
        if (!isset($routes[$id])) {
            return [$root || ($walk['wired'][$id] ?? false), null];
        }
        [$structural, $rank] = $routes[$id]['*'] ?? [false, 0];
        [$exact, $strength] = $routes[$id][$kind] ?? [false, 0];
        [$direct, $best] = max([!$root && $structural, $rank], [!$root && $exact, $strength]);
        return [!$direct, $best];
    }

    /**
     * Normalize a test declaration from either SQL projection. A node without a file has no path.
     * @return array{?string, string}
     */
    private static function declaration(mixed $path, mixed $name): array
    {
        return [is_string($path) ? $path : null, (string) $name];
    }

    /**
     * Record the starting components that are test code.
     *
     * Looked up per chunk of the level rather than loaded for the whole
     * project up front, so the search holds nothing beyond what it visited:
     * a project's full test set sat outside the visit bound.
     *
     * @param list<string> $nodeIds visited at distance zero
     * @return array<string, array{?string, string}>
     */
    private function startingTests(string $projectId, array $nodeIds, ?RequestBudget $budget): array
    {
        $details = [];
        sort($nodeIds, SORT_STRING);
        foreach (ChunkedInQuery::rows(
            $this->pdo,
            'SELECT c.node_id, ' . NodeQueries::SOURCE_PATH . ', source.display_name FROM classifications c JOIN nodes source ON source.id = c.node_id '
                . 'WHERE c.project_id = ? AND c.role = ? AND c.node_id IN (%s) GROUP BY c.node_id ORDER BY c.node_id',
            $nodeIds,
            [$projectId, ReportableComponent::TEST_ROLE],
            mode: PDO::FETCH_NUM,
            size: self::CHUNK,
            stopReason: $budget?->checkpoint(),
        ) as [$id, $path, $name]) {
            $details[(string) $id] = self::declaration($path, $name);
        }
        return $details;
    }

    /**
     * The dependants of one chunk of the frontier, streamed in target, source and edge order.
     *
     * Classify each source in this read. No later classification round trip
     * is needed when a bound cuts this chunk.
     * Read by target: with one target the rest of the order is the source
     * index's own, and SQLite walked every edge of the project in it to spare
     * a sort of the target's few, 100 ms a chunk on 100,000 edges.
     *
     * @param list<string> $targetIds @param list<string> $edgeKinds
     */
    private function dependantRows(string $projectId, array $targetIds, array $edgeKinds, int $minimumRank, bool $recover = false): PDOStatement
    {
        $statement = $this->pdo->prepare(sprintf(
            'SELECT e.target_id, e.source_id, e.kind, EXISTS (SELECT 1 FROM classifications c INDEXED BY classifications_project_node_idx ' .
            'WHERE c.project_id = e.project_id AND c.node_id = e.source_id AND c.role = ?), ' . NodeQueries::SOURCE_PATH . ', source.display_name, e.confidence, ' .
            'COALESCE(CASE WHEN e.file_id = source.file_id THEN e.start_line END, source.start_line) ' .
            'FROM edges e INDEXED BY edges_project_target_idx JOIN nodes source ON source.id = e.source_id WHERE e.project_id = ? AND e.target_id IN (%s) AND e.kind IN (%s) ' .
            'AND ' . ConfidenceRank::atLeast('e.confidence') . ' ' .
            'ORDER BY e.target_id, e.source_id, e.id' . ($recover ? ' LIMIT ' . self::CHUNK : ''),
            implode(',', array_fill(0, count($targetIds), '?')),
            implode(',', array_fill(0, count($edgeKinds), '?')),
        ));
        $statement->execute([ReportableComponent::TEST_ROLE, $projectId, ...$targetIds, ...$edgeKinds, $minimumRank]);
        return $statement;
    }
}
