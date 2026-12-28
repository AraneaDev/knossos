<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Store\ChunkedInQuery;
use Knossos\Store\NodeQueries;
use PDO;

/**
 * A component's blast radius as rings: what depends on it directly (one
 * hop), through one other component (two hops), and further (three hops and
 * more), each ring with how many of its components a test reaches and the
 * test files that do.
 *
 * The rings are {@see ImpactAnalysisQuery::impactAnalysis()}'s dependants,
 * the answer `impact_analysis` gives the agent, read with far more of them
 * ({@see self::DEPENDENTS}) and grouped by distance; a test component is no
 * member of a ring but the tests' own. A component is reached by a test when
 * a test depends on it, directly or through others the walk found: worked out
 * over every edge the walk read. A member no such test reaches gets a test
 * search of its own, {@see self::TEST_REACH} hops past the last ring, so a
 * component near the edge is as tested as one near the middle. Read-only,
 * never scans.
 */
final readonly class BlastRadiusService
{
    /** How many hops the rings go out. */
    public const DEPTH = 6;

    /**
     * How many hops past the last ring the search goes on, for tests alone: a
     * component near the edge is as tested as one near the middle when its
     * test stands a few hops further out.
     */
    public const TEST_REACH = 4;

    /** The most dependents read. */
    private const DEPENDENTS = ImpactAnalysisQuery::MAX_LIMIT;

    /** How long the search may take. */
    private const TIMEOUT_MS = 2000;

    /** Components and tests named per ring. */
    public const NAMED = 12;

    /**
     * @param PDO $pdo an existing, migrated graph database
     * @param int $dependents the most dependents read; {@see self::DEPENDENTS} unless a test gives its own
     * @param int $testSearchMs how long each of the tests' own searches may take; {@see self::TIMEOUT_MS} unless a
     *                          test gives its own
     */
    public function __construct(private PDO $pdo, private int $dependents = self::DEPENDENTS, private int $testSearchMs = self::TIMEOUT_MS) {}

    /**
     * The rings around `$component` in the project owning `$path`; `unscanned`,
     * or `not-found` when no one component goes by that name.
     *
     * `truncated` is the core's: a bound (the dependents read, the time, a
     * hub's inbound edges) cut the walk, each named in `truncation_reasons`.
     * `tests_partial` says the tests' own searches ran out of time, so a
     * member marked untested may have a test no search reached.
     *
     * @return array<string, mixed>
     */
    public function rings(string $path, string $component): array
    {
        $envelope = ['project_id' => null, 'snapshot_id' => null, 'component' => null, 'rings' => [], 'truncated' => false, 'truncation_reasons' => [], 'tests_partial' => false];

        return PaneProject::answer($this->pdo, $path, $envelope, fn(array $project, array $envelope): array => $this->ringsIn($project['id'], $envelope, $component));
    }

    /**
     * The rings around `$component` in the scanned project `$id`, in `$envelope`.
     *
     * @param array<string, mixed> $envelope
     *
     * @return array<string, mixed>
     */
    private function ringsIn(string $id, array $envelope, string $component): array
    {
        $target = $this->component($id, $component);
        if ($target === null) {
            return ['status' => 'not-found'] + $envelope;
        }
        $impact = (new ImpactAnalysisQuery($this->pdo))->impactAnalysis($id, (string) $target['id'], self::DEPTH, $this->dependents, timeoutMs: self::TIMEOUT_MS, rings: true, byFile: false, links: true);
        $hop = [];
        $confidence = [];
        $viaMember = [];
        foreach ($impact->data['dependants'] as $row) {
            $node = (string) $row['node']['id'];
            $hop[$node] = (int) $row['distance'];
            $confidence[$node] = (string) $row['path_confidence'];
            if (isset($row['via_member'])) {
                $viaMember[$node] = (string) $row['via_member'];
            }
        }
        $out = [];
        foreach ($impact->data['links'] as [$source, $into]) {
            $out[$source][] = $into;
        }
        $ids = array_map('strval', array_keys($hop));
        $roles = $this->roles($ids);
        $tests = array_flip(array_filter($ids, static fn(string $node): bool => ReportableComponent::isTest($roles[$node] ?? [])));
        $reached = self::reachedByTests(array_keys($tests), $out);
        // Everything some test reaches.
        $covered = $reached === [] ? [] : array_replace(...array_values($reached));
        // The walk stops at the last ring: each member no test it read reaches gets a search of its own, as far
        // out as the tests' reach.
        [$beyond, $beyondCut] = $this->testsBeyond($id, $hop, $tests, $covered);
        $covered += array_fill_keys(array_keys($beyond), true);
        // A test calls what a module holds, never the module itself.
        [$held, $unheld] = $this->modulesHoldingTested($id, $ids, $covered);
        // What such a module holds outside the walk is searched for tests of its own, as a member is.
        [$inside, $insideCut] = $this->testsInside($id, $unheld);
        $beyond += $inside;
        $covered += array_fill_keys(array_keys($held), true) + array_fill_keys(array_keys($inside), true);
        [$far, $farCut] = $this->testsPastTheWalk($id, $hop, $tests, $out);
        $labels = BoundaryLabels::load($this->pdo, $id)->forNodes([(string) $target['id'], ...$ids]);
        $places = $this->places([...$ids, ...array_keys(array_replace([], ...array_values($beyond))), ...array_keys($far)]);
        $named = fn(string $node): array => ['name' => (string) $places[$node]['display_name'], 'canonical_name' => (string) $places[$node]['canonical_name'], 'kind' => (string) $places[$node]['kind'],
            'path' => $places[$node]['path'], 'line' => $places[$node]['line'], 'boundary' => $labels[$node] ?? null,
            'confidence' => $confidence[$node], 'via_member' => $viaMember[$node] ?? null];
        $rings = [];
        $presentation = [];
        foreach ($impact->data['rings'] as $core) {
            $ring = (int) $core['hop'];
            $in = static fn(string $node): bool => $ring < 3 ? $hop[$node] === $ring : $hop[$node] >= 3;
            $members = array_values(array_filter($ids, static fn(string $node): bool => $in($node) && !isset($tests[$node])));
            // Built once per ring, not once per test it is checked against.
            $memberSet = array_flip($members);
            $testedSet = array_intersect_key($covered, $memberSet);
            // The untested first: they are what a change there would break unseen.
            usort($members, static fn(string $a, string $b): int => [isset($testedSet[$a]) ? 1 : 0, $places[$a]['canonical_name']] <=> [isset($testedSet[$b]) ? 1 : 0, $places[$b]['canonical_name']]);
            // A test is its file: the nearest of its components says how far out it stands.
            $files = [];
            foreach (self::ringTests($ring, $memberSet, $tests, $reached, $beyond, $held, $far, $hop) as $test => $at) {
                $file = $places[$test]['path'] ?? $places[$test]['canonical_name'];
                $files[$file] = min($files[$file] ?? PHP_INT_MAX, $at);
            }
            uksort($files, static fn(string $a, string $b): int => [$files[$a], $a] <=> [$files[$b], $b]);
            $index = count($rings);
            $presentation["rings.$index.items"] = \Knossos\Result\Presentation::list(count($members), min(self::NAMED, count($members)));
            $presentation["rings.$index.tests.items"] = \Knossos\Result\Presentation::list(count($files), min(self::NAMED, count($files)));
            $rings[] = [
                'hop' => $ring,
                'count' => (int) $core['count'],
                'tested' => count($testedSet),
                'by_confidence' => $core['by_confidence'],
                'items' => array_map(static fn(string $node): array => $named($node) + ['tested' => isset($testedSet[$node])], array_slice($members, 0, self::NAMED)),
                'tests' => ['count' => count($files), 'items' => array_map(static fn(string $file, int $at): array => ['path' => $file, 'hop' => $at], array_keys(array_slice($files, 0, self::NAMED, true)), array_slice($files, 0, self::NAMED, true))],
            ];
        }
        $reason = $impact->data['bounds']['truncation_reason'] ?? null;

        return [
            'status' => 'ok',
            'component' => ['name' => (string) $target['display_name'], 'canonical_name' => (string) $target['canonical_name'], 'kind' => (string) $target['kind'], 'boundary' => $labels[(string) $target['id']] ?? null],
            'rings' => $rings,
            'sections' => ['rings' => $impact->answer, 'tests' => QueryCoverage::search($beyondCut || $farCut || $insideCut ? ['test_search_limit'] : [], $covered !== [])],
            'presentation' => $presentation,
            'bounds' => $impact->bounds,
            'truncated' => $impact->truncated,
            'truncation_reasons' => $reason === null ? [] : [(string) $reason],
            'tests_partial' => $beyondCut || $farCut || $insideCut,
        ] + $envelope;
    }

    /**
     * The tests standing past the walk's outermost level, within
     * {@see self::TEST_REACH} hops of the last ring, each with its hop from
     * the target and the rings it reaches into: those whose members the
     * component it reaches depends on, over the edges the walk read. One
     * search per set of rings, from every component on that level reaching
     * just those.
     *
     * @param array<string, int> $hop each dependent's hop
     * @param array<string, int> $tests the tests the walk read
     * @param array<string, list<string>> $out the edges the walk read, source to its targets
     * @return array{0: array<string, array{hop: int, rings: array<int, true>}>, 1: bool} test id => its hop and
     *         rings, and whether a search ran out of time
     */
    private function testsPastTheWalk(string $projectId, array $hop, array $tests, array $out): array
    {
        $members = array_diff_key($hop, $tests);
        if ($members === []) {
            return [[], false];
        }
        $outermost = max($members);
        // What reaches each ring's members, over the edges read backwards.
        $into = [];
        foreach ($out as $source => $targets) {
            foreach ($targets as $target) {
                $into[$target][] = (string) $source;
            }
        }
        $reaching = [];
        foreach ([1, 2, 3] as $ring) {
            $queue = array_map('strval', array_keys(array_filter($members, static fn(int $at): bool => min(3, $at) === $ring)));
            $seen = array_fill_keys($queue, true);
            while ($queue !== []) {
                foreach ($into[array_pop($queue)] ?? [] as $source) {
                    if (!isset($seen[$source])) {
                        $seen[$source] = true;
                        $queue[] = $source;
                    }
                }
            }
            $reaching[$ring] = $seen;
        }
        $groups = [];
        foreach (array_keys($members, $outermost, true) as $node) {
            $rings = array_keys(array_filter($reaching, static fn(array $seen): bool => isset($seen[(string) $node])));
            $groups[implode(',', $rings)][] = (string) $node;
        }
        $deadline = hrtime(true) + $this->testSearchMs * 1_000_000;
        $search = new TestReachSearch($this->pdo);
        $far = [];
        $cut = false;
        foreach ($groups as $rings => $level) {
            $searched = $search->search($projectId, $level, self::DEPTH + self::TEST_REACH - $outermost, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, $deadline);
            $cut = $cut || $searched['truncation_reasons'] !== [];
            foreach ($searched['tests'] as $test => $distance) {
                $test = (string) $test;
                if (isset($hop[$test])) {
                    continue;
                }
                $far[$test] = [
                    'hop' => min($far[$test]['hop'] ?? PHP_INT_MAX, $outermost + $distance),
                    'rings' => ($far[$test]['rings'] ?? []) + array_fill_keys(array_map('intval', explode(',', (string) $rings)), true),
                ];
            }
        }

        return [$far, $cut];
    }

    /**
     * The tests the walk left unread, for each ring member no test it read
     * reaches: past the last ring, or past a bound that cut it. One search
     * from the member alone, stopped at the first level a test stands at, out
     * to `DEPTH + TEST_REACH` hops counted from the target, the nearest
     * members first. Within a {@see self::TIMEOUT_MS} of its own; a member the
     * time does not reach stays untested, as the walk alone left it.
     *
     * @param array<string, int> $hop each dependent's hop
     * @param array<string, int> $tests the tests the walk read
     * @param array<string, true> $covered what those tests reach
     * @return array{0: array<string, array<string, int>>, 1: bool} member id => test id => hops from the member, and
     *         whether the time ran out before every member was searched
     */
    private function testsBeyond(string $projectId, array $hop, array $tests, array $covered): array
    {
        $deadline = hrtime(true) + $this->testSearchMs * 1_000_000;
        $search = new TestReachSearch($this->pdo);
        $members = array_filter($hop, static fn(int $at, string $node): bool => $at <= self::DEPTH && !isset($tests[$node]) && !isset($covered[$node]), ARRAY_FILTER_USE_BOTH);
        asort($members);
        $beyond = [];
        foreach ($members as $member => $at) {
            if (hrtime(true) > $deadline) {
                return [$beyond, true];
            }
            $searched = $search->search($projectId, [(string) $member], self::DEPTH + self::TEST_REACH - $at, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, $deadline, first: true);
            if ($searched['tests'] !== []) {
                $beyond[(string) $member] = $searched['tests'];
            } elseif ($searched['truncation_reasons'] !== []) {
                return [$beyond, true];
            }
        }

        return [$beyond, false];
    }

    /**
     * The modules among `$ids` no test reaches that hold, at any depth,
     * something one does, each with what it holds that is tested: a test
     * calls a module's functions and classes, never the module, so the
     * module is tested through them, and a module through a module it holds.
     *
     * @param list<string> $ids
     * @param array<string, true> $covered what the tests reach
     * @return array{0: array<string, list<string>>, 1: array<string, list<string>>} module id => the tested
     *         nodes it holds, and for each other module what it holds
     */
    private function modulesHoldingTested(string $projectId, array $ids, array $covered): array
    {
        $modules = [];
        foreach (ChunkedInQuery::rows($this->pdo, "SELECT id FROM nodes WHERE kind = 'module' AND id IN (%s)", $ids, mode: PDO::FETCH_COLUMN) as $module) {
            if (!isset($covered[(string) $module])) {
                $modules[] = (string) $module;
            }
        }
        // What each module holds, read once for every module below them, then walked from each.
        $children = [];
        $frontier = $modules;
        $read = array_flip($modules);
        $sql = "SELECT source_id, target_id FROM edges INDEXED BY edges_project_source_idx WHERE project_id = ? AND kind = 'contains' AND source_id IN (%s)";
        while ($frontier !== []) {
            $next = [];
            foreach (ChunkedInQuery::rows($this->pdo, $sql, $frontier, [$projectId], mode: PDO::FETCH_NUM) as [$source, $target]) {
                $children[(string) $source][] = (string) $target;
                // What a test reaches is tested, whatever it holds.
                if (!isset($covered[(string) $target]) && !isset($read[(string) $target])) {
                    $read[(string) $target] = true;
                    $next[] = (string) $target;
                }
            }
            $frontier = $next;
        }
        $held = [];
        $unheld = [];
        foreach ($modules as $module) {
            $holds = [];
            $seen = [$module => true];
            $stack = $children[$module] ?? [];
            while ($stack !== []) {
                $node = array_pop($stack);
                if (isset($seen[$node])) {
                    continue;
                }
                $seen[$node] = true;
                if (isset($covered[$node])) {
                    $holds[] = $node;
                } else {
                    array_push($stack, ...($children[$node] ?? []));
                }
            }
            if ($holds !== []) {
                $held[$module] = $holds;
            } else {
                $unheld[$module] = array_keys(array_diff_key($seen, [$module => true]));
            }
        }

        return [$held, $unheld];
    }

    /**
     * The tests that reach what each module holds, for the modules whose
     * tested contents the walk did not read: from all of it at once,
     * {@see self::TEST_REACH} hops out, stopped at the first level a test
     * stands at. Searched no further, so it costs a fraction of the rings.
     *
     * @param array<string, list<string>> $unheld module id => what it holds
     * @return array{0: array<string, array<string, int>>, 1: bool} module id => test id => hops from the module,
     *         and whether the time ran out before every module was searched
     */
    private function testsInside(string $projectId, array $unheld): array
    {
        $deadline = hrtime(true) + $this->testSearchMs * 1_000_000;
        $search = new TestReachSearch($this->pdo);
        $found = [];
        foreach (array_filter($unheld) as $module => $inside) {
            if (hrtime(true) > $deadline) {
                return [$found, true];
            }
            $searched = $search->search($projectId, $inside, self::TEST_REACH, AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, $deadline, first: true);
            if ($searched['tests'] !== []) {
                $found[$module] = $searched['tests'];
            } elseif ($searched['truncation_reasons'] !== []) {
                return [$found, true];
            }
        }

        return [$found, false];
    }

    /**
     * The tests that reach a ring's members, each at the hop it stands at:
     * a test the walk read, one a member's own search found, one that tests
     * what a member module holds, and one past the walk that reaches the ring.
     *
     * @param array<string, int> $memberSet the ring's members, by id
     * @param array<string, int> $tests the tests the walk read
     * @param array<string, array<string, true>> $reached what each of those tests reaches
     * @param array<string, array<string, int>> $beyond member id => test id => hops from the member
     * @param array<string, list<string>> $held module id => the tested nodes it holds
     * @param array<string, array{hop: int, rings: array<int, true>}> $far the tests past the walk
     * @param array<string, int> $hop each found component's hop
     * @return array<string, int> test id => the nearest hop it stands at
     */
    private static function ringTests(int $ring, array $memberSet, array $tests, array $reached, array $beyond, array $held, array $far, array $hop): array
    {
        $at = [];
        $stand = static function (string $test, int $hops) use (&$at): void {
            $at[$test] = min($at[$test] ?? PHP_INT_MAX, $hops);
        };
        // A module tested through what it holds is tested by what tests that.
        $through = array_merge([], ...array_values(array_intersect_key($held, $memberSet)));
        $reachedSet = $memberSet + array_flip($through);
        foreach (array_keys($tests) as $test) {
            if (array_intersect_key($reached[$test], $reachedSet) !== []) {
                $stand((string) $test, $hop[$test]);
            }
        }
        foreach ([...array_keys($memberSet), ...$through] as $node) {
            foreach ($beyond[$node] ?? [] as $test => $distance) {
                $stand((string) $test, $hop[$node] + $distance);
            }
        }
        foreach ($far as $test => $past) {
            if (isset($past['rings'][$ring])) {
                $stand((string) $test, $past['hop']);
            }
        }

        return $at;
    }

    /**
     * Each node's roles, by id.
     *
     * @param list<string> $ids
     * @return array<string, list<string>>
     */
    private function roles(array $ids): array
    {
        $roles = [];
        foreach (ChunkedInQuery::rows($this->pdo, 'SELECT node_id, role FROM classifications WHERE node_id IN (%s)', $ids, mode: PDO::FETCH_NUM) as [$node, $role]) {
            $roles[(string) $node][] = (string) $role;
        }

        return $roles;
    }

    /**
     * The one component `$query` names (its full name, else its short name
     * when only one goes by it), or null.
     *
     * @return array<string, mixed>|null
     */
    private function component(string $projectId, string $query): ?array
    {
        foreach (['canonical_name', 'display_name'] as $column) {
            $statement = $this->pdo->prepare(sprintf('SELECT id, kind, canonical_name, display_name FROM nodes WHERE project_id = :project AND %s = :query LIMIT 2', $column));
            $statement->execute(['project' => $projectId, 'query' => $query]);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) === 1) {
                return $rows[0];
            }
            if ($rows !== []) {
                return null;
            }
        }

        return null;
    }

    /**
     * What each test reaches among the components found, by the edges read
     * between them, from the test outwards, by id.
     *
     * @param list<string> $tests
     * @param array<string, list<string>> $out each found component's targets among them
     * @return array<string, array<string, true>>
     */
    private static function reachedByTests(array $tests, array $out): array
    {
        $reached = [];
        foreach ($tests as $test) {
            $seen = [];
            $queue = $out[$test] ?? [];
            while ($queue !== []) {
                $node = array_pop($queue);
                if (isset($seen[$node])) {
                    continue;
                }
                $seen[$node] = true;
                array_push($queue, ...($out[$node] ?? []));
            }
            $reached[$test] = $seen;
        }

        return $reached;
    }

    /**
     * Each node's names, kind and place (file and first line), by id.
     *
     * @param list<string> $ids
     * @return array<string, array{display_name: string, canonical_name: string, kind: string, path: string|null, line: int|null}>
     */
    private function places(array $ids): array
    {
        return array_map(static fn(array $place): array => ['display_name' => (string) $place['display_name']] + $place, NodeQueries::places($this->pdo, $ids));
    }
}
