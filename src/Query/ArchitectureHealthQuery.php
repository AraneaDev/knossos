<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use InvalidArgumentException;
use Knossos\Query\GodClasses\GodClassReport;
use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use Knossos\Scanner\Protocol\ConfidenceRank;
use Knossos\Store\EdgeQueries;
use Knossos\Store\EnrichedFacts;
use Knossos\Store\SnapshotFacts;
use PDO;
use PDOStatement;

/**
 * Where to look first: hubs, static hotspots, and unreferenced-code candidates.
 *
 * Holds the one definition of a hub the project reports, for both the full
 * `architecture_health` answer and the cheap ranking a session brief shows, so
 * the two cannot come to disagree about which components are hubs. Dead-code
 * answers report absence of evidence rather than proven absence: nothing static
 * analysis sees can rule out reflection. Every degree and hub counts native
 * nodes and edges only ({@see SnapshotFacts}).
 *
 * @phpstan-import-type CycleGraph from CycleGraphBuilder
 */
final readonly class ArchitectureHealthQuery extends AbstractArchitectureQueryService
{
    /**
     * The first in-degree of each bucket of the health check's in-degree
     * histogram: nothing depends on it, a few, some, many, and the hubs.
     */
    private const IN_DEGREE_FROM = [0, 1, 6, 21, 101];

    /** The longest candidates-only page: one row is a few short fields. */
    private const MAX_COMPACT_CANDIDATES = 1000;

    private DependencyCycleQuery $cycles;
    private DeadCodeCandidates $candidates;

    private GodClassReport $godClasses;

    /**
     * @param DependencyCycleQuery|null $cycles the cycle search whose members
     *   earn a hotspot its cycle bonus; built over the same connection when
     *   the caller holds none.
     * @param DeadCodeCandidates|null $candidates the whole-project candidate
     *   search; built over the same connection when the caller holds none.
     */
    public function __construct(PDO $pdo, ?Closure $clock = null, ?DependencyCycleQuery $cycles = null, ?DeadCodeCandidates $candidates = null, ?RequestBudget $budget = null, ?GodClassReport $godClasses = null)
    {
        parent::__construct($pdo, $clock, $budget);
        $this->cycles = $cycles ?? new DependencyCycleQuery($pdo, $clock);
        $this->candidates = $candidates ?? new DeadCodeCandidates($pdo, $clock);
        $this->godClasses = $godClasses ?? new GodClassReport($pdo);
    }

    /**
     * Hubs, hotspots, and unreferenced-code candidates, ranked for where to look first.
     *
     * Optional pane pages reuse this ranking and its degree counts.
     * Only the reported preview loads component descriptions and locations.
     * Further pages hydrate retained identities on demand.
     *
     * `$cycleListing`, when given, is answered beside the report, from the
     * same read of the edges and the same search when it selects the same edges.
     *
     * @param list<string> $edgeKinds
     */
    public function architectureHealth(string $projectId, array $edgeKinds = [], string $minConfidence = 'possible', int $limit = 20, int $maxNodes = QueryBounds::MAX_NODES, int $maxEdges = QueryBounds::MAX_EDGES, int $timeoutMs = 1000, bool $includeExternal = false, bool $includeTests = false, string $candidateConfidence = 'possible', int $candidateOffset = 0, int $candidateTimeoutMs = 5000, int $candidateLimit = 0, ?string $pathPrefix = null, bool $includeAnnotated = false, bool $includeExamples = false, bool $candidatesOnly = false, bool $includeUntypedReceiver = false, ?CycleListing $cycleListing = null, ?PanePages $pages = null, int $godClassOffset = 0): ResultEnvelope
    {
        $project = $this->project($projectId);
        // The candidate page has its own size, so paging through the
        // candidates does not also page the hubs and hotspots; 0 is `limit`.
        // A candidates-only page carries a few fields per candidate and
        // nothing else, so it may be ten times as long.
        self::assertCandidateLimit($candidateLimit, $candidatesOnly);
        $candidateLimit = $candidateLimit === 0 ? $limit : $candidateLimit;
        [$confidenceRank, $edgeKinds] = $this->healthArguments($edgeKinds, $minConfidence, $limit, $maxNodes, $maxEdges, $timeoutMs, $candidateConfidence, $candidateOffset, $candidateTimeoutMs);
        $minimumRank = $confidenceRank[$minConfidence];
        $pathPrefix = $pathPrefix === null || ltrim($pathPrefix, '/') === '' ? null : ltrim($pathPrefix, '/');
        $candidateBounds = ['limit' => $limit, 'max_nodes' => $maxNodes, 'max_edges' => $maxEdges, 'timeout_ms' => $timeoutMs, 'candidate_confidence' => $candidateConfidence, 'candidate_offset' => $candidateOffset, 'candidate_timeout_ms' => $candidateTimeoutMs, 'candidate_limit' => $candidateLimit, 'path_prefix' => $pathPrefix, 'include_annotated' => $includeAnnotated, 'include_examples' => $includeExamples, 'include_untyped_receiver' => $includeUntypedReceiver];
        if ($candidatesOnly) {
            $found = $this->candidates->find($projectId, $edgeKinds, $minimumRank, $includeTests, $this->deadline($candidateTimeoutMs), $candidateConfidence, $candidateOffset, $candidateLimit, $pathPrefix, $includeAnnotated, $includeExamples, $includeUntypedReceiver);
            $cycleListing?->answer($this->cycles->listing($projectId, $cycleListing, null));

            return $this->candidatesEnvelope($project, $candidateBounds + ['candidates_only' => true], $found);
        }

        $deadline = $this->deadline($timeoutMs);
        $truncation = new Truncation();
        // The walk keeps three facts per node, not its row: names, files,
        // roles and boundaries are loaded for the reported page alone. A full
        // row per node, with its roles and boundaries, needed more than 128 MB
        // well before the 50,000-node default.
        $slice = $this->healthSlice($projectId, $edgeKinds, $minimumRank, ['nodes' => $maxNodes, 'page' => $limit, 'external' => $includeExternal, 'tests' => $includeTests], $deadline);
        $truncation->add(...$slice['truncation_reasons']);
        $own = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();
        try {
            $builder = $this->cycles->graphBuilder($projectId, $edgeKinds, $minimumRank, $maxNodes, $maxEdges);
            $walk = $this->walkDegrees(CycleGraphBuilder::read($this->pdo, $projectId, $edgeKinds, $minimumRank, $maxEdges), $slice, $maxEdges, $deadline, $builder);
            $truncation->add(...$walk['truncation_reasons']);
            $rankingReasons = $truncation->reasons();
            [$cycleMembers, $cycleScanTruncated, $graph] = $this->cycleMembers($projectId, $builder->graph($walk['truncation_reasons']), $edgeKinds, $minConfidence, $deadline, $truncation);
            $cycleListing?->answer($this->cycles->listing($projectId, $cycleListing, $graph, $timeoutMs));
        } finally {
            if ($own) {
                $this->pdo->commit();
            }
        }

        $ranked = $this->rankNodes($slice, $walk['metrics'], $cycleMembers, $includeExternal, $includeTests, $limit, $pages);
        $candidateDeadline = $this->deadline($candidateTimeoutMs);
        $found = $this->candidates->find($projectId, $edgeKinds, $minimumRank, $includeTests, $candidateDeadline, $candidateConfidence, $candidateOffset, $candidateLimit, $pathPrefix, $includeAnnotated, $includeExamples, $includeUntypedReceiver);
        foreach (['hub_total', 'hotspot_total'] as $total) {
            if ($ranked[$total] > $limit) {
                $truncation->add('result_limit');
            }
        }

        return $this->healthEnvelope(
            $project,
            $candidateBounds,
            ['ranking_reasons' => $rankingReasons, 'slice' => $slice, 'walk' => $walk, 'ranked' => $ranked, 'found' => $found, 'cycle_members' => $cycleMembers, 'cycle_scan_truncated' => $cycleScanTruncated, 'god_classes' => $this->godClasses->page($project, $limit, $godClassOffset)],
            $truncation,
        );
    }

    /**
     * The top hubs on architecture_health's terms, at a session start's price.
     *
     * {@see architectureHealth()} is the authority on what a hub is, and this
     * shares its two exclusions verbatim through {@see ReportableComponent}:
     * vendor code and unresolved references are not this project's structure,
     * and test code is measured by coverage rather than by architecture. It
     * shares the degree definition too — inbound plus outbound over
     * {@see AbstractArchitectureQueryService::IMPACT_EDGE_KINDS}, which is what
     * keeps `contains` out of the tally, a relationship every declaration has
     * with its own members and which therefore ranks nothing.
     *
     * What it does not share is the rest of that method. `architecture_health`
     * also computes hotspots, runs a full cycle detection, and finds dead-code
     * candidates across the whole project, and it pays for all three before it
     * can hand back hubs. Measured against this repository's own graph (6,058 components,
     * 35,162 relationships) that is around 0.4s, against roughly 0.05s here.
     * The session brief is billed on every session start, resume and compact,
     * behind a hook that bounds itself at ten seconds, so the whole report is
     * the wrong thing to buy for one ranked list — and the gap widens with the
     * graph, since the parts not needed here are the ones that scale worst.
     *
     * Filtering happens in PHP rather than in SQL so the predicates stay in one
     * place instead of being restated as a WHERE clause that could drift from
     * them. That is affordable because the ranking is consumed lazily: rows
     * arrive in degree order and the loop stops as soon as $limit survivors are
     * found, which on this repository means reading 21 rows to keep 5. $maxRowsExamined
     * bounds a graph whose entire head is vendor code, so a brief never scans a whole table.
     *
     * @return list<array{display_name: string, kind: string, degree: int}>
     */
    public function hubRanking(string $projectId, int $limit = 5, int $maxRowsExamined = 500): array
    {
        $placeholders = implode(',', array_fill(0, count(self::IMPACT_EDGE_KINDS), '?'));
        $degrees = $this->pdo->prepare(
            'SELECT n.id, n.display_name, n.kind, n.origin, d.degree FROM (' .
            'SELECT node_id, COUNT(*) AS degree FROM (' .
            sprintf('SELECT source_id AS node_id FROM edges WHERE project_id = ? AND kind IN (%s) AND %s ', $placeholders, EnrichedFacts::excludeSql('edges')) .
            'UNION ALL ' .
            sprintf('SELECT target_id AS node_id FROM edges WHERE project_id = ? AND kind IN (%s) AND %s', $placeholders, EnrichedFacts::excludeSql('edges')) .
            ') GROUP BY node_id) d JOIN nodes n ON n.id = d.node_id AND n.project_id = ? AND ' . SnapshotFacts::nativeSql('nodes', 'n') . ' ' .
            'ORDER BY d.degree DESC, n.canonical_name',
        );
        $degrees->execute([$projectId, ...self::IMPACT_EDGE_KINDS, $projectId, ...self::IMPACT_EDGE_KINDS, $projectId]);
        $roles = $this->pdo->prepare('SELECT role FROM classifications WHERE project_id = ? AND node_id = ?');

        $hubs = [];
        $examined = 0;
        while (count($hubs) < $limit && $examined < $maxRowsExamined) {
            $row = $degrees->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                break;
            }
            ++$examined;
            if (ReportableComponent::isExternal((string) $row['kind'], $row['origin'])) {
                continue;
            }
            // Looked up per surviving candidate rather than joined for the
            // whole ranking: the join would classify every component in the
            // graph to report five of them.
            $roles->execute([$projectId, $row['id']]);
            /** @var list<string> $nodeRoles */
            $nodeRoles = $roles->fetchAll(PDO::FETCH_COLUMN);
            if (ReportableComponent::isTest($nodeRoles)) {
                continue;
            }
            $hubs[] = [
                'display_name' => (string) $row['display_name'],
                'kind' => (string) $row['kind'],
                'degree' => (int) $row['degree'],
            ];
        }
        // The cursor is abandoned mid-result on every call that stops early,
        // and SQLite holds its read lock until it is closed.
        $degrees->closeCursor();

        return $hubs;
    }

    /** A full report has a smaller candidate page than a candidates-only report. */
    public static function assertCandidateLimit(int $candidateLimit, bool $candidatesOnly): void
    {
        $maxCandidates = $candidatesOnly ? self::MAX_COMPACT_CANDIDATES : 100;
        if ($candidateLimit < 0 || $candidateLimit > $maxCandidates) {
            throw new InvalidArgumentException(sprintf('candidate_limit must be between 0 and %d.', $maxCandidates));
        }
    }

    /**
     * The validated bounds of an architecture_health call, checked in the
     * order the tool has always reported them, with the confidence ranks and
     * edge kinds the walk then reads.
     *
     * @param list<string> $edgeKinds
     * @return array{0: array<string, int>, 1: list<string>}
     */
    private function healthArguments(array $edgeKinds, string $minConfidence, int $limit, int $maxNodes, int $maxEdges, int $timeoutMs, string $candidateConfidence, int $candidateOffset, int $candidateTimeoutMs): array
    {
        self::assertLimit($limit);
        if (!in_array($candidateConfidence, ['probable', 'possible'], true)) {
            throw new InvalidArgumentException('candidate_confidence must be probable or possible.');
        }
        if ($candidateOffset < 0) {
            throw new InvalidArgumentException('candidate_offset must not be negative.');
        }
        if ($candidateTimeoutMs < 1 || $candidateTimeoutMs > 60_000) {
            throw new InvalidArgumentException('candidate_timeout_ms must be between 1 and 60000.');
        }
        if ($maxNodes < 1 || $maxNodes > QueryBounds::MAX_NODES) {
            throw new InvalidArgumentException(sprintf('max_nodes must be between 1 and %d.', QueryBounds::MAX_NODES));
        }
        $confidenceRank = $this->confidenceQueryBounds($maxEdges, $timeoutMs, $minConfidence, GraphSizedBudget::MAX_MS);

        return [$confidenceRank, self::selectedEdgeKinds($edgeKinds, self::IMPACT_EDGE_KINDS, 'dependency')];
    }

    /**
     * Every component that takes part in a dependency cycle, for the hotspot
     * bonus, whether that cycle check was cut short, and `$graph` with its
     * search, for any listing that shares it.
     *
     * `$graph` holds the rows the degree walk read (one read, where the check used to read them again with what the
     * walk left of the deadline), and is searched with what is left. With nothing left it is not
     * searched, reported as `time_limit`; either way a cut check is reported as `cycle_scan`, because hotspots
     * without their full cycle signal are a cut ranking too, and so is a graph the walk cut. The caller holds the
     * read transaction, so the cycles' details are loaded from the snapshot the search ran over.
     *
     * @param CycleGraph $graph
     * @param list<string> $edgeKinds
     * @return array{0: array<string, true>, 1: bool, 2: CycleGraph}
     */
    private function cycleMembers(string $projectId, array $graph, array $edgeKinds, string $minConfidence, int $deadline, Truncation $truncation): array
    {
        $cycleMembers = [];
        $cycleScanTruncated = false;
        if ($this->now() <= $deadline) {
            $remainingMs = max(1, min(GraphSizedBudget::MAX_MS, (int) (($deadline - $this->now()) / 1_000_000)));
            $graph = $this->cycles->searched($graph, $this->deadline($remainingMs));
            $cycleResult = $this->cycles->listing($projectId, new CycleListing($edgeKinds, $minConfidence, 100, $graph['read']['max_nodes'], $graph['read']['max_edges'], $remainingMs), $graph);
            $cycleScanTruncated = $cycleResult->answer?->state !== 'complete' || $cycleResult->presentation['cycles']['more'];
            foreach ($cycleResult->data['cycles'] as $cycle) {
                // Collect from the full pre-slice membership so participants
                // beyond the 100-member detail cap still earn the cycle signal.
                foreach ($cycle['member_ids'] as $memberId) {
                    $cycleMembers[$memberId] = true;
                }
            }
        } else {
            $truncation->add('time_limit');
            $cycleScanTruncated = true;
        }
        if ($cycleScanTruncated) {
            $truncation->add('cycle_scan');
        }

        return [$cycleMembers, $cycleScanTruncated, $graph];
    }

    /**
     * The architecture_health envelope: the ranked page and the candidates,
     * with the bounds and tallies that say how complete each list is.
     *
     * @param array<string, mixed> $project
     * @param array{limit: int, max_nodes: int, max_edges: int, timeout_ms: int, candidate_confidence: string, candidate_offset: int, candidate_timeout_ms: int, candidate_limit: int, path_prefix: ?string, include_annotated: bool, include_examples: bool, include_untyped_receiver: bool} $bounds the caller's bounds, reported first and in this order
     * @param array{ranking_reasons: list<string>, slice: array<string, mixed>, walk: array{metrics: array{in: list<int>, out: list<int>, cross: list<int>}, edges_examined: int}, ranked: array<string, mixed>, found: array<string, mixed>, cycle_members: array<string, true>, cycle_scan_truncated: bool} $result
     */
    private function healthEnvelope(array $project, array $bounds, array $result, Truncation $truncation): ResultEnvelope
    {
        ['slice' => $slice, 'ranked' => $ranked, 'found' => $found, 'god_classes' => $godClasses] = $result;
        $deadCandidates = $found['candidates'];
        $excluded = $found['excluded'] + [
            'inherited' => 0, 'contracts' => 0, 'constructors' => 0, 'entry_scripts' => 0,
            'type_declarations' => 0, 'suppressed' => 0, 'annotated_false_positives' => 0, 'annotated_intentional' => 0,
            'test_support' => 0,
        ];
        // Tallied on the FULL list, not the page: ordering test_only last means
        // the page hides them first, and a summary built from it would then
        // report 0 test-only findings whenever there were enough unreferenced
        // ones to fill the limit on their own.
        $testOnlyCandidates = $found['test_only'];
        $candidatesTotal = $found['total'];
        $probableCandidates = $found['probable'];
        // The candidate list reports its own truncation: `truncation_reasons`
        // describe the hub ranking, and a full page of candidates said the
        // hubs had been cut when they had not.
        $candidateTruncationReasons = [];
        if ($found['truncated']) {
            $candidateTruncationReasons[] = 'time_limit';
        }
        if ($candidatesTotal > $bounds['candidate_offset'] + $bounds['candidate_limit']) {
            $candidateTruncationReasons[] = 'result_limit';
        }
        [$hubs, $hotspots, $evidence, $deadCandidates] = $this->reportedPage($ranked, $slice, $result['walk']['metrics'], $deadCandidates, $result['cycle_members']);
        $shown = $bounds['candidate_offset'] + count($deadCandidates);
        $truncationReasons = $truncation->reasons();
        $sections = [
            'hubs' => QueryCoverage::search($result['ranking_reasons'], $ranked['hub_total'] > 0),
            'static_hotspots' => QueryCoverage::search(array_values(array_diff($truncationReasons, ['result_limit'])), $ranked['hotspot_total'] > 0),
            'dead_code_candidates' => QueryCoverage::search(array_values(array_diff($candidateTruncationReasons, ['result_limit'])), $candidatesTotal > 0),
        ];
        $sections['god_classes'] = $godClasses['answer'];
        $answer = Answer::aggregate($sections);

        return ResultFactory::analysis(
            $project['id'],
            $project['active_scan_id'],
            ($answer->state === 'complete' ? '' : QueryCoverage::cause($answer) . ' ') . self::healthSummary(count($hubs), count($hotspots), $candidatesTotal, count($deadCandidates), $testOnlyCandidates, $probableCandidates, $truncationReasons, $candidateTruncationReasons) . self::untypedSummary($found['untyped_receiver'], $bounds['include_untyped_receiver']) . ($godClasses['total'] === 0 ? '' : sprintf(' %d god classes.', $godClasses['total'])),
            $data = [
                'sections' => array_map(static fn(Answer $section): array => $section->jsonSerialize(), $sections),
                'hubs' => $hubs, 'static_hotspots' => $hotspots, 'god_classes' => $godClasses['items'], 'dead_code_candidates' => $deadCandidates, 'in_degree_histogram' => $ranked['in_degree'],
                // The candidates are the paged list: a page trimmed to fit a
                // character budget resumes at the first one it left out.
                'pagination' => [
                    'list' => 'dead_code_candidates',
                    'offset' => $bounds['candidate_offset'],
                    'next_offset' => $candidatesTotal > $shown ? $shown : null,
                ],
                'bounds' => $bounds + [
                    'candidates_total' => $candidatesTotal,
                    'candidates_probable' => $probableCandidates,
                    'candidates_possible' => $candidatesTotal - $probableCandidates,
                    'candidates_test_only' => $testOnlyCandidates,
                    'candidates_untyped_receiver' => $bounds['include_untyped_receiver'] ? $found['untyped_receiver'] : 0,
                    'excluded_untyped_receiver' => $bounds['include_untyped_receiver'] ? 0 : $found['untyped_receiver'],
                    'candidates_truncated' => $candidateTruncationReasons !== [],
                    'candidate_truncation_reasons' => $candidateTruncationReasons,
                    'nodes_examined' => count($slice['ids']), 'edges_examined' => $result['walk']['edges_examined'],
                    'excluded_external_components' => $ranked['excluded_external'], 'excluded_test_components' => $ranked['excluded_tests'],
                    'excluded_inherited_methods' => $excluded['inherited'],
                    'excluded_contract_methods' => $excluded['contracts'],
                    'excluded_constructors' => $excluded['constructors'],
                    'excluded_entry_scripts' => $excluded['entry_scripts'],
                    'excluded_type_declarations' => $excluded['type_declarations'],
                    'excluded_test_support' => $excluded['test_support'],
                    'excluded_convention_discovered' => $found['convention_excluded'],
                    'excluded_example_components' => $found['example_excluded'],
                    'suppressed_candidates' => $excluded['suppressed'],
                    'annotated_false_positives' => $excluded['annotated_false_positives'],
                    'annotated_intentional' => $excluded['annotated_intentional'],
                    'god_classes' => $godClasses['bounds'],
                    'cycle_scan_truncated' => $result['cycle_scan_truncated'], 'truncation_reasons' => $truncationReasons,
                ],
            ],
            evidence: $evidence,
            warnings: [
                'Hotspots are static structural signals, not change-frequency or defect predictions.',
                'Dead-code results are candidates only; reflection, configuration, templates, registry arrays, callbacks, dispatch tables, and framework conventions may reference a component without a visible static edge.',
                'Each candidate carries a reachability class: `unreferenced` means nothing references it at all, `test_only` means the only references come from test code. Components reached by convention — controllers, commands, entry points, config — are excluded rather than reported, and counted in bounds.excluded_convention_discovered.',
            ],
            truncated: $truncation->any(),
            answer: $answer,
            ranked: ['hubs' => $ranked['hub_ids'], 'static_hotspots' => $ranked['hotspot_ids']],
            presentation: QueryCoverage::lists($data, ['hubs' => $ranked['hub_total'], 'static_hotspots' => $ranked['hotspot_total'], 'god_classes' => $godClasses['total'], 'dead_code_candidates' => $candidatesTotal]),
            bounds: $bounds,
        );
    }

    /**
     * A candidates-only page: each candidate as its name, kind, file, line,
     * reachability, confidence and reason code, with the tallies and nothing
     * of the hub ranking, which is neither computed nor sent. Paging the
     * full answer sent the hubs and hotspots again with every page.
     *
     * @param array<string, mixed> $project
     * @param array<string, mixed> $bounds
     * @param array<string, mixed> $found
     */
    private function candidatesEnvelope(array $project, array $bounds, array $found): ResultEnvelope
    {
        $candidateTruncationReasons = [];
        if ($found['truncated']) {
            $candidateTruncationReasons[] = 'time_limit';
        }
        if ($found['total'] > $bounds['candidate_offset'] + $bounds['candidate_limit']) {
            $candidateTruncationReasons[] = 'result_limit';
        }
        $rows = $this->candidates->rows(array_map(static fn(array $candidate): string => (string) $candidate['component']['id'], $found['candidates']));
        $compact = [];
        foreach ($found['candidates'] as $candidate) {
            $row = $rows[(string) $candidate['component']['id']] ?? [];
            $entry = [
                'component' => $candidate['component']['canonical_name'],
                'kind' => $candidate['component']['kind'] ?? null,
                'path' => $row['relative_path'] ?? null,
                'line' => isset($row['start_line']) ? (int) $row['start_line'] : null,
                'reachability' => $candidate['reachability'],
                'confidence' => $candidate['confidence'],
                'reason_code' => $candidate['reason_code'] ?? null,
            ];
            // An annotated candidate `include_annotated` brought back says so
            // here as it does in the full answer.
            foreach (['annotation', 'hidden_by_annotation'] as $marker) {
                if (array_key_exists($marker, $candidate)) {
                    $entry[$marker] = $candidate[$marker];
                }
            }
            $compact[] = $entry;
        }
        $shown = $bounds['candidate_offset'] + count($compact);
        $summary = sprintf(
            'Listed %d of %d dead-code candidates: %d with no inbound reference, %d reached only by tests; %d probable, %d possible.',
            count($compact),
            $found['total'],
            $found['total'] - $found['test_only'],
            $found['test_only'],
            $found['probable'],
            $found['total'] - $found['probable'],
        ) . self::untypedSummary($found['untyped_receiver'], $bounds['include_untyped_receiver']);
        if (in_array('time_limit', $candidateTruncationReasons, true)) {
            $summary = $found['total'] === 0 ? 'The candidate search ran out of time before finding evidence.'
                : 'The candidate search ran out of time, so the candidate list is partial. ' . $summary;
        }
        if (in_array('result_limit', $candidateTruncationReasons, true)) {
            $summary .= ' More candidates follow this page; candidate_offset pages past it.';
        }
        $excluded = $found['excluded'];

        return ResultFactory::analysis(
            $project['id'],
            $project['active_scan_id'],
            $summary,
            [
                'dead_code_candidates' => $compact,
                'pagination' => ['list' => 'dead_code_candidates', 'offset' => $bounds['candidate_offset'], 'next_offset' => $found['total'] > $shown ? $shown : null],
                'bounds' => $bounds + [
                    'candidates_total' => $found['total'],
                    'candidates_probable' => $found['probable'],
                    'candidates_possible' => $found['total'] - $found['probable'],
                    'candidates_test_only' => $found['test_only'],
                    'candidates_untyped_receiver' => $bounds['include_untyped_receiver'] ? $found['untyped_receiver'] : 0,
                    'excluded_untyped_receiver' => $bounds['include_untyped_receiver'] ? 0 : $found['untyped_receiver'],
                    'candidates_truncated' => $candidateTruncationReasons !== [],
                    'candidate_truncation_reasons' => $candidateTruncationReasons,
                    'excluded_inherited_methods' => $excluded['inherited'] ?? 0,
                    'excluded_contract_methods' => $excluded['contracts'] ?? 0,
                    'excluded_constructors' => $excluded['constructors'] ?? 0,
                    'excluded_convention_discovered' => $found['convention_excluded'],
                    'suppressed_candidates' => $excluded['suppressed'] ?? 0,
                    'annotated_false_positives' => $excluded['annotated_false_positives'] ?? 0,
                    'annotated_intentional' => $excluded['annotated_intentional'] ?? 0,
                ],
            ],
            evidence: [],
            warnings: [
                'Dead-code results are candidates only; reflection, configuration, templates, registry arrays, callbacks, dispatch tables, and framework conventions may reference a component without a visible static edge.',
                'reason_code names why a candidate is only possible: `framework_role` (a framework role may reach it by convention), `dynamic_origin` (it was found by a fallback, not the syntax tree), `untyped_receiver`, `shape_contract`, `uncontracted_literal`, `external_ancestor`, `macro_items` (a module invoking a macro among its items, whose expansion is not seen) or `implicit_protocol`; `unreferenced` or `test_only` when nothing qualifies it. inspect_component or the full answer gives the reason in words.',
            ],
            truncated: $found['truncated'] || $candidateTruncationReasons !== [],
            answer: QueryCoverage::search(array_values(array_diff($candidateTruncationReasons, ['result_limit'])), $found['total'] > 0),
            presentation: QueryCoverage::lists(['dead_code_candidates' => $compact], ['dead_code_candidates' => $found['total']]),
            bounds: $bounds,
        );
    }

    /**
     * The summary's word on the candidates only an untyped receiver makes
     * possible: left out, or listed after every other candidate when the
     * caller asked for them.
     */
    private static function untypedSummary(int $untyped, bool $included): string
    {
        if ($untyped === 0) {
            return '';
        }

        return $included
            ? sprintf(' %d of them are possible only because a member of that name is called on a receiver the scan could not type; they are listed after all the others.', $untyped)
            : sprintf(' %d more are left out: possible only because a member of that name is called on a receiver the scan could not type (include_untyped_receiver lists them).', $untyped);
    }

    /**
     * The hubs and hotspots as reported, and the evidence for them and the
     * candidates, from rows loaded for the reported page only.
     *
     * @param array{hubs: array<int, int>, hotspots: array<int, int>} $ranked
     * @param array{ids: list<string>} $slice
     * @param array{in: list<int>, out: list<int>, cross: list<int>} $metrics
     * Each candidate gets the `path` and `line` it is declared at, so a
     * compact answer locates it without a lookup per candidate.
     *
     * @param list<array<string, mixed>> $deadCandidates
     * @param array<string, true> $cycleMembers
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>, 3: list<array<string, mixed>>}
     */
    private function reportedPage(array $ranked, array $slice, array $metrics, array $deadCandidates, array $cycleMembers): array
    {
        $reported = [];
        foreach ([...array_keys($ranked['hubs']), ...array_keys($ranked['hotspots'])] as $index) {
            $reported[$slice['ids'][$index]] = true;
        }
        foreach ($deadCandidates as $item) {
            $reported[$item['component']['id']] = true;
        }
        // Rows for the reported page only: the ranked components and the candidates.
        $rows = $this->candidates->rows(array_map('strval', array_keys($reported)));
        [$hubs, $hotspots] = $this->rankedComponents($ranked, $slice, $metrics, $rows, $cycleMembers);
        $evidence = [];
        foreach (array_keys($reported) as $id) {
            $row = $rows[$id] ?? null;
            if ($row === null) {
                continue;
            }
            if ($row['relative_path'] !== null) {
                $evidence[] = [
                    'component_id' => $id, 'path' => $row['relative_path'],
                    'start_line' => $row['start_line'], 'end_line' => $row['end_line'],
                ];
            }
        }
        foreach ($deadCandidates as $index => $item) {
            $row = $rows[$item['component']['id']] ?? null;
            $deadCandidates[$index]['path'] = $row['relative_path'] ?? null;
            $deadCandidates[$index]['line'] = isset($row['start_line']) ? (int) $row['start_line'] : null;
        }

        return [$hubs, $hotspots, $evidence, $deadCandidates];
    }

    /**
     * The nodes architecture_health ranks, as the facts the ranking reads.
     *
     * Each node in the slice is numbered in rank order and keeps its in and
     * out degree, whether it is external, whether it is test code, and which
     * boundaries it belongs to; nothing else about it is held. Rank order puts
     * the components the ranking keeps first (external and test ones last,
     * unless the caller includes them), then the highest degree, then name.
     * Degree is counted in SQL over every selected edge of the project, so a
     * node's callers count whether or not they are in the slice, and
     * `max_nodes` drops the lowest-ranked nodes, which cannot be hubs while
     * the window holds a rankable one. The slice used to be the first
     * `max_nodes` by name, which dropped a hub named late together with every
     * edge from outside the window. The boundaries are kept as one of a few
     * distinct sets (most nodes share their set with many others), with the
     * repository-wide boundaries left out because they partition nothing.
     *
     * Degree is two grouped counts, one per end, so each reads a covering
     * index (`edges_project_target_idx`, `edges_project_source_idx`, which
     * hold the origin enriched edges are left out by) when no confidence
     * filter is asked for. Memberships are read in node order from
     * `boundary_memberships_project_node_idx` alone, which holds the boundary
     * too; ordering by `bm.boundary_id` rather than its equal `b.id` keeps that
     * order the index's own, with no sort. The counts finish before the first row
     * arrives, so the first `page` rows (the hubs a caller asked for) are kept
     * even when the deadline has passed by then; the deadline is honoured from
     * the next row on, and still reported.
     *
     * @param list<string> $edgeKinds
     * @param array{nodes: int, page: int, external: bool, tests: bool} $bounds max_nodes, the page size, and whether externals and tests are ranked
     * @return array{ids: list<string>, index: array<string, int>, in: list<int>, out: list<int>, external: list<bool>, test: array<int, true>, boundary_set: array<int, int>, boundary_sets: list<list<string>>, truncation_reasons: list<string>}
     */
    private function healthSlice(string $projectId, array $edgeKinds, int $minimumRank, array $bounds, int $deadline): array
    {
        $slice = ['ids' => [], 'index' => [], 'in' => [], 'out' => [], 'external' => [], 'test' => [], 'boundary_set' => [], 'boundary_sets' => [], 'truncation_reasons' => []];
        $filter = sprintf('project_id = ? AND %s AND %s', EnrichedFacts::excludeSql('edges'), EdgeQueries::kindIn('kind', $edgeKinds));
        $filterValues = [$projectId, ...$edgeKinds];
        if ($minimumRank > 1) {
            $filter .= ' AND ' . ConfidenceRank::atLeast('confidence');
            $filterValues[] = $minimumRank;
        }
        $statement = $this->pdo->prepare(
            'SELECT n.id, n.kind, n.origin, COALESCE(i.degree, 0) AS in_degree, COALESCE(o.degree, 0) AS out_degree FROM nodes n ' .
            sprintf('LEFT JOIN (SELECT target_id AS node_id, COUNT(*) AS degree FROM edges WHERE %s GROUP BY target_id) i ON i.node_id = n.id ', $filter) .
            sprintf('LEFT JOIN (SELECT source_id AS node_id, COUNT(*) AS degree FROM edges WHERE %s GROUP BY source_id) o ON o.node_id = n.id ', $filter) .
            'WHERE n.project_id = ? AND ' . SnapshotFacts::nativeSql('nodes', 'n') . ' ORDER BY CASE WHEN (? = 1 AND (substr(n.kind, 1, 9) = \'external_\' OR n.origin IN (\'external\', \'unresolved\'))) ' .
            'OR (? = 1 AND n.id IN (SELECT node_id FROM classifications WHERE project_id = ? AND role = ?)) THEN 1 ELSE 0 END, ' .
            'COALESCE(i.degree, 0) + COALESCE(o.degree, 0) DESC, n.canonical_name, n.id LIMIT ?',
        );
        $values = [...$filterValues, ...$filterValues, $projectId, $bounds['external'] ? 0 : 1, $bounds['tests'] ? 0 : 1, $projectId, ReportableComponent::TEST_ROLE];
        foreach ($values as $position => $value) {
            $statement->bindValue($position + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->bindValue(count($values) + 1, $bounds['nodes'] + 1, PDO::PARAM_INT);
        $statement->execute();
        // Streamed: max_nodes reaches 50,000 rows, and fetchAll() read every
        // one of them before the deadline was ever consulted.
        $seen = 0;
        try {
            while (($row = $statement->fetch()) !== false) {
                if (++$seen > $bounds['nodes']) {
                    $slice['truncation_reasons'] = ['node_limit'];
                    break;
                }
                if ($seen > $bounds['page'] && ($seen - $bounds['page']) % 64 === 1 && $this->now() > $deadline) {
                    $slice['truncation_reasons'] = ['time_limit'];
                    break;
                }
                $slice['index'][$row['id']] = count($slice['ids']);
                $slice['ids'][] = (string) $row['id'];
                $slice['in'][] = (int) $row['in_degree'];
                $slice['out'][] = (int) $row['out_degree'];
                $slice['external'][] = ReportableComponent::isExternal((string) $row['kind'], $row['origin']);
            }
        } finally {
            $statement->closeCursor();
        }

        $tests = $this->pdo->prepare('SELECT DISTINCT node_id FROM classifications WHERE project_id = ? AND role = ?');
        $tests->execute([$projectId, ReportableComponent::TEST_ROLE]);
        while (($nodeId = $tests->fetchColumn()) !== false) {
            if (isset($slice['index'][$nodeId])) {
                $slice['test'][$slice['index'][$nodeId]] = true;
            }
        }

        $repositoryWide = $this->repositoryWideBoundaryIds($projectId);
        $memberships = $this->pdo->prepare(
            'SELECT bm.node_id, b.id FROM boundary_memberships bm JOIN boundaries b ON b.id = bm.boundary_id ' .
            'WHERE bm.project_id = ? ORDER BY bm.node_id, bm.boundary_id',
        );
        $memberships->execute([$projectId]);
        // Rows arrive grouped by node: each group becomes that node's set.
        $setIndex = [];
        $current = null;
        $members = [];
        while (($row = $memberships->fetch()) !== false) {
            $nodeId = (string) $row['node_id'];
            if ($nodeId !== $current) {
                if ($current !== null) {
                    self::assignBoundarySet($slice, $setIndex, $current, $members);
                }
                $current = $nodeId;
                $members = [];
            }
            if (!isset($repositoryWide[(string) $row['id']])) {
                $members[] = (string) $row['id'];
            }
        }
        if ($current !== null) {
            self::assignBoundarySet($slice, $setIndex, $current, $members);
        }

        return $slice;
    }

    /**
     * Gives a node of the slice its boundary set, adding the set when it is the first node to hold it.
     *
     * A node outside the slice, or one whose boundaries are all repository-wide, gets none.
     *
     * @param array{index: array<string, int>, boundary_set: array<int, int>, boundary_sets: list<list<string>>} $slice
     * @param array<string, int> $setIndex the sets so far, keyed by their members
     * @param list<string> $members the node's boundary ids, sorted
     */
    private static function assignBoundarySet(array &$slice, array &$setIndex, string $nodeId, array $members): void
    {
        if ($members === [] || !isset($slice['index'][$nodeId])) {
            return;
        }
        $key = implode("\0", $members);
        if (!isset($setIndex[$key])) {
            $setIndex[$key] = count($slice['boundary_sets']);
            $slice['boundary_sets'][] = $members;
        }
        $slice['boundary_set'][$slice['index'][$nodeId]] = $setIndex[$key];
    }

    /**
     * One streamed pass over the edge slice, producing the cross-boundary
     * degree hotspots rank on. In and out degree come from the slice, counted
     * in SQL over every selected edge; they are passed through unchanged.
     * Cross-boundary degree still needs both ends of an edge in the node slice
     * (an edge to a node outside it has no boundary set to compare) and is
     * read from the edge stream `max_edges` bounds.
     *
     * Extracted from architectureHealth because that method is up against the
     * repository's own function-length budget, and this is the seam that pays:
     * everything here is the edge walk and the counters it fills, and nothing
     * here decides what any of it means. Dead-code candidates are decided over
     * the whole graph by DeadCodeCandidates, not from this slice. Every row is
     * also handed to `$graph`, so the cycle signal reads no edge again.
     *
     * @param array{index: array<string, int>, in: list<int>, out: list<int>, boundary_set: array<int, int>, boundary_sets: list<list<string>>} $slice
     * @return array{
     *     metrics: array{in: list<int>, out: list<int>, cross: list<int>},
     *     edges_examined: int,
     *     truncation_reasons: list<string>,
     * }
     */
    private function walkDegrees(PDOStatement $edges, array $slice, int $maxEdges, int $deadline, CycleGraphBuilder $graph): array
    {
        $count = count($slice['index']);
        $metrics = ['in' => $slice['in'], 'out' => $slice['out'], 'cross' => array_fill(0, $count, 0)];
        $edgesExamined = 0;
        // Two nodes cross a boundary when both belong to some boundary and
        // they share none; decided once per pair of distinct sets.
        $disjoint = [];
        $reasons = $this->streamBounded($edges, $maxEdges, $deadline, static function (array $edge) use (&$edgesExamined, &$metrics, &$disjoint, $slice, $graph): bool {
            ++$edgesExamined;
            $graph->add($edge);
            $source = $slice['index'][$edge['source_id']] ?? null;
            $target = $slice['index'][$edge['target_id']] ?? null;
            if ($source === null || $target === null) {
                return true;
            }
            $a = $slice['boundary_set'][$source] ?? null;
            $b = $slice['boundary_set'][$target] ?? null;
            if ($a !== null && $b !== null && $a !== $b) {
                $pair = $a < $b ? $a . ':' . $b : $b . ':' . $a;
                $disjoint[$pair] ??= array_intersect($slice['boundary_sets'][$a], $slice['boundary_sets'][$b]) === [];
                if ($disjoint[$pair]) {
                    ++$metrics['cross'][$source];
                    ++$metrics['cross'][$target];
                }
            }

            return true;
        });

        return ['metrics' => $metrics, 'edges_examined' => $edgesExamined, 'truncation_reasons' => $reasons];
    }

    /**
     * One pass over the node slice, scoring each component for the two
     * rankings architecture_health reports: hubs and static hotspots. Every
     * component the rankings could hold (degree zero included) is also counted
     * into the in-degree histogram, so a bucket says how many there are and
     * the ranking which few are listed.
     *
     * Only the first `$limit` of each ranking are kept, by score and then in
     * the slice's own order (degree, then name); the totals say how many there were.
     * Dead-code candidates are not drawn from the slice; DeadCodeCandidates
     * finds them over the whole project. Nothing here reads the database.
     *
     * @param array{ids: list<string>, index: array<string, int>, external: list<bool>, test: array<int, true>} $slice
     * @param array{in: list<int>, out: list<int>, cross: list<int>} $metrics
     * @param array<string, true> $cycleMembers
     * @return array{hubs: array<int, int>, hotspots: array<int, int>, hub_ids: list<string>, hotspot_ids: list<string>, hub_total: int, hotspot_total: int, excluded_external: int, excluded_tests: int, in_degree: list<array{from: int, to: int|null, components: int}>}
     */
    private function rankNodes(array $slice, array $metrics, array $cycleMembers, bool $includeExternal, bool $includeTests, int $limit, ?PanePages $pages): array
    {
        $hubs = $hotspots = [];
        $excludedExternal = $excludedTests = 0;
        $histogram = array_fill(0, count(self::IN_DEGREE_FROM), 0);
        foreach ($slice['ids'] as $index => $id) {
            $degree = $metrics['in'][$index] + $metrics['out'][$index];
            $external = !$includeExternal && $slice['external'][$index];
            $test = !$external && !$includeTests && isset($slice['test'][$index]);
            if (!$external && !$test) {
                ++$histogram[self::inDegreeBucket($metrics['in'][$index])];
            }
            if ($degree === 0) {
                continue;
            }
            if ($external) {
                ++$excludedExternal;
            } elseif ($test) {
                ++$excludedTests;
            } else {
                $hubs[$index] = $degree;
                $hotspots[$index] = $degree + (2 * $metrics['cross'][$index]) + (isset($cycleMembers[$id]) ? 3 : 0);
            }
        }
        // Stable: equal scores keep the slice's order, degree then name.
        arsort($hubs);
        arsort($hotspots);
        $pages?->capture($slice['index'], $metrics, $hotspots);

        return [
            'hubs' => array_slice($hubs, 0, $limit, true), 'hotspots' => array_slice($hotspots, 0, $limit, true),
            'hub_ids' => array_map(static fn(int $i): string => $slice['ids'][$i], array_keys($hubs)),
            'hotspot_ids' => array_map(static fn(int $i): string => $slice['ids'][$i], array_keys($hotspots)),
            'hub_total' => count($hubs), 'hotspot_total' => count($hotspots),
            'excluded_external' => $excludedExternal, 'excluded_tests' => $excludedTests, 'in_degree' => self::histogram($histogram),
        ];
    }

    /**
     * The ranked page as reported: each component with its row, roles and boundaries, loaded for the page alone.
     *
     * A component whose row is gone (a scan replaced it since the walk) is left out.
     *
     * @param array{hubs: array<int, int>, hotspots: array<int, int>} $ranked
     * @param array{ids: list<string>} $slice
     * @param array{in: list<int>, out: list<int>, cross: list<int>} $metrics
     * @param array<string, array<string, mixed>> $rows
     * @param array<string, true> $cycleMembers
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>}
     */
    private function rankedComponents(array $ranked, array $slice, array $metrics, array $rows, array $cycleMembers): array
    {
        $ids = [];
        foreach ([...array_keys($ranked['hubs']), ...array_keys($ranked['hotspots'])] as $index) {
            $ids[$slice['ids'][$index]] = true;
        }
        $ids = array_map('strval', array_keys($ids));
        $roles = $this->roles($ids);
        $boundaries = $this->boundaryNames($ids);
        $entries = [];
        foreach (['hubs', 'hotspots'] as $list) {
            $entries[$list] = [];
            foreach ($ranked[$list] as $index => $score) {
                $id = $slice['ids'][$index];
                $row = $rows[$id] ?? null;
                if ($row === null) {
                    continue;
                }
                $component = [
                    'id' => $id, 'kind' => $row['kind'], 'canonical_name' => $row['canonical_name'],
                    'display_name' => $row['display_name'], 'origin' => $row['origin'], 'confidence' => $row['confidence'],
                    'roles' => $roles[$id] ?? [], 'boundaries' => $boundaries[$id] ?? [],
                ];
                $degrees = ['in_degree' => $metrics['in'][$index], 'out_degree' => $metrics['out'][$index], 'cross_boundary_degree' => $metrics['cross'][$index]];
                $entries[$list][] = $list === 'hubs'
                    ? ['component' => $component, 'metrics' => $degrees, 'score' => $score]
                    : ['component' => $component, 'factors' => $degrees + ['cycle_participant' => isset($cycleMembers[$id])], 'score' => $score];
            }
        }

        return [$entries['hubs'], $entries['hotspots']];
    }

    /** The bucket of the in-degree histogram `$inDegree` falls in: the last whose lower bound it reaches. */
    private static function inDegreeBucket(int $inDegree): int
    {
        $bucket = 0;
        foreach (self::IN_DEGREE_FROM as $index => $from) {
            if ($inDegree >= $from) {
                $bucket = $index;
            }
        }

        return $bucket;
    }

    /**
     * The histogram's counts as buckets: each one's first and last in-degree
     * (null for the open top bucket) and how many components fall in it.
     *
     * @param list<int> $counts
     * @return list<array{from: int, to: int|null, components: int}>
     */
    private static function histogram(array $counts): array
    {
        $buckets = [];
        foreach (self::IN_DEGREE_FROM as $index => $from) {
            $next = self::IN_DEGREE_FROM[$index + 1] ?? null;
            $buckets[] = ['from' => $from, 'to' => $next === null ? null : $next - 1, 'components' => $counts[$index] ?? 0];
        }

        return $buckets;
    }

    /**
     * Summarize hub and hotspot rankings independently from candidate coverage.
     * A cut cycle search may hide the cycle bonus in hotspot scores. Test-only
     * candidates sort last, so report their count and the confidence split
     * from the full candidate list even when the displayed page contains none.
     * @param list<string> $truncationReasons
     * @param list<string> $candidateTruncationReasons
     */
    private static function healthSummary(int $hubs, int $hotspots, int $candidatesTotal, int $candidatesOnPage, int $testOnlyCandidates, int $probableCandidates, array $truncationReasons, array $candidateTruncationReasons): string
    {
        $summary = sprintf(
            'Ranked %d hubs, %d static hotspots, and %d dead-code candidates: %d with no inbound reference, %d reached only by tests.',
            $hubs,
            $hotspots,
            $candidatesTotal,
            $candidatesTotal - $testOnlyCandidates,
            $testOnlyCandidates,
        );
        if ($candidatesTotal === 0 && in_array('time_limit', $candidateTruncationReasons, true)) {
            $summary = sprintf('Ranked %d hubs and %d static hotspots.', $hubs, $hotspots);
        }
        if ($candidatesTotal > 0) {
            $possible = $candidatesTotal - $probableCandidates;
            $summary .= sprintf(' By confidence: %d probable, %d possible.', $probableCandidates, $possible);
            if ($possible > 0) {
                $summary .= ' A possible one may be reached in a way no scan sees, such as a framework, a callback or a call on an untyped receiver.';
            }
        }
        if ($candidatesOnPage !== $candidatesTotal) {
            $summary .= sprintf(' This page lists %d of them.', $candidatesOnPage);
        }
        if ($truncationReasons !== []) {
            $summary .= sprintf(' The ranking was truncated (%s), so hubs and hotspots beyond that bound are not reported.', implode(', ', $truncationReasons));
        }
        if (in_array('time_limit', $candidateTruncationReasons, true)) {
            $summary .= ' The candidate search ran out of time, so the candidate list is partial.';
        }
        if (in_array('result_limit', $candidateTruncationReasons, true)) {
            $summary .= ' More candidates follow this page; candidate_offset pages past it.';
        }

        return $summary;
    }
}
