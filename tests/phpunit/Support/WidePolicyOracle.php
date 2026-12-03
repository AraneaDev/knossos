<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Support;

use Closure;
use Knossos\Query\EdgeEvidencePath;
use Knossos\Scanner\Protocol\ConfidenceRank;
use Knossos\Store\EdgeQueries;
use Knossos\Store\EnrichedFacts;
use Knossos\Store\SharedNodeKinds;
use PDO;

/**
 * The policy check as it ran before 0.57: one wide joined row per edge (both
 * ends' names and kinds, the target's attributes and the evidence path), and
 * every policy weighed edge by edge. Kept as the oracle the narrow stream is
 * compared against, so a rewrite that changes what the check reports shows
 * up as a difference rather than as a passing test.
 *
 * It takes the compiled policies the check reports (`policies_evaluated`), so
 * the two are compared on the evaluation alone, and it has no clock: callers
 * compare runs that finish inside their time budget.
 */
final class WidePolicyOracle
{
    private function __construct() {}

    /**
     * The check's `violations`, `bounds` (without `limit` and `timeout_ms`), evidence and truncation flag.
     *
     * @param list<array{id: string, from_boundary_id: string, allow_target_ids: list<string>, deny_target_ids: list<string>, edge_kinds: list<string>}> $evaluated
     * @param list<string> $sourceFiles
     * @param list<string> $touchingIds
     * @param (Closure(array<string, mixed>): bool)|null $include
     * @return array{violations: list<array<string, mixed>>, edges_examined: int, violation_count: int, truncation_reasons: list<string>, evidence: list<array<string, mixed>>}
     */
    public static function check(PDO $pdo, string $projectId, array $evaluated, string $minConfidence, int $limit, int $maxEdges, array $sourceFiles = [], array $touchingIds = [], ?Closure $include = null): array
    {
        $compiled = array_map(static fn(array $policy): array => [
            'id' => $policy['id'], 'from_id' => $policy['from_boundary_id'], 'allow' => $policy['allow_target_ids'],
            'deny' => $policy['deny_target_ids'], 'edge_kinds' => $policy['edge_kinds'],
        ], $evaluated);
        $allKinds = array_values(array_unique(array_merge([], ...array_column($compiled, 'edge_kinds'))));
        sort($allKinds, SORT_STRING);
        $statement = self::wideEdges($pdo, $projectId, $allKinds, ConfidenceRank::rank($minConfidence), $maxEdges, $sourceFiles, $touchingIds);
        $boundaries = self::boundaryNames($pdo, $projectId);
        $governing = [];
        foreach ($compiled as $index => $policy) {
            $governing[$policy['from_id']][$index] = $policy;
        }
        $reasons = [];
        $violations = [];
        $evidence = [];
        $violationCount = 0;
        $edgesExamined = 0;
        while (($edge = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            if ($edgesExamined >= $maxEdges) {
                $reasons['edge_limit'] = true;
                break;
            }
            ++$edgesExamined;
            if ($include !== null && !$include($edge)) {
                continue;
            }
            $sourceBoundaryIds = array_column($boundaries[$edge['source_id']] ?? [], 'id');
            $applicable = [];
            foreach ($sourceBoundaryIds as $boundaryId) {
                $applicable += $governing[$boundaryId] ?? [];
            }
            ksort($applicable);
            $targetBoundaryIds = array_column($boundaries[$edge['target_id']] ?? [], 'id');
            $effectiveTargets = $targetBoundaryIds !== [] ? $targetBoundaryIds
                : [str_starts_with((string) $edge['target_kind'], SharedNodeKinds::EXTERNAL_PREFIX) || (int) $edge['target_external'] === 1 ? '@external' : '@unassigned'];
            foreach ($applicable as $policy) {
                $why = self::violationReasons($policy, (string) $edge['kind'], $sourceBoundaryIds, $effectiveTargets);
                if ($why === []) {
                    continue;
                }
                ++$violationCount;
                if (count($violations) >= $limit) {
                    $reasons['result_limit'] = true;
                    continue;
                }
                $violations[] = [
                    'policy_id' => $policy['id'],
                    'relationship' => [
                        'id' => $edge['id'], 'kind' => $edge['kind'], 'confidence' => $edge['confidence'],
                        'origin' => $edge['origin'], 'source_id' => $edge['source_id'], 'target_id' => $edge['target_id'],
                    ],
                    'source' => ['id' => $edge['source_id'], 'kind' => $edge['source_kind'], 'canonical_name' => $edge['source_name']],
                    'target' => ['id' => $edge['target_id'], 'kind' => $edge['target_kind'], 'canonical_name' => $edge['target_name']],
                    'source_boundaries' => $boundaries[$edge['source_id']] ?? [],
                    'target_boundaries' => $boundaries[$edge['target_id']] ?? [],
                    'reasons' => $why,
                ];
                if ($edge['relative_path'] !== null && count($evidence) < $limit) {
                    $evidence[] = [
                        'policy_id' => $policy['id'], 'edge_id' => $edge['id'], 'path' => $edge['relative_path'],
                        'start_line' => $edge['start_line'], 'end_line' => $edge['end_line'],
                    ];
                }
            }
        }

        return [
            'violations' => $violations, 'edges_examined' => $edgesExamined, 'violation_count' => $violationCount,
            'truncation_reasons' => array_keys($reasons), 'evidence' => $evidence,
        ];
    }

    /**
     * The pre-0.57 rule for one edge and one policy, unchanged.
     *
     * @param array{id: string, from_id: string, allow: list<string>, deny: list<string>, edge_kinds: list<string>} $policy
     * @param list<string> $sourceBoundaryIds
     * @param list<string> $effectiveTargets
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

    /**
     * Every node's boundaries, named, in the order the check lists them.
     *
     * @return array<string, list<array{id: string, name: string, source: string}>>
     */
    private static function boundaryNames(PDO $pdo, string $projectId): array
    {
        $statement = $pdo->prepare(
            'SELECT bm.node_id, b.id, b.name, b.source FROM boundary_memberships bm JOIN boundaries b ON b.id = bm.boundary_id ' .
            'WHERE bm.project_id = :project ORDER BY bm.node_id, b.source, b.name',
        );
        $statement->execute(['project' => $projectId]);
        $result = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $result[$row['node_id']][] = ['id' => $row['id'], 'name' => $row['name'], 'source' => $row['source']];
        }

        return $result;
    }

