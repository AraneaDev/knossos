<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Classification\ExampleModuleRule;
use Knossos\Scanner\Protocol\ConfidenceRank;
use Knossos\Store\ChunkedInQuery;
use Knossos\Store\EdgeQueries;
use Knossos\Store\SharedNodeKinds;
use Knossos\Store\SnapshotFacts;
use PDO;

/**
 * Every dead-code candidate in a project, found with the graph's own queries.
 *
 * The hub ranking reads a bounded window of nodes; a candidate drawn from it
 * was reported only when its name sorted inside the window. This finds the
 * nodes nothing references, and the nodes only tests reference, over the whole
 * project, then classifies them in chunks, checking a deadline between stages
 * so a very large project is cut short visibly, never silently.
 */
final readonly class DeadCodeCandidates extends AbstractArchitectureQueryService
{
    private const CHUNK = 500;

    /**
     * One page of the classified candidates in report order, how many there
     * are in all and how many of those only tests reach, the exclusion
     * tallies, the convention-excluded count, and whether the deadline cut the
     * search short.
     *
     * Report order is reachability class, `unreferenced` first, then canonical
     * name and id. The candidates only an untyped receiver makes possible
     * (`reason_code` `untyped_receiver`) are left out and counted in
     * `untyped_receiver`; with `$includeUntypedReceiver` they are listed
     * after all the others instead, in the same order among themselves.
     * `$confidence` `probable` leaves out the `possible` ones before anything
     * is counted or paged.
     *
     * Memory follows the page, not the project: the searches return ids only,
     * each chunk loads its own rows, and of each class only the first
     * `$offset + $limit` candidates are kept. Holding every candidate at once
     * exhausted PHP's default memory on a project of 50,000 of them.
     *
     * @param list<string> $edgeKinds
     * @param array<string, 'unreferenced'|'test_only'>|null $reachability what {@see self::reachability()} would find, from a caller that read every edge already; null searches for it
     * @return array{candidates: list<array<string, mixed>>, total: int, test_only: int, probable: int, untyped_receiver: int, excluded: array<string, int>, convention_excluded: int, truncated: bool}
     */
    public function find(string $projectId, array $edgeKinds, int $minConfidenceRank, bool $includeTests, int $deadline, string $confidence, int $offset, int $limit, ?string $pathPrefix = null, bool $includeAnnotated = false, bool $includeExamples = false, bool $includeUntypedReceiver = false, ?array $reachability = null): array
    {
        $found = [
            'kept' => ['unreferenced' => [], 'test_only' => [], 'untyped_unreferenced' => [], 'untyped_test_only' => []],
            'keep' => $offset + $limit, 'confidence' => $confidence,
            'total' => 0, 'test_only' => 0, 'probable' => 0, 'untyped_receiver' => 0, 'excluded' => [], 'convention_excluded' => 0, 'truncated' => false,
            'path_prefix' => $pathPrefix, 'include_annotated' => $includeAnnotated,
            'include_examples' => $includeExamples, 'example_excluded' => 0,
            'include_untyped_receiver' => $includeUntypedReceiver,
        ];
        $this->search($projectId, $edgeKinds, $minConfidenceRank, $includeTests, $deadline, $found, $reachability);
        $page = [];
        foreach ($found['kept'] as $kept) {
            $page = [...$page, ...self::ordered($kept)];
        }

        return [
            'candidates' => $this->hydrate($projectId, array_slice($page, $offset, $limit)),
            'total' => $found['total'], 'test_only' => $found['test_only'], 'probable' => $found['probable'],
            'untyped_receiver' => $found['untyped_receiver'], 'excluded' => $found['excluded'],
            'convention_excluded' => $found['convention_excluded'], 'truncated' => $found['truncated'],
            'example_excluded' => $found['example_excluded'],
        ];
    }

    /**
     * The classification of what the searches found, or were given, into
     * `$found`, until the deadline passes.
     *
     * @param list<string> $edgeKinds
     * @param array<string, mixed> $found
     * @param array<string, 'unreferenced'|'test_only'>|null $reachability
     */
    private function search(string $projectId, array $edgeKinds, int $minConfidenceRank, bool $includeTests, int $deadline, array &$found, ?array $reachability): void
    {
        $reachability = $this->now() > $deadline ? null : $reachability ?? $this->reachability($projectId, $edgeKinds, $minConfidenceRank, $includeTests, $deadline);
        if ($reachability === null) {
            $found['truncated'] = true;

            return;
        }
        $facts = new CandidateGraphFacts($this->pdo, $projectId, $edgeKinds, $minConfidenceRank);
        $analysis = new DeadCodeAnalysis($this->pdo, $this->clock);
        foreach (array_chunk($reachability, self::CHUNK, true) as $chunk) {
            if ($this->now() > $deadline) {
                $found['truncated'] = true;
                break;
            }
            $this->classifyChunk($projectId, $chunk, $facts, $analysis, $edgeKinds, $minConfidenceRank, $includeTests, $found);
        }
    }

    /**
     * Candidates in canonical-name order, then id, compared byte by byte as
     * the searches' SQL orders them.
     *
     * @param list<array<string, mixed>> $candidates
     * @return list<array<string, mixed>>
     */
    private static function ordered(array $candidates): array
    {
        usort($candidates, static fn(array $a, array $b): int => strcmp((string) $a['component']['canonical_name'], (string) $b['component']['canonical_name'])
            ?: strcmp((string) $a['component']['id'], (string) $b['component']['id']));

        return $candidates;
    }

    /**
     * One chunk: roles and boundaries loaded, the convention-discovered set
     * counted, the rest classified, counted, and kept when they can still
     * fall on the page. `$found` is taken by reference: returning it copied
     * everything kept so far once per chunk.
     *
     * @param array<string, string> $chunk id => reachability
     * @param list<string> $edgeKinds
     * @param array<string, mixed> $found
     */
    private function classifyChunk(string $projectId, array $chunk, CandidateGraphFacts $facts, DeadCodeAnalysis $analysis, array $edgeKinds, int $minConfidenceRank, bool $includeTests, array &$found): void
    {
        $ids = array_map('strval', array_keys($chunk));
        $rows = $this->rows($ids);
        $roles = $this->roles($ids);
        // Boundaries and degrees are read for the candidates alone: the rest,
        // test code above all, are counted here and dropped, and on a real
        // project they are most of the chunk.
        $kept = [];
        foreach ($chunk as $id => $reachability) {
            $row = $rows[$id] ?? null;
            if ($row === null) {
                continue;
            }
            $nodeRoles = $roles[$id] ?? [];
            // Asked about one part of the project, the rest is not counted
            // either: the totals describe the part.
            if ($found['path_prefix'] !== null && !str_starts_with((string) ($row['relative_path'] ?? ''), $found['path_prefix'])) {
                continue;
            }
            // Example code is kept to show how the product is used, and
            // nothing imports it by design.
            if (!$found['include_examples'] && in_array(ExampleModuleRule::ROLE, array_column($nodeRoles, 'role'), true)) {
                ++$found['example_excluded'];
                continue;
            }
            if ($analysis->isConventionExcluded($row, $nodeRoles)) {
                ++$found['convention_excluded'];
                continue;
            }
            if ($analysis->isCandidate($row, $nodeRoles)) {
                $kept[$id] = $reachability;
            }
        }
        $keptIds = array_map('strval', array_keys($kept));
        $boundaries = $this->boundaryNames($keptIds);
        $facts->degrees($keptIds);
        $provisional = [];
        foreach ($kept as $id => $reachability) {
            $row = $rows[$id];
            $nodeRoles = $roles[$id] ?? [];
            $provisional[$id] = [
                'component' => self::component((string) $id, $row, $nodeRoles, $boundaries[$id] ?? []),
                'row' => $row, 'roles' => $nodeRoles, 'out_degree' => $facts->outDegree((string) $id), 'reachability' => $reachability,
            ];
        }
        $classified = $analysis->classify($projectId, $provisional, $facts, $edgeKinds, $minConfidenceRank, $includeTests, $found['include_annotated']);
        foreach ($classified['candidates'] as $candidate) {
            // A large project's page of 100 filled with framework methods
            // marked only possible, hiding every probable candidate behind
            // them; the filter and the offset let a caller see past that.
            if ($found['confidence'] === 'probable' && $candidate['confidence'] !== 'probable') {
                continue;
            }
            // Possible only because some untyped receiver calls a member of
            // its name: on a Rust workspace nearly every method name is, and
            // nearly every such candidate had a caller. Left out unless asked
            // for, and then listed after every other candidate, so the page
            // leads with the stronger claims.
            $untyped = ($candidate['reason_code'] ?? null) === 'untyped_receiver';
            if ($untyped) {
                ++$found['untyped_receiver'];
                if (!$found['include_untyped_receiver']) {
                    continue;
                }
            }
            ++$found['total'];
            // Ordered by reachability class before name, so `limit` slices
            // along a meaningful line rather than an alphabetical accident:
            // test-only candidates that happen to sort first would otherwise
            // fill the page and hide every component nothing references at
            // all. `unreferenced` leads because it is the stronger claim.
            $class = $candidate['reachability'] === 'test_only' ? 'test_only' : 'unreferenced';
            if ($class === 'test_only') {
                ++$found['test_only'];
            }
            if ($untyped) {
                $class = 'untyped_' . $class;
            }
            if ($candidate['confidence'] === 'probable') {
                ++$found['probable'];
            }
            // Compact until the page is known: ordering reads only the id and
            // name, and hydrate() rebuilds the rest for the page.
            $candidate['component'] = ['id' => $candidate['component']['id'], 'canonical_name' => $candidate['component']['canonical_name']];
            $found['kept'][$class][] = $candidate;
            // Containers whose members only tests use turn test-only here, so
            // a class does not arrive in order; sorting and trimming at twice
            // the bound keeps its first candidates at amortized cost.
            if (count($found['kept'][$class]) > 2 * $found['keep']) {
                $found['kept'][$class] = array_slice(self::ordered($found['kept'][$class]), 0, $found['keep']);
            }
        }
        foreach ($classified['excluded'] as $reason => $count) {
            $found['excluded'][$reason] = ($found['excluded'][$reason] ?? 0) + $count;
        }
    }

    /**
     * The nodes to classify, in canonical-name order within each class: those
     * nothing refers to, then, unless tests count as use, those only tests and
     * examples do. Null when the deadline passes between the two searches.
     *
     * @param list<string> $edgeKinds
     * @return array<string, 'unreferenced'|'test_only'>|null
     */
    public function reachability(string $projectId, array $edgeKinds, int $minConfidenceRank, bool $includeTests, int $deadline): ?array
    {
        $unreferenced = array_fill_keys($this->unreferencedIds($projectId, $edgeKinds, $minConfidenceRank), 'unreferenced');
        if ($includeTests) {
            return $unreferenced;
        }

        return $this->now() > $deadline ? null : $unreferenced + array_fill_keys($this->testOnlyIds($projectId, $edgeKinds, $minConfidenceRank), 'test_only');
    }

    /**
     * Nodes of a reportable kind with no inbound edge of the selected kinds at
     * or above the floor, anywhere in the project.
     *
     * @param list<string> $edgeKinds
     * @return list<string>
     */
    private function unreferencedIds(string $projectId, array $edgeKinds, int $minConfidenceRank): array
    {
        return $this->candidateIds($projectId, $edgeKinds, $minConfidenceRank, 'NOT EXISTS (' . $this->inbound($edgeKinds) . ')');
    }

    /**
     * Nodes whose inbound edges of the selected kinds all come from test code:
     * reached, but only by something the product does not run.
     *
     * @param list<string> $edgeKinds
     * @return list<string>
     */
    private function testOnlyIds(string $projectId, array $edgeKinds, int $minConfidenceRank): array
    {
        // A reference from an example counts as a test's does: it shows the
        // product being used, which is not the product using it.
        $test = $this->pdo->quote(ReportableComponent::TEST_ROLE);
        $example = $this->pdo->quote(ExampleModuleRule::ROLE);
        $production = $this->inbound($edgeKinds)
            . " AND NOT EXISTS (SELECT 1 FROM classifications c WHERE c.node_id = e.source_id AND c.role IN ({$test}, {$example}))";

        return $this->candidateIds(
            $projectId,
            $edgeKinds,
            $minConfidenceRank,
            'EXISTS (' . $this->inbound($edgeKinds) . ') AND NOT EXISTS (' . $production . ')',
            2,
        );
    }

    /**
     * The reported page's candidates with their full components (kind, names,
     * origin, confidence, roles, boundaries), which classification leaves out.
     *
     * @param list<array<string, mixed>> $candidates
     * @return list<array<string, mixed>>
     */
    private function hydrate(string $projectId, array $candidates): array
    {
        $ids = array_map(static fn(array $candidate): string => (string) $candidate['component']['id'], $candidates);
        $rows = $this->rows($ids);
        $roles = $this->roles($ids);
        $boundaries = $this->boundaryNames($ids);
        foreach ($candidates as $index => $candidate) {
            $id = (string) $candidate['component']['id'];
            if (isset($rows[$id])) {
                $candidates[$index]['component'] = self::component($id, $rows[$id], $roles[$id] ?? [], $boundaries[$id] ?? []);
            }
            if ($candidate['reachability'] === 'test_only') {
                $candidates[$index] += $this->testReach($projectId, $id);
            }
        }

        return $candidates;
    }

    /**
     * Where the tests reach a test-only candidate: the first test reference
     * to it, by file and line, and how many there are. A container whose
     * members only tests use has none of its own, and says so with a count
     * of 0.
     *
     * @return array{test_reference: ?array{path: ?string, line: ?int}, test_reference_count: int}
     */
    private function testReach(string $projectId, string $id): array
    {
        $statement = $this->pdo->prepare(
            'SELECT ' . EdgeEvidencePath::sql() . ' AS relative_path, e.start_line FROM edges e '
            . 'LEFT JOIN files f ON f.id = e.file_id '
            . "WHERE e.project_id = ? AND e.target_id = ? AND e.kind <> 'contains' AND " . SnapshotFacts::nativeSql('edges', 'e') . ' '
            . 'AND EXISTS (SELECT 1 FROM classifications c WHERE c.project_id = e.project_id AND c.node_id = e.source_id AND c.role IN (?, ?)) '
            . 'ORDER BY relative_path, e.start_line',
        );
        $statement->execute([$projectId, $id, ReportableComponent::TEST_ROLE, ExampleModuleRule::ROLE]);
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        $first = $rows[0] ?? null;

        return [
            'test_reference' => $first === null ? null : [
                'path' => $first['relative_path'] === null ? null : (string) $first['relative_path'],
                'line' => $first['start_line'] === null ? null : (int) $first['start_line'],
            ],
            'test_reference_count' => count($rows),
        ];
    }

    /**
     * A candidate's component as architecture_health reports it.
     *
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $roles
     * @param list<array<string, mixed>> $boundaries
     * @return array<string, mixed>
     */
    private static function component(string $id, array $row, array $roles, array $boundaries): array
    {
        return [
            'id' => $id, 'kind' => $row['kind'], 'canonical_name' => $row['canonical_name'],
            'display_name' => $row['display_name'], 'origin' => $row['origin'], 'confidence' => $row['confidence'],
            'roles' => $roles, 'boundaries' => $boundaries,
        ];
    }

    /**
     * The ids of nodes of reportable kinds matching `$condition`, which binds
     * the edge kinds and the confidence floor `$inboundUses` times, in
     * canonical-name order.
     *
     * @param list<string> $edgeKinds
     * @return list<string>
     */
    private function candidateIds(string $projectId, array $edgeKinds, int $minConfidenceRank, string $condition, int $inboundUses = 1): array
    {
        $kinds = implode(',', array_fill(0, count(DeadCodeAnalysis::CANDIDATE_KINDS), '?'));
        $statement = $this->pdo->prepare(
            'SELECT n.id FROM nodes n '
            . sprintf('WHERE n.project_id = ? AND %s AND n.kind IN (%s) AND ', SnapshotFacts::nativeSql('nodes', 'n'), $kinds) . $condition
            . ' ORDER BY n.canonical_name, n.id',
        );
        $inbound = [];
        for ($use = 0; $use < $inboundUses; ++$use) {
            $inbound = [...$inbound, ...$edgeKinds, $minConfidenceRank];
        }
        $statement->execute([$projectId, ...DeadCodeAnalysis::CANDIDATE_KINDS, ...$inbound]);

        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * The node rows of `$ids`, keyed by id, with the columns classification
     * and evidence read. Loaded per chunk, and for the reported page.
     *
     * @param list<string> $ids
     * @return array<string, array<string, mixed>>
     */
    public function rows(array $ids): array
    {
        $rows = [];
        $sql = 'SELECT n.id, n.language, n.kind, n.canonical_name, n.display_name, n.origin, n.confidence, n.attributes_json, '
            . 'n.start_line, n.end_line, f.relative_path FROM nodes n LEFT JOIN files f ON f.id = n.file_id AND ' . SharedNodeKinds::ownedByFileSql('n.kind') . ' WHERE n.id IN (%s) AND ' . SnapshotFacts::nativeSql('nodes', 'n');
        foreach (ChunkedInQuery::rows($this->pdo, $sql, array_values(array_unique($ids)), size: self::CHUNK) as $row) {
            $rows[(string) $row['id']] = $row;
        }

        return $rows;
    }

    /**
     * An inbound edge of the selected kinds at or above the floor, as a
     * correlated subquery on `n`.
     *
     * @param list<string> $edgeKinds
     */
    private function inbound(array $edgeKinds): string
    {
        return 'SELECT 1 FROM edges e WHERE e.project_id = n.project_id AND e.target_id = n.id AND ' . SnapshotFacts::nativeSql('edges', 'e') . ' '
            . 'AND ' . EdgeQueries::kindFilteredIn('e.kind', $edgeKinds) . ' '
            . 'AND ' . ConfidenceRank::atLeast('e.confidence');
    }
}
