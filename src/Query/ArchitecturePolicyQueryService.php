<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use InvalidArgumentException;
use Knossos\Configuration\ProjectConfigurationLoader;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use Knossos\Scanner\Protocol\ConfidenceRank;
use Knossos\Store\ChunkedInQuery;
use Knossos\Store\EdgeQueries;
use Knossos\Store\EnrichedFacts;
use Knossos\Store\SharedNodeKinds;
use Throwable;

/**
 * Evaluates declared architecture policies and budgets against the graph.
 *
 * Answers whether a relationship crosses a boundary it should not, and whether a
 * change breaches a budget relative to a baseline snapshot. Violations carry the
 * offending edge and its evidence, because a policy failure a developer cannot
 * locate is a failure they will disable.
 */
final readonly class ArchitecturePolicyQueryService extends AbstractArchitectureQueryService
{
    /**
     * The edge budget for a full policy check, wherever one runs.
     *
     * A policy check that stops early can report only the violations it
     * reached, so every entry point must examine the same slice of the graph.
     * They did not: `check_architecture` and the quality gate scanned up to
     * 100,000 edges while `review_diff` and the CLI's default scanned 20,000.
     * On this repository's own graph the 20,000-edge check covered 64% of the
     * policy-relevant edges, reported itself truncated, and still exited 0, so
     * a violation in the rest would have passed CI. One constant keeps the
     * budgets from drifting apart again.
     */
    public const DEFAULT_MAX_EDGES = QueryBounds::MAX_EDGES;

    /**
     * The most components `$touchingIds` may name. The narrowed read grows
     * with the ids: on this repository's graph (about 120,000 policy-relevant
     * edges) 2,000 ids took 0.44 s, 5,000 took 0.62 s and 10,000 took 0.89 s,
     * where reading every edge and keeping the touching ones with `$include`
     * took about 0.8 s whatever their number. A caller with more ids does that
     * instead.
     */
    public const MAX_TOUCHING_IDS = 8000;

    /**
     * Targets a policy may name besides a boundary: `@unassigned` is project
     * code in no boundary, `@external` is vendor code and builtins (the
     * `external_*` stand-ins, and packages a worker marks external, such as an
     * npm import), which never join one.
     */
    public const RESERVED_TARGETS = ProjectConfigurationLoader::RESERVED_BOUNDARY_NAMES;

    /**
     * Evaluate declared policies, returning each violation with the edge that breaches it.
     *
     * `$sourceFiles` scopes the check to edges whose source component is
     * declared in one of those project-relative files. A caller that only
     * wants those files' violations then pays for their edges alone, and
     * the edge and time limits (and `truncated`) speak for that scope rather
     * than for the whole project. Empty checks every edge.
     *
     * `$touchingIds` (at most {@see self::MAX_TOUCHING_IDS}; internal, no tool exposes it) narrows the
     * check the same way to the edges with either end among those components,
     * so a review can count the violations touching a change exactly rather
     * than filter the first page of the whole project's.
     *
     * Null `$policies` checks the ones the project declares in its
     * `knossos.json`, read live; a project that declares none, or whose file
     * cannot be read, is refused rather than reported as having no violations.
     *
     * `$include` (internal, no tool exposes it) keeps an edge in the check
     * only when it returns true for the edge's row (`source_id`, `target_id`,
     * `kind`). An edge it drops still counts against the edge budget but is
     * neither counted nor listed, so `violation_count` is exact for the edges
     * kept however many the rest would have filled the listing with.
     *
     * @param list<array<string, mixed>>|null $policies
     * @param list<string> $sourceFiles
     * @param list<string> $touchingIds
     * @param (Closure(array<string, mixed>): bool)|null $include
     */
    public function checkArchitecture(string $projectId, ?array $policies, string $minConfidence = 'possible', int $limit = 100, int $maxEdges = self::DEFAULT_MAX_EDGES, int $timeoutMs = 1000, array $sourceFiles = [], array $touchingIds = [], ?Closure $include = null, bool $exportAll = false): ResultEnvelope
    {
        $project = $this->project($projectId);
        self::assertLimit($limit);
        // An explicit machine export needs every observed violation, including those past the display page.
        if ($exportAll) {
            $limit = PHP_INT_MAX;
        }
        $confidenceRank = $this->confidenceQueryBounds($maxEdges, $timeoutMs, $minConfidence, GraphSizedBudget::MAX_MS);
        $policies ??= self::declaredPolicies((string) $project['root_realpath']);
        $compiled = $this->compilePolicies($projectId, self::validatePolicies($policies));
        $allKinds = array_values(array_unique(array_merge([], ...array_column($compiled, 'edge_kinds'))));
        sort($allKinds, SORT_STRING);

        $deadline = $this->deadline($timeoutMs);
        $maxEdges = min($maxEdges, $this->budget?->allowance('edges') ?? $maxEdges);
        // One read transaction over the stream and the reads that fill in what
        // it lists, so a scan that commits in between cannot take a row away.
        $own = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();
        try {
            $statement = $this->policyEdges($projectId, $allKinds, $confidenceRank[$minConfidence], $maxEdges, $sourceFiles, $touchingIds);
            $verdicts = new PolicyVerdicts($compiled, $this->boundaryIdsByNode($projectId), $this->boundaryOrder($projectId), $this->outsiderNames());
            $walk = self::walk($statement, $verdicts, $limit, $maxEdges, fn(): bool => $this->now() > $deadline, $include);
            [$violations, $evidence] = $this->fillIn($walk['listed'], $limit);
        } finally {
            if ($own) {
                $this->pdo->commit();
            }
        }
        $truncation = $walk['truncation'];
        $violationCount = $walk['violation_count'];
        $edgesExamined = $walk['edges_examined'];
        $this->budget?->charge('edges', $edgesExamined);

        return ResultFactory::analysis(
            $projectId,
            $project['active_scan_id'],
            self::summaryText($violationCount, count($violations), $truncation->reasons(), $edgesExamined, fn(): ?int => $sourceFiles === [] && $touchingIds === []
                ? IncompleteWalk::edgeTotal($this->pdo, $projectId, $allKinds, $confidenceRank[$minConfidence])
                : null),
            $data = [
                'violations' => $violations,
                'policies_evaluated' => array_map(static fn(array $policy): array => [
                    'id' => $policy['id'], 'from_boundary_id' => $policy['from_id'], 'allow_target_ids' => $policy['allow'],
                    'deny_target_ids' => $policy['deny'], 'edge_kinds' => $policy['edge_kinds'],
                ], $compiled),
                'bounds' => [
                    'limit' => $limit, 'max_edges' => $maxEdges, 'timeout_ms' => $timeoutMs,
                    'edges_examined' => $edgesExamined, 'violation_count' => $violationCount,
                    'truncation_reasons' => $truncation->reasons(),
                ],
            ],
            evidence: $evidence,
            warnings: ['Policy violations are static graph findings; runtime behavior and dynamic dependencies may differ.'],
            truncated: $truncation->any(),
            answer: QueryCoverage::search(array_values(array_diff($truncation->reasons(), ['result_limit'])), $violationCount > 0),
            ranked: ['violations' => $walk['observed'] ?? $violations],
            presentation: QueryCoverage::lists($data, ['violations' => $violationCount]),
            bounds: ['limit' => $limit, 'max_edges' => $maxEdges, 'timeout_ms' => $timeoutMs],
        );
    }

    /**
     * Stream the edges, weigh each against the policies, and keep the first
     * `$limit` violations as policy id, edge id and reasons.
     *
     * Memory is the membership map, the verdicts judged and the violations
     * kept, all bounded by the graph's shape and the result limit rather than
     * by the edge count. An edge `$include` drops still counts against the
     * edge budget.
     *
     * Rows are read a chunk at a time, so the targets in no boundary that a
     * chunk meets are looked up together ({@see PolicyVerdicts::lookAhead()});
     * each edge is then weighed in stream order exactly as before. A row read
     * into a chunk past where the walk stops is neither counted nor weighed.
     *
     * @param Closure(): bool $late whether the time budget is spent
     * @param (Closure(array<string, mixed>): bool)|null $include
     * @return array{observed: ?list<array{string, string}>, listed: list<array{0: string, 1: string, 2: list<array{type: string, targets: list<string>}>}>, violation_count: int, edges_examined: int, truncation: Truncation}
     */
    private static function walk(\PDOStatement $statement, PolicyVerdicts $verdicts, int $limit, int $maxEdges, Closure $late, ?Closure $include): array
    {
        $truncation = new Truncation();
        $listed = [];
        $observed = $limit === PHP_INT_MAX ? null : [];
        $memoryLimit = ini_parse_quantity((string) ini_get('memory_limit'));
        $violationCount = 0;
        $edgesExamined = 0;
        $stopped = false;
        while (!$stopped && ($chunk = self::nextChunk($statement)) !== []) {
            $verdicts->lookAhead($chunk);
            foreach ($chunk as $edge) {
                if ($edgesExamined >= $maxEdges) {
                    $truncation->add('edge_limit');
                    $stopped = true;
                    break;
                }
                ++$edgesExamined;
                if ($late()) {
                    $truncation->add('time_limit');
                    $stopped = true;
                    break;
                }
                if ($include !== null && !$include($edge)) {
                    continue;
                }
                foreach ($verdicts->of((string) $edge['kind'], (string) $edge['source_id'], (string) $edge['target_id']) as [$policyId, $reasons]) {
                    // Keep an exact count past the collection limit so callers (e.g.
                    // quality_gate) can compare a budget against the true violation
                    // total rather than the capped, collected subset.
                    ++$violationCount;
                    if ($observed !== null) {
                        if ($violationCount > 100000 || ($memoryLimit > 0 && memory_get_usage(true) + 32 * 1024 * 1024 > $memoryLimit)) {
                            $observed = null;
                        } else {
                            $observed[] = [$policyId, (string) $edge['id']];
                        }
                    }
                    if (count($listed) >= $limit) {
                        $truncation->add('result_limit');
                        continue;
                    }
                    $listed[] = [$policyId, (string) $edge['id'], $reasons];
                }
            }
        }
        $statement->closeCursor();

        return ['observed' => $observed, 'listed' => $listed, 'violation_count' => $violationCount, 'edges_examined' => $edgesExamined, 'truncation' => $truncation];
    }

    /**
     * The stream's next rows, as many as one chunked lookup binds; empty at its end.
     *
     * @return list<array<string, mixed>>
     */
    private static function nextChunk(\PDOStatement $statement): array
    {
        $chunk = [];
        while (count($chunk) < ChunkedInQuery::SIZE && ($edge = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $chunk[] = $edge;
        }

        return $chunk;
    }

    /**
     * The listed violations as the check reports them, and their evidence,
     * from one read of the violating edges and their ends' boundaries.
     *
     * @param list<array{0: string, 1: string, 2: list<array{type: string, targets: list<string>}>}> $listed
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function fillIn(array $listed, int $limit): array
    {
        if ($listed === []) {
            return [[], []];
        }
        $edges = $this->violatingEdges(array_values(array_unique(array_column($listed, 1))));
        $boundaries = $this->boundaryNames(array_values(array_unique([...array_column($edges, 'source_id'), ...array_column($edges, 'target_id')])));
        $violations = [];
        $evidence = [];
        foreach ($listed as [$policyId, $edgeId, $reasons]) {
            // Inside the check's read transaction every listed edge is there;
            // a caller's own transaction could still lose one, which is then
            // left out of the listing rather than failing the check.
            $edge = $edges[$edgeId] ?? null;
            if ($edge === null) {
                continue;
            }
            $violations[] = self::violationRecord($policyId, $edge, $boundaries, $reasons);
            if ($edge['relative_path'] !== null && count($evidence) < $limit) {
                $evidence[] = [
                    'policy_id' => $policyId, 'edge_id' => $edge['id'], 'path' => $edge['relative_path'],
                    'start_line' => $edge['start_line'], 'end_line' => $edge['end_line'],
                ];
            }
        }

        return [$violations, $evidence];
    }

    /**
     * The columns a violation record reads, for the listed edges only, by id.
     *
     * @param list<string> $edgeIds
     * @return array<string, array<string, mixed>>
     */
    private function violatingEdges(array $edgeIds): array
    {
        $statement = $this->pdo->prepare(
            'SELECT e.id, e.kind, e.source_id, e.target_id, e.confidence, e.origin, e.start_line, e.end_line, ' .
            EdgeEvidencePath::sql() . ' AS relative_path, source.kind AS source_kind, source.canonical_name AS source_name, ' .
            'target.kind AS target_kind, target.canonical_name AS target_name FROM edges e INDEXED BY sqlite_autoindex_edges_1 ' .
            'JOIN nodes source ON source.id = e.source_id JOIN nodes target ON target.id = e.target_id ' .
            'LEFT JOIN files f ON f.id = e.file_id WHERE e.id IN (SELECT value FROM json_each(?))',
        );
        $statement->execute([json_encode($edgeIds, JSON_THROW_ON_ERROR)]);
        $edges = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $edges[(string) $row['id']] = $row;
        }

        return $edges;
    }

    /**
     * Each member node's boundary ids, in the membership index's order, read
     * from that index alone; {@see PolicyVerdicts} puts a target's in the
     * listing's order when it judges a combination, a few hundred times
     * rather than once per node.
     *
     * The check used to read every membership with its boundary's name and
     * source, three strings per membership and 105k memberships on this
     * repository, where a verdict needs only the ids; names are read now for
     * the listed violations alone ({@see self::boundaryNames()}).
     *
     * @return array<string, list<string>>
     */
    private function boundaryIdsByNode(string $projectId): array
    {
        $statement = $this->pdo->prepare('SELECT node_id, boundary_id FROM boundary_memberships INDEXED BY boundary_memberships_project_node_idx WHERE project_id = ?');
        $statement->execute([$projectId]);
        $members = [];
        while (($row = $statement->fetch(\PDO::FETCH_NUM)) !== false) {
            $members[(string) $row[0]][] = (string) $row[1];
        }

        return $members;
    }

    /**
     * The project's boundary ids in the order the check lists a component's
     * boundaries: by source, then name.
     *
     * @return list<string>
     */
    private function boundaryOrder(string $projectId): array
    {
        $statement = $this->pdo->prepare('SELECT id FROM boundaries INDEXED BY boundaries_project_idx WHERE project_id = ? ORDER BY source, name');
        $statement->execute([$projectId]);

        return array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * How a policy names a target in no boundary: `@external` for vendor code
     * (an `external_*` stand-in, or a node a worker marks external, such as an
     * npm package), else `@unassigned`. Read by primary key for the targets
     * the check meets without a boundary (943 on this repository), a chunk of
     * the stream's targets per statement rather than one statement each.
     *
     * @return Closure(list<string>): array<string, string> each id's name; an id not found is `@unassigned`
     */
    private function outsiderNames(): Closure
    {
        $pdo = $this->pdo;

        return static function (array $nodeIds) use ($pdo): array {
            $names = [];
            foreach (ChunkedInQuery::rows($pdo, "SELECT id, kind, json_extract(attributes_json, '$.external') AS external FROM nodes INDEXED BY sqlite_autoindex_nodes_1 WHERE id IN (%s)", $nodeIds) as $node) {
                $names[(string) $node['id']] = str_starts_with((string) $node['kind'], SharedNodeKinds::EXTERNAL_PREFIX) || (int) $node['external'] === 1 ? '@external' : '@unassigned';
            }

            return $names;
        };
    }

    /**
     * The validated policies with their boundary references resolved to ids;
     * the reserved targets stay as they are.
     *
     * @param list<array{id: string, from: string, allow: list<string>, deny: list<string>, kinds: list<string>}> $shapes
     * @return list<array{id: string, from_id: string, allow: list<string>, deny: list<string>, edge_kinds: list<string>}>
     */
    public function compilePolicies(string $projectId, array $shapes): array
    {
        $references = $this->boundaryReferences($projectId);
        $resolve = static fn(string $value): string => in_array($value, self::RESERVED_TARGETS, true) ? $value : $references->resolve($value);
        $compiled = [];
        foreach ($shapes as ['id' => $id, 'from' => $from, 'allow' => $allow, 'deny' => $deny, 'kinds' => $kinds]) {
            $compiled[] = [
                'id' => $id,
                'from_id' => $references->resolve($from),
                'allow' => array_values(array_unique(array_map($resolve, $allow))),
                'deny' => array_values(array_unique(array_map($resolve, $deny))),
                'edge_kinds' => $kinds,
            ];
        }

        return $compiled;
    }

    /**
     * One violation as the check lists it: the policy, the offending edge,
     * both ends with their boundaries, and why.
     *
     * @param array<string, mixed> $edge a row of {@see self::policyEdges()}
     * @param array<string, list<array{id: string, name: string, source: string}>> $boundaries each component's boundaries by id
     * @param list<array{type: string, targets: list<string>}> $reasons
     * @return array<string, mixed>
     */
    private static function violationRecord(string $policyId, array $edge, array $boundaries, array $reasons): array
    {
        return [
            'policy_id' => $policyId,
            'relationship' => [
                'id' => $edge['id'], 'kind' => $edge['kind'], 'confidence' => $edge['confidence'],
                'origin' => $edge['origin'], 'source_id' => $edge['source_id'], 'target_id' => $edge['target_id'],
            ],
            'source' => ['id' => $edge['source_id'], 'kind' => $edge['source_kind'], 'canonical_name' => $edge['source_name']],
            'target' => ['id' => $edge['target_id'], 'kind' => $edge['target_kind'], 'canonical_name' => $edge['target_name']],
            'source_boundaries' => $boundaries[$edge['source_id']] ?? [],
            'target_boundaries' => $boundaries[$edge['target_id']] ?? [],
            'reasons' => $reasons,
        ];
    }

    /**
     * The check's one-line summary: the total found, how many are listed when
     * fewer, and whether a bound stopped the search.
     *
     * Reports the total found, not the page returned. Announcing "Found 4
     * declared architecture policy violations" over a listing capped at 4,
     * while bounds.violation_count said 322, understated the finding by two
     * orders of magnitude to anyone reading only the summary.
     *
     * A walk stopped by its time or edge budget leads with that instead
     * ({@see IncompleteWalk}): "Found 0 declared architecture policy
     * violations." over a third of a large graph read as a clean pass.
     *
     * @param list<string> $truncationReasons
     * @param Closure(): ?int $edgeTotal the edges a whole walk reads, null when the walk was narrowed; asked only for a stopped walk
     */
    private static function summaryText(int $violationCount, int $listed, array $truncationReasons, int $edgesExamined, Closure $edgeTotal): string
    {
        $listing = $violationCount > $listed ? sprintf(' Listing the first %d; raise limit to see more.', $listed) : '';
        $stopped = IncompleteWalk::stoppedBy($truncationReasons);
        if ($stopped !== []) {
            $found = $violationCount === 0
                ? 'no declared architecture policy violation found'
                : sprintf('found %d declared architecture policy violation%s', $violationCount, $violationCount === 1 ? '' : 's');

            return IncompleteWalk::summary($stopped, $edgesExamined, $edgeTotal(), $found) . $listing;
        }
        $summary = sprintf('Found %d declared architecture policy violation%s.', $violationCount, $violationCount === 1 ? '' : 's') . $listing;
        if ($truncationReasons !== [] && !in_array('result_limit', $truncationReasons, true)) {
            $summary .= sprintf(' The search was truncated (%s), so violations beyond that bound are not counted.', implode(', ', $truncationReasons));
        }

        return $summary;
    }

    /**
     * The policies `$root/knossos.json` declares; refused when there are none
     * or the file cannot be read, so a broken file never reads as no rules.
     *
     * @return list<array<string, mixed>>
     */
    private static function declaredPolicies(string $root): array
    {
        try {
            $configuration = ProjectConfigurationLoader::load($root, [$root]);
        } catch (Throwable $error) {
            throw new InvalidArgumentException(sprintf('The policies in %s/knossos.json (or knossos.jsonc) could not be read: %s', $root, $error->getMessage()), 0, $error);
        }
        if ($configuration->policies === []) {
            throw new InvalidArgumentException(sprintf('%s declares no policies; pass policies to check.', $configuration->path ?? $root . '/knossos.json'));
        }

        return $configuration->policies;
    }

    /**
     * The structural rules of a policy list, checked without the database.
     *
     * Public so a caller can refuse a malformed list before doing any work
     * (the MCP layer runs it before refresh_if_stale rescans); the check
     * itself compiles through this, so the rules exist once.
     *
     * @param array<mixed> $policies
     * @return list<array{id: string, from: string, allow: list<string>, deny: list<string>, kinds: list<string>}>
     */
    public static function validatePolicies(array $policies): array
    {
        if (!array_is_list($policies) || $policies === [] || count($policies) > 50) {
            throw new InvalidArgumentException('policies must contain between 1 and 50 declarations.');
        }
        $shapes = [];
        $policyIds = [];
        foreach ($policies as $policy) {
            if (!is_array($policy)) {
                throw new InvalidArgumentException('Each policy must be an object.');
            }
            $unknown = array_diff(array_keys($policy), ['id', 'from_boundary', 'allow_targets', 'deny_targets', 'edge_kinds']);
            if ($unknown !== []) {
                throw new InvalidArgumentException('Policy contains unknown fields: ' . implode(', ', $unknown));
            }
            $id = $policy['id'] ?? null;
            $from = $policy['from_boundary'] ?? null;
            if (!is_string($id) || trim($id) === '' || mb_strlen($id) > 100) {
                throw new InvalidArgumentException('Policy id must be a non-empty string of at most 100 characters.');
            }
            if (isset($policyIds[$id])) {
                throw new InvalidArgumentException('Policy ids must be unique: ' . $id);
            }
            $policyIds[$id] = true;
            if (!is_string($from) || trim($from) === '') {
                throw new InvalidArgumentException('Policy from_boundary must be a non-empty boundary ID or name.');
            }
            $allow = self::policyList($policy, 'allow_targets');
            $deny = self::policyList($policy, 'deny_targets');
            if ($allow === [] && $deny === []) {
                throw new InvalidArgumentException('Policy must declare allow_targets or deny_targets.');
            }
            $kinds = self::policyList($policy, 'edge_kinds');
            $kinds = $kinds === [] ? self::POLICY_EDGE_KINDS : array_values(array_unique($kinds));
            if (array_diff($kinds, self::IMPACT_EDGE_KINDS) !== []) {
                throw new InvalidArgumentException('Policy edge_kinds contains an unsupported dependency relationship.');
            }
            $shapes[] = ['id' => $id, 'from' => $from, 'allow' => $allow, 'deny' => $deny, 'kinds' => $kinds];
        }

        return $shapes;
    }

    /**
     * The edges a policy check walks, in a stable order, one past the edge budget.
     *
     * @param list<string> $kinds
     * @param list<string> $sourceFiles empty for every edge, else only edges whose source is declared in one of them
     * @param list<string> $touchingIds empty for every edge, else only edges with either end among these components
     */
    private function policyEdges(string $projectId, array $kinds, int $confidenceRank, int $maxEdges, array $sourceFiles, array $touchingIds = []): \PDOStatement
    {
        if (count($sourceFiles) > 500) {
            throw new InvalidArgumentException('source_files must name at most 500 files.');
        }
        if (count($touchingIds) > self::MAX_TOUCHING_IDS) {
            throw new InvalidArgumentException(sprintf('touching_ids must name at most %d components.', self::MAX_TOUCHING_IDS));
        }
        $placeholders = static fn(array $values): string => implode(',', array_fill(0, count($values), '?'));
        // Ids and kind alone: a verdict needs nothing else, and the few edges
        // that break a policy are filled in afterwards ({@see self::violatingEdges()}).
        // The wide row (both ends' names, the target's attributes, the evidence
        // path) was three quarters of the check's time. Every edge's ends exist
        // (foreign keys), so the ends are joined only to scope by source file.
        $statement = $this->pdo->prepare(
            'SELECT e.id, e.kind, e.source_id, e.target_id FROM edges e ' .
            // Every edge of the project, read in the order it is stored ({@see EdgeQueries::WHOLE_GRAPH_HINT}).
            ($sourceFiles === [] && $touchingIds === [] ? EdgeQueries::WHOLE_GRAPH_HINT . ' ' : '') .
            ($sourceFiles === [] ? '' : 'JOIN nodes source ON source.id = e.source_id ') .
            // A policy judges native code by native facts: an enricher's edge is a guess, and
            // judging it would let an enricher's output fail a quality gate.
            'WHERE e.project_id = ? AND ' . EnrichedFacts::excludeSql('e') . ' ' .
            sprintf('AND e.kind IN (%s) ', $placeholders($kinds)) .
            'AND ' . ConfidenceRank::atLeast('e.confidence') . ' ' .
            ($sourceFiles === [] ? '' : sprintf(
                'AND source.file_id IN (SELECT id FROM files WHERE project_id = ? AND relative_path IN (%s)) ',
                $placeholders($sourceFiles),
            ) . 'AND ' . SharedNodeKinds::ownedByFileSql('source.kind') . ' ') .
            // One JSON parameter however many ids: a list of 2,000 bound twice
            // would pass SQLite's 999-variable floor.
            ($touchingIds === [] ? '' : 'AND (e.source_id IN (SELECT value FROM json_each(?)) OR e.target_id IN (SELECT value FROM json_each(?))) ') .
            'ORDER BY e.source_id, e.target_id, e.kind, e.id LIMIT ?',
        );
        $scope = $sourceFiles === [] ? [] : [$projectId, ...$sourceFiles];
        if ($touchingIds !== []) {
            $touching = json_encode(array_values($touchingIds), JSON_THROW_ON_ERROR);
            $scope = [...$scope, $touching, $touching];
        }
        // bindValue keeps the integers integers; execute([...]) would send them as text.
        foreach ([$projectId, ...$kinds, $confidenceRank, ...$scope, $maxEdges + 1] as $index => $value) {
            $statement->bindValue($index + 1, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
        $statement->execute();

        return $statement;
    }

    /**
     * Validate and normalise the policy definitions.
     *
     * @param array<string, mixed> $policy @return list<string>
     */
    private static function policyList(array $policy, string $key): array
    {
        if (!array_key_exists($key, $policy)) {
            return [];
        }
        $values = $policy[$key];
        if (!is_array($values) || !array_is_list($values) || count($values) > 50) {
            throw new InvalidArgumentException(sprintf('Policy %s must be a list of at most 50 values.', $key));
        }
        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '' || mb_strlen($value) > 200) {
                throw new InvalidArgumentException(sprintf('Policy %s values must be non-empty strings of at most 200 characters.', $key));
            }
        }
        return array_values(array_unique($values));
    }
}