    /**
     * The pre-0.57 statement: every column a violation record reads, for every edge.
     *
     * @param list<string> $kinds
     * @param list<string> $sourceFiles
     * @param list<string> $touchingIds
     */
    private static function wideEdges(PDO $pdo, string $projectId, array $kinds, int $confidenceRank, int $maxEdges, array $sourceFiles, array $touchingIds): \PDOStatement
    {
        $placeholders = static fn(array $values): string => implode(',', array_fill(0, count($values), '?'));
        $statement = $pdo->prepare(
            'SELECT e.id, e.kind, e.source_id, e.target_id, e.confidence, e.origin, e.start_line, e.end_line, ' .
            EdgeEvidencePath::sql() . ' AS relative_path, source.kind AS source_kind, source.canonical_name AS source_name, ' .
            'target.kind AS target_kind, target.canonical_name AS target_name, ' .
            "json_extract(target.attributes_json, '$.external') AS target_external FROM edges e " .
            ($sourceFiles === [] && $touchingIds === [] ? EdgeQueries::sourceOrderHint($pdo, $projectId, $kinds) . ' ' : '') .
            'JOIN nodes source ON source.id = e.source_id JOIN nodes target ON target.id = e.target_id ' .
            'LEFT JOIN files f ON f.id = e.file_id WHERE e.project_id = ? AND ' . EnrichedFacts::excludeSql('e') . ' ' .
            sprintf('AND e.kind IN (%s) ', $placeholders($kinds)) .
            'AND ' . ConfidenceRank::atLeast('e.confidence') . ' ' .
            ($sourceFiles === [] ? '' : sprintf(
                'AND source.file_id IN (SELECT id FROM files WHERE project_id = ? AND relative_path IN (%s)) ',
                $placeholders($sourceFiles),
            ) . 'AND ' . SharedNodeKinds::ownedByFileSql('source.kind') . ' ') .
            ($touchingIds === [] ? '' : 'AND (e.source_id IN (SELECT value FROM json_each(?)) OR e.target_id IN (SELECT value FROM json_each(?))) ') .
            'ORDER BY e.source_id, e.target_id, e.kind, e.id LIMIT ?',
        );
        $scope = $sourceFiles === [] ? [] : [$projectId, ...$sourceFiles];
        if ($touchingIds !== []) {
            $touching = json_encode(array_values($touchingIds), JSON_THROW_ON_ERROR);
            $scope = [...$scope, $touching, $touching];
        }
        foreach ([$projectId, ...$kinds, $confidenceRank, ...$scope, $maxEdges + 1] as $index => $value) {
            $statement->bindValue($index + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->execute();

        return $statement;
    }
}
