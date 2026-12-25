<?php

declare(strict_types=1);

namespace Knossos\Query;

use InvalidArgumentException;
use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use Knossos\Store\EnrichedFacts;
use Knossos\Store\SnapshotFacts;
use PDO;

/**
 * The graph at a glance: what it holds, and how the project is partitioned.
 *
 * Counts and listings only, none of them a traversal, so nothing here needs
 * the node, edge and time bounds the walks carry. The walks themselves live
 * apart, one question each: {@see FlowQuery}, {@see ImpactAnalysisQuery},
 * {@see DependencyCycleQuery} and {@see ArchitectureHealthQuery}.
 *
 * Node, relationship and role counts leave out what an enricher contributed
 * and the test doubles and test cases a scan derives from test code
 * ({@see SnapshotFacts}): the summary describes the native architecture.
 */
final readonly class GraphSummaryQuery extends AbstractArchitectureQueryService
{
    /** Node, relationship, role, and language counts: the orientation query for an unfamiliar codebase. */
    public function architectureSummary(string $projectId, int $limit = 50): ResultEnvelope
    {
        self::assertLimit($limit);
        $project = $this->project($projectId);
        $ranked = [
            'node_kinds' => $this->counts('nodes', $projectId),
            'edge_kinds' => $this->counts('edges', $projectId),
            'languages' => $this->counts('files', $projectId, 'language'),
            'roles' => $this->counts('classifications', $projectId, 'role'),
        ];
        $diagnostics = $this->scalar('SELECT COUNT(*) FROM diagnostics WHERE project_id = :project' . EnrichedFacts::nativeCondition('diagnostics'), $projectId);
        $totalNodes = $this->scalar('SELECT COUNT(*) FROM nodes WHERE project_id = :project' . SnapshotFacts::condition('nodes'), $projectId);
        $totalEdges = $this->scalar('SELECT COUNT(*) FROM edges WHERE project_id = :project' . SnapshotFacts::condition('edges'), $projectId);

        $found = array_map('count', $ranked);
        return ResultFactory::analysis(
            $projectId,
            $project['active_scan_id'],
            sprintf('%s contains %d nodes and %d relationships.', $project['name'], $totalNodes, $totalEdges),
            $data = [
                'project' => ['name' => $project['name']],
                ...array_map(static fn(array $rows): array => array_slice($rows, 0, $limit), $ranked),
                'diagnostics' => $diagnostics,
            ],
            evidence: [],
            warnings: [],
            truncated: max($found) > $limit,
            answer: Answer::complete(),
            presentation: QueryCoverage::lists($data, $found),
            bounds: ['limit' => $limit],
            ranked: $ranked,
        );
    }

    /** How the project is partitioned, and whether each boundary was declared or inferred. */

    public function listBoundaries(string $projectId, ?string $source = null, int $limit = 50, int $offset = 0): ResultEnvelope
    {
        $project = $this->project($projectId);
        self::assertLimit($limit);
        if ($offset < 0 || $offset > 100_000) {
            throw new InvalidArgumentException('offset must be between 0 and 100000.');
        }
        if ($source !== null && !in_array($source, ['explicit', 'inferred'], true)) {
            throw new InvalidArgumentException('source must be explicit or inferred.');
        }
        $sql = 'SELECT b.*, COUNT(bm.node_id) AS member_count FROM boundaries b LEFT JOIN boundary_memberships bm ON bm.boundary_id = b.id' . SnapshotFacts::condition('boundary_memberships', 'bm') . ' WHERE b.project_id = :project';
        if ($source !== null) {
            $sql .= ' AND b.source = :source';
        }
        $sql .= ' GROUP BY b.id ORDER BY b.source, b.name LIMIT :limit OFFSET :offset';
        $statement = $this->pdo->prepare($sql);
        $statement->bindValue(':project', $projectId);
        if ($source !== null) {
            $statement->bindValue(':source', $source);
        }
        $statement->bindValue(':limit', $limit + 1, PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll();
        [$rows, $truncated] = Page::cut($observed = $rows, $limit);
        $boundaries = [];
        $samples = [];
        $evidence = [];
        foreach ($rows as $row) {
            $members = $this->boundaryMemberSample($row['id'], 5);
            [$matcher, $aliases] = self::matcherAndAliases($row['matcher_json']);
            $samples += QueryCoverage::lists(['sample_members' => $members], ['sample_members' => (int) $row['member_count']], 'boundaries.' . count($boundaries) . '.');
            $boundaries[] = [
                'id' => $row['id'], 'name' => $row['name'], 'source' => $row['source'],
                'matcher' => $matcher, 'aliases' => $aliases, 'member_count' => (int) $row['member_count'],
                'sample_members' => array_map(static fn(array $member): array => [
                    'id' => $member['id'], 'kind' => $member['kind'], 'canonical_name' => $member['canonical_name'],
                ], $members),
            ];
            foreach ($members as $member) {
                if ($member['relative_path'] !== null) {
                    $evidence[] = [
                        'boundary_id' => $row['id'], 'component_id' => $member['id'], 'path' => $member['relative_path'],
                        'start_line' => $member['start_line'], 'end_line' => $member['end_line'],
                    ];
                }
            }
        }
        return ResultFactory::analysis(
            $projectId,
            $project['active_scan_id'],
            sprintf('Listed %d architecture boundar%s.', count($boundaries), count($boundaries) === 1 ? 'y' : 'ies'),
            ['boundaries' => $boundaries, 'pagination' => ['offset' => $offset, 'next_offset' => $truncated ? $offset + $limit : null, 'truncation_reason' => $truncated ? 'result_limit' : null]],
            evidence: $evidence,
            warnings: [],
            truncated: $truncated,
            answer: Answer::complete(),
            ranked: ['boundaries' => $observed],
            presentation: QueryCoverage::lists(['boundaries' => $boundaries], ['boundaries' => count($boundaries) + (int) $truncated]) + $samples,
            bounds: ['limit' => $limit, 'offset' => $offset],
        );
    }
    /**
     * Rows per kind (or per `$column`) of one table, largest first.
     *
     * @return list<array{kind: string, count: int}>
     */
    private function counts(string $table, string $projectId, string $column = 'kind'): array
    {
        $statement = $this->pdo->prepare(sprintf(
            'SELECT %1$s AS kind, COUNT(*) AS count FROM %2$s WHERE project_id = :project%3$s GROUP BY %1$s ORDER BY count DESC, %1$s',
            $column,
            $table,
            SnapshotFacts::condition($table),
        ));
        $statement->bindValue(':project', $projectId);
        $statement->execute();

        return array_map(static fn(array $row): array => ['kind' => $row['kind'], 'count' => (int) $row['count']], $statement->fetchAll());
    }
    /** One scalar column from a prepared query. */
    private function scalar(string $sql, string $projectId): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute(['project' => $projectId]);
        return (int) $statement->fetchColumn();
    }
    /**
     * A bounded sample of a boundary's members, since listing every one is unhelpful.
     *
     * @return list<array<string, mixed>>
     */
    private function boundaryMemberSample(string $boundaryId, int $limit): array
    {
        $statement = $this->pdo->prepare(
            'SELECT n.id, n.kind, n.canonical_name, n.start_line, n.end_line, f.relative_path ' .
            'FROM boundary_memberships bm JOIN nodes n ON n.id = bm.node_id LEFT JOIN files f ON f.id = n.file_id ' .
            'WHERE bm.boundary_id = :boundary AND ' . SnapshotFacts::nativeSql('nodes', 'n') . ' ORDER BY n.canonical_name LIMIT :limit',
        );
        $statement->bindValue(':boundary', $boundaryId);
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();
        return $statement->fetchAll();
    }
}
