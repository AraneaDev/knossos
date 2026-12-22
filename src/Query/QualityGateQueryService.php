<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use InvalidArgumentException;
use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use Knossos\Store\CountedSnapshotFigures;
use Knossos\Store\SnapshotPayload;
use Knossos\TestFidelity\{ActiveTestFindings, SnapshotFindingsView};
use PDO;

/**
 * The CI gate, branch comparison and trends process one graph at a time
 * with {@see SnapshotMetrics} to keep memory bounded.
 */
final readonly class QualityGateQueryService extends AbstractArchitectureQueryService
{
    /** The fewest components depending on one for it to count as a hub that grew. */
    private const HUB_MIN = 10;

    private SnapshotResolver $snapshots;
    private SnapshotMetrics $metrics;

    /**
     * @param ArchitecturePolicyQueryService $policyQueries the policy check the gate and the comparison count violations with
     * @param ProjectCatalogQueryService $catalog the snapshot listing a trend walks
     * @param SnapshotDiffQuery $diffs the diff a trend's release notes come from
     */
    public function __construct(
        PDO $pdo,
        ?Closure $clock,
        private ArchitecturePolicyQueryService $policyQueries,
        private ProjectCatalogQueryService $catalog,
        private SnapshotDiffQuery $diffs,
        ?RequestBudget $budget = null,
    ) {
        parent::__construct($pdo, $clock, $budget);
        $this->snapshots = new SnapshotResolver($pdo);
        $this->metrics = new SnapshotMetrics($pdo, $clock, $budget);
    }

    /**
     * The rules a budget set must meet, checked without the database.
     *
     * Public so a caller can refuse a malformed set before doing any work (the
     * MCP layer runs it before refresh_if_stale rescans); qualityGate() checks
     * through this, so the rules exist once.
     *
     * @param array<mixed> $budgets @param array<mixed> $policies
     */
    public static function validateBudgets(array $budgets, array $policies): void
    {
        $allowed = ['new_cycles', 'boundary_violations', 'error_diagnostics', 'warning_diagnostics', 'hub_degree_growth', 'unreferenced_candidates', 'public_surface_changes', 'new_definite_test_findings'];
        if ($budgets === [] || array_diff(array_keys($budgets), $allowed) !== []) {
            throw new InvalidArgumentException('budgets must contain one or more supported quality limits.');
        }
        foreach ($budgets as $name => $limit) {
            if (!is_int($limit) || $limit < 0 || $limit > 100_000) {
                throw new InvalidArgumentException(sprintf('Budget %s must be an integer between 0 and 100000.', $name));
            }
        }
        if (isset($budgets['boundary_violations']) && $policies === []) {
            throw new InvalidArgumentException('policies are required when boundary_violations is budgeted.');
        }
    }

    /**
     * Budget evaluation against a baseline, optionally as SARIF for CI annotation.
     *
     * The whole gate shares one optional deadline. A policy check can also
     * reach its own 5,000 ms cap. An unfinished budget cannot pass.
     *
     * @param array<string, mixed> $budgets @param list<array<string, mixed>> $policies
     * @param int|null $timeoutMs the time the whole gate may take, in milliseconds; null for no bound
     * @param ResultEnvelope|null $policyCheck the whole project's policy check, already run with these policies at the
     *                                         gate's bounds (100 listed, the default edge limit, `possible` confidence), to count
     *                                         violations from instead of running it again
     */
    public function qualityGate(string $projectId, string $baselineSnapshot, array $budgets, array $policies = [], bool $sarif = false, bool $proposeBaseline = false, ?int $timeoutMs = null, ?ResultEnvelope $policyCheck = null): ResultEnvelope
    {
        $project = $this->project($projectId);
        self::validateBudgets($budgets, $policies);
        $deadline = $timeoutMs === null ? $this->budget?->deadline(GraphSizedBudget::MAX_MS) : $this->deadline(max(0, $timeoutMs));
        $activeScan = (string) ($project['active_scan_id'] ?? '');
        $baseline = $this->snapshots->resolve($projectId, $baselineSnapshot, $activeScan);
        $current = $this->snapshots->resolve($projectId, 'active', $activeScan);
        if ($baseline['scan_id'] === $current['scan_id']) {
            throw new InvalidArgumentException('baseline_snapshot must differ from the active snapshot.');
        }
        $stopped = fn(): ResultEnvelope => self::stoppedGate($projectId, $activeScan, $baseline['scan_id'], $current['scan_id']);
        if ($this->expired($deadline)) {
            return $stopped();
        }
        // Reduce the baseline before reading the active graph to bound peak memory.
        try {
            $before = $this->baselineFigures($projectId, $baseline, $deadline);
            unset($baseline['archived']);
            if ($this->expired($deadline)) {
                return $stopped();
            }
            $after = $this->metrics->gateFigures($this->snapshots->facts($projectId, $current), $before, $deadline);
        } catch (MetricsLimit $limit) {
            return self::stoppedGate($projectId, $activeScan, $baseline['scan_id'], $current['scan_id'], $limit->getMessage());
        }
        if ($this->expired($deadline)) {
            return $stopped();
        }
        $actual = [
            'new_cycles' => count($after['new_cycles']),
            'error_diagnostics' => $after['metrics']['error_diagnostics'],
            'warning_diagnostics' => $after['metrics']['warning_diagnostics'],
            'hub_degree_growth' => max(0, $after['metrics']['max_degree'] - $before['metrics']['max_degree']),
            'unreferenced_candidates' => $after['metrics']['unreferenced_candidates'],
            'public_surface_changes' => count(array_diff_key($before['surface'], $after['surface'])) + count(array_diff_key($after['surface'], $before['surface'])),
        ];
        // Each new cycle named, so a failed budget says which cycle broke it; dependency_cycles lists the same cycle.
        $newCycleMembers = $after['new_cycles'];
        unset($before, $after);
        $gateFindings = new QualityGateFindings($this->pdo);
        $findings = $gateFindings->newDefinite((string) $project['root_realpath'], $projectId, $baseline['scan_id'], array_key_exists('new_definite_test_findings', $budgets));
        $actual['new_definite_test_findings'] = $findings['new'];
        if ($this->expired($deadline)) {
            return $stopped();
        }
        $policyResult = $policies === [] ? null : (($sarif ? null : $policyCheck) ?? $this->policyQueries->checkArchitecture($projectId, $policies, limit: 100, maxEdges: ArchitecturePolicyQueryService::DEFAULT_MAX_EDGES, timeoutMs: $this->policyTimeout($deadline), exportAll: $sarif));
        // A policy scan can stop at its own cap before the gate's deadline.
        $boundaryAnswer = $policyResult === null ? Answer::complete() : ($policyResult->answer ?? Answer::inconclusive('policy_coverage_unknown'));
        if (in_array('time_limit', $boundaryAnswer->reasons, true) && $this->expired($deadline)) {
            return $stopped();
        }
        if ($policyResult !== null) {
            // Count all observed violations, including those past the listing limit.
            $actual['boundary_violations'] = $policyResult->data['bounds']['violation_count'] ?? count($policyResult->data['violations']);
        }
        $boundaryIndeterminate = $boundaryAnswer->state !== 'complete';
        $answers = $policyResult === null ? [] : ['boundary_violations' => $boundaryAnswer];
        $checks = [];
        $passed = !$boundaryIndeterminate;
        foreach ($budgets as $name => $limit) {
            $value = $actual[$name];
            $baselineMissing = $name === 'new_definite_test_findings' && $findings['baseline_missing'];
            $indeterminate = ($name === 'boundary_violations' && $boundaryIndeterminate) || $baselineMissing;
            $checkPassed = !$indeterminate && $value <= $limit;
            $check = ['metric' => $name, 'actual' => $value, 'limit' => $limit, 'passed' => $checkPassed];
            if ($indeterminate) {
                $check['indeterminate'] = true;
                $check['indeterminate_reason'] = $baselineMissing ? 'baseline_has_no_test_findings' : 'boundary_violation_scan_truncated';
            }
            $answers[$name] = !$indeterminate ? Answer::complete() : ($baselineMissing
                ? Answer::inconclusive('baseline_has_no_test_findings')
                : $boundaryAnswer);
            $check['answer'] = $answers[$name]->jsonSerialize();
            $checks[] = $check;
            $passed = $passed && $checkPassed;
        }
        $answer = Answer::aggregate($answers);
        $data = ['passed' => $passed, 'baseline_snapshot' => $baseline['scan_id'], 'active_snapshot' => $current['scan_id'],
            'checks' => $checks, 'metrics' => $actual, 'new_cycle_members' => $newCycleMembers, 'suppressions_invalid' => $findings['suppressions']->invalid()];
        if ($policyResult !== null) {
            $data['policy_check'] = ['answer' => $boundaryAnswer->jsonSerialize()];
        }
        if ($proposeBaseline) {
            $proposed = array_filter($actual, static fn(?int $value): bool => $value !== null);
            foreach ($answers as $metric => $coverage) {
                if ($coverage->state !== 'complete') {
                    unset($proposed[$metric]);
                }
            }
            $data['proposed_baseline'] = ['answer' => $answer->jsonSerialize(), 'budgets' => $proposed, 'requires_review' => true, 'applied' => false];
        }
        if ($sarif) {
            $data['sarif'] = $gateFindings->sarif($projectId, $policyResult, $findings['active']);
            if ($boundaryIndeterminate) {
                $data['sarif']['runs'][0]['properties']['policy_check'] = $data['policy_check'];
            }
        }
        return ResultFactory::analysis(
            $projectId,
            $project['active_scan_id'] ?? '',
            $answer->state !== 'complete' ? QueryCoverage::cause($answer)
                : ($passed ? 'Architecture quality budgets passed.' : 'Architecture quality budgets failed.'),
            $data,
            warnings: ['Baseline proposals are never applied automatically and require review.'],
            answer: $answer,
            presentation: QueryCoverage::lists($data),
            bounds: $timeoutMs === null ? [] : ['timeout_ms' => $timeoutMs],
        );
    }

    /**
     * Whether `$deadline` (hrtime nanoseconds; null for none) has passed.
     *
     * @phpstan-impure it reads the clock
     */
    private function expired(?int $deadline): bool
    {
        return $deadline !== null && $this->now() >= $deadline;
    }

    /** Respect the policy cap and remaining gate deadline. */
    private function policyTimeout(?int $deadline): int
    {
        return $deadline === null ? 5000 : max(1, min(5000, (int) ceil(($deadline - $this->now()) / 1_000_000)));
    }

    /** Aborted metrics support neither a pass nor a failure. */
    private static function stoppedGate(string $projectId, string $activeScan, string $baselineScan, string $currentScan, string $reason = 'time_limit'): ResultEnvelope
    {
        return ResultFactory::analysis(
            $projectId,
            $activeScan,
            "Architecture quality budgets not evaluated ($reason).",
            ['passed' => false, 'status' => 'truncated', 'reason' => $reason, 'baseline_snapshot' => $baselineScan, 'active_snapshot' => $currentScan],
            warnings: ["The quality gate stopped before every budget was computed ($reason). It neither passed nor failed."],
            truncated: true,
            answer: Answer::inconclusive($reason),
        );
    }

    /**
     * Reuse complete archive figures across gates and the warmer.
     * @param array{scan_id: string, is_active: bool, archived: array<string, mixed>|null} $baseline
     * @return array{metrics: array<string, int>, surface: array<string, true>, cycle_of: array<string, int>, cycle_kin: array<string, list<string>>}
     */
    public function baselineFigures(string $projectId, array $baseline, ?int $deadline = null): array
    {
        $archive = $baseline['is_active'] ? null : $baseline['archived'];
        $cache = new SnapshotMetricsCache($this->pdo);
        [$capturedAt, $byteSize] = $archive === null ? ['', 0] : [(string) $archive['captured_at'], (int) $archive['byte_size']];
        $kept = $archive === null ? null : $cache->gateFigures($baseline['scan_id'], $capturedAt, $byteSize);
        if ($kept !== null) {
            return $kept;
        }
        $figures = $this->metrics->gateFigures($this->snapshots->facts($projectId, $baseline), deadline: $deadline);
        $figures = ['metrics' => $figures['metrics'], 'surface' => $figures['surface'], 'cycle_of' => $figures['cycle_of'], 'cycle_kin' => $figures['cycle_kin']];
        if ($archive !== null && !$this->expired($deadline)) {
            $cache->putGateFigures($baseline['scan_id'], $capturedAt, $byteSize, $figures);
        }

        return $figures;
    }

    /**
     * Compare each graph with the same metrics used by qualityGate, one at
     * a time. Match components by language, kind and full name. A dependency
     * is new when no impact edge joined that pair before. Use active boundary
     * labels and account for moved components when identifying new cycles.
     * Report growing hubs once they reach HUB_MIN dependants. Count every
     * match before limiting each list.
     * @param list<array<string, mixed>> $policies the project's declared policies (none: no violations are checked)
     * @return array<string, mixed>
     */
    public function branchComparison(string $projectId, string $baseSnapshot, array $policies, int $limit = 8): array
    {
        $project = $this->project($projectId);
        $active = (string) ($project['active_scan_id'] ?? '');
        // The base first, reduced to what the comparison asks of it (keyed by identity) and let go,
        // so the two graphs are never held at once.
        $resolved = $this->snapshots->resolve($projectId, $baseSnapshot, $active);
        $reader = new SnapshotGraphReader($this->pdo);
        $was = $this->metrics->baseFigures($resolved['is_active'] ? $reader->active($projectId, $active) : $reader->archivedById($resolved['scan_id']));
        unset($resolved['archived']);
        $facts = $reader->active($projectId, $active);
        $after = $this->metrics->snapshotAnalysis($facts);
        $now = SnapshotMetrics::identityKeys($facts);
        $nodes = SnapshotMetrics::placedNodes($facts);
        unset($facts);
        $labels = BoundaryLabels::load($this->pdo, $projectId)->forProject($projectId);
        $item = static fn(string $id): array => $nodes[$id] + ['boundary' => $labels[$id] ?? null];

        $crossing = [];
        foreach ($after['adjacency'] as $source => $targets) {
            foreach (array_unique($targets) as $target) {
                $from = $labels[$source] ?? null;
                $to = $labels[$target] ?? null;
                if ($from === null || $to === null || $from === $to || !isset($after['reportable'][$source], $after['reportable'][$target])
                    || isset($was['edges'][$now[$source] . "\0" . $now[$target]])) {
                    continue;
                }
                $crossing[] = ['source' => $item($source), 'target' => $item($target)];
            }
        }
        usort($crossing, static fn(array $a, array $b): int => [$a['source']['boundary'], $a['target']['boundary'], $a['source']['canonical_name'], $a['target']['canonical_name']]
            <=> [$b['source']['boundary'], $b['target']['boundary'], $b['source']['canonical_name'], $b['target']['canonical_name']]);

        $cycles = NewCycles::named(NewCycles::of($was['cycle_of'], $after['sccs'], $now, $was['cycle_kin']), $nodes, $now, $item, $limit);

        $idOf = array_flip($now);
        $grown = [];
        foreach (SnapshotMetrics::inDegrees($after, $now) as $key => $degree) {
            $previous = $was['in'][$key] ?? 0;
            if ($degree >= self::HUB_MIN && $degree > $previous) {
                $grown[] = ['component' => $item((string) $idOf[$key]), 'before' => $previous, 'after' => $degree];
            }
        }
        usort($grown, static fn(array $a, array $b): int => [$b['after'] - $b['before'], $b['after'], $a['component']['canonical_name']] <=> [$a['after'] - $a['before'], $a['after'], $b['component']['canonical_name']]);

        $dead = array_values(array_filter($after['unreferenced'], static fn(string $id): bool => !isset($was['dead'][$now[$id]])));
        usort($dead, static fn(string $a, string $b): int => [$nodes[$a]['canonical_name'], $now[$a]] <=> [$nodes[$b]['canonical_name'], $now[$b]]);

        $violations = $this->newViolations($projectId, $policies, $was['edges'], $now, $limit);
        $listed = static fn(array $all): array => ['count' => count($all), 'items' => array_slice($all, 0, $limit)];

        return [
            'base' => $resolved['metadata'],
            'crossing' => $listed($crossing),
            'cycles' => $listed($cycles),
            'hubs' => $listed($grown),
            'dead_code' => $listed(array_map($item, $dead)),
            'violations' => $violations,
        ];
    }

    /**
     * The stub an archive stopped short of its facts stores: its reason, and for a snapshot past the
     * row cap the figures counted without reading it ({@see CountedSnapshotFigures}).
     *
     * @return array<string, mixed>
     */
    private function stoppedArchive(string $scanId): array
    {
        $statement = $this->pdo->prepare('SELECT payload_json FROM scan_snapshots WHERE scan_id = :scan');
        $statement->execute(['scan' => $scanId]);
        $stored = $statement->fetchColumn();
        if (!is_string($stored)) {
            return [];
        }
        $decoded = json_decode(SnapshotPayload::decode($stored), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * A trend point of counted figures: the counts, the diagnostics, and null for what needs the graph itself.
     *
     * @param string|array<string, mixed> $reason
     * @param array{counts: array<string, int>, metrics: array{error_diagnostics: int, warning_diagnostics: int}} $figures
     * @return array<string, mixed>
     */
    private static function partialPoint(string|array $reason, array $figures): array
    {
        return ['partial' => true, 'reason' => $reason, 'counts' => $figures['counts'], 'metrics' => [
            'cycles' => null, 'max_degree' => null, 'error_diagnostics' => $figures['metrics']['error_diagnostics'],
            'warning_diagnostics' => $figures['metrics']['warning_diagnostics'], 'unreferenced_candidates' => null,
        ]];
    }

    /**
     * How metrics moved across recent snapshots, plus release-note material.
     *
     * With `$timeoutMs`, no archive is computed past that budget, nor inside
     * the one read: its point says `time_limit` and carries no figures, `bounds.time_limited` is set
     * and the envelope is truncated. The active snapshot is always there: read
     * back while its scan stays active ({@see SnapshotMetricsCache::live()}),
     * otherwise computed. Without it, every archive is.
     *
     * @param int|null $timeoutMs the time the archives' figures may take, in milliseconds; null for no bound
     */
    public function architectureTrends(string $projectId, int $limit = 10, ?string $releaseFrom = null, ?int $timeoutMs = null): ResultEnvelope
    {
        $this->project($projectId);
        if ($limit < 2 || $limit > 20) {
            throw new InvalidArgumentException('limit must be between 2 and 20.');
        }
        $deadline = $timeoutMs === null ? $this->budget?->deadline(GraphSizedBudget::MAX_MS) : $this->deadline($timeoutMs);
        $cache = new SnapshotMetricsCache($this->pdo);
        // Archives first, each stored as soon as it is computed, so a read
        // killed partway (the pane's is, at 30 s) still leaves the next one less to do.
        $own = !$this->pdo->inTransaction();
        $stored = $own ? $this->storeArchives($cache, $projectId, $limit, $deadline) : [];
        // Then one read transaction from the project row to the last figure, so a
        // scan that publishes partway cannot pair a scan id listed here with
        // figures counted from the scan that replaced it. An archive is never
        // changed, so figures stored for it before this read still hold. Any it
        // computes are stored once it closes, so the read never holds the write lock.
        $own = $own && $this->pdo->beginTransaction();
        try {
            [$trends, $computed] = $this->trendsInOneRead($cache, $projectId, $limit, $releaseFrom, $stored, $deadline);
        } finally {
            if ($own) {
                $this->pdo->commit();
            }
        }
        foreach ($computed as [$scanId, $capturedAt, $byteSize, $figures]) {
            if ($capturedAt === null) {
                $cache->putLive($projectId, $scanId, $figures);
            } else {
                $cache->put($scanId, $capturedAt, (int) $byteSize, $figures);
            }
        }
        return $trends;
    }

    /**
     * Cache each archive separately, newest first. Stop when another read
     * as slow as the longest so far would exceed the deadline. The trend
     * reports any missing figures.
     *
     * @return array<string, array{0: string, 1: int, 2: array{counts: array<string, int>, metrics: array<string, int>}}> what it computed, by scan id: the archive's captured_at and byte size, and the figures
     */
    private function storeArchives(SnapshotMetricsCache $cache, string $projectId, int $limit, ?int $deadline): array
    {
        $stored = [];
        $longest = 0;
        foreach ($this->catalog->listSnapshots($projectId, $limit)->data['snapshots'] as $snapshot) {
            [$scanId, $capturedAt, $byteSize] = [(string) $snapshot['scan_id'], (string) $snapshot['captured_at'], (int) $snapshot['byte_size']];
            if ($snapshot['active'] || $snapshot['complete_archive'] !== true || $cache->get($scanId, $capturedAt, $byteSize) !== null) {
                continue;
            }
            $started = $this->now();
            if ($deadline !== null && $started + $longest >= $deadline) {
                break;
            }
            $this->pdo->beginTransaction();
            try {
                // No active scan named: an archive the listing found is resolved as one.
                $figures = $this->metrics->snapshotFigures($this->snapshots->facts($projectId, $this->snapshots->resolve($projectId, $scanId, '')));
            } catch (MetricsLimit) {
                break;
            } catch (SnapshotTooLargeException|InvalidArgumentException) {
                continue;
            } finally {
                $this->pdo->commit();
            }
            $cache->put($scanId, $capturedAt, $byteSize, $figures);
            $stored[$scanId] = [$capturedAt, $byteSize, $figures];
            $longest = max($longest, $this->now() - $started);
        }

        return $stored;
    }

    /**
     * The trend, and the archived figures it computed for the cache to store.
     *
     * @param array<string, array{0: string, 1: int, 2: array{counts: array<string, int>, metrics: array<string, int>}}> $stored archives' figures already computed, by scan id ({@see self::storeArchives()})
     * @return array{0: ResultEnvelope, 1: list<array{0: string, 1: string|null, 2: int|null, 3: array{counts: array<string, int>, metrics: array<string, int>}}>}
     *         the trend, and what it computed: an archive with its captured_at and byte size, the active snapshot with nulls
     */
    private function trendsInOneRead(SnapshotMetricsCache $cache, string $projectId, int $limit, ?string $releaseFrom, array $stored, ?int $deadline): array
    {
        $project = $this->project($projectId);
        $listed = $this->catalog->listSnapshots($projectId, $limit);
        $series = [];
        $computed = [];
        $timeLimited = false;
        foreach (array_reverse($listed->data['snapshots']) as $snapshot) {
            if ($snapshot['retained'] && $snapshot['complete_archive'] === false) {
                // Stopped short of its facts: a snapshot past the row cap kept what COUNT(*) said of it, a partial point.
                $stub = $this->stoppedArchive($snapshot['scan_id']);
                $series[] = ['scan_id' => $snapshot['scan_id'], 'captured_at' => $snapshot['captured_at'], 'complete' => false]
                    + (isset($stub['figures']) ? self::partialPoint((string) ($stub['reason'] ?? ''), $stub['figures']) : []);
                continue;
            }
            // A complete archive never changes, so its figures are computed once (see SnapshotMetricsCache);
            // the active snapshot is the live tables, which change only with the active scan id: computed once per scan.
            $archived = !$snapshot['active'] && $snapshot['complete_archive'] === true;
            $figures = $snapshot['active'] ? $cache->live($projectId, (string) $snapshot['scan_id']) : null;
            if ($archived) {
                // Computed before this read, while the listing names the same archive; else whatever the cache holds.
                $kept = $stored[$snapshot['scan_id']] ?? null;
                $figures = $kept !== null && [$kept[0], $kept[1]] === [(string) $snapshot['captured_at'], (int) $snapshot['byte_size']]
                    ? $kept[2] : $cache->get($snapshot['scan_id'], (string) $snapshot['captured_at'], (int) $snapshot['byte_size']);
            }
            if ($figures === null && $archived && $deadline !== null) {
                // Under a budget the early stores computed every archive there was time for: one computed
                // here would be stored only once this read ends, lost if the read is killed. No figures, and why.
                $series[] = ['scan_id' => $snapshot['scan_id'], 'captured_at' => $snapshot['captured_at'], 'active' => false, 'complete' => false, 'partial' => true, 'reason' => 'time_limit'];
                $timeLimited = true;
                continue;
            }
            if ($figures === null) {
                try {
                    // One expression, so the facts are freed once counted and never held beside the figures.
                    $figures = $this->metrics->snapshotFigures($this->snapshots->facts($projectId, $this->snapshots->resolve($projectId, $snapshot['scan_id'], $project['active_scan_id'] ?? '')));
                } catch (MetricsLimit $limitReached) {
                    $series[] = ['scan_id' => $snapshot['scan_id'], 'active' => $snapshot['active'], 'complete' => false, 'partial' => true, 'reason' => $limitReached->getMessage()];
                    $timeLimited = true;
                    continue;
                } catch (SnapshotTooLargeException $tooLarge) {
                    // Past what a snapshot is read whole within: a partial point of what COUNT(*) says of the live tables, and why.
                    $series[] = ['scan_id' => $snapshot['scan_id'], 'active' => $snapshot['active'], 'complete' => false]
                        + self::partialPoint($tooLarge->reason(), CountedSnapshotFigures::of($this->pdo, $projectId));
                    continue;
                }
                $computed[] = $archived ? [$snapshot['scan_id'], (string) $snapshot['captured_at'], (int) $snapshot['byte_size'], $figures] : [$snapshot['scan_id'], null, null, $figures];
            }
            $series[] = ['scan_id' => $snapshot['scan_id'], 'active' => $snapshot['active'], 'complete' => true,
                'finished_at' => $snapshot['finished_at'], 'scanner_set_hash' => $snapshot['scanner_set_hash'],
                'config_hash' => $snapshot['config_hash'], 'counts' => $figures['counts'], 'metrics' => $figures['metrics']];
        }
        // Counted from the findings each snapshot was archived with, outside the figures cache: a suppression edit reaches every point.
        $suppressions = ActiveTestFindings::suppressionsOf((string) $project['root_realpath']);
        $findings = new SnapshotFindingsView($this->pdo, $projectId, (string) $project['active_scan_id'], $suppressions);
        foreach ($series as $at => $point) {
            $series[$at] = $point + $findings->counts((string) $point['scan_id']);
        }
        $presentation = QueryCoverage::lists(['series' => $series], ['series' => $listed->presentation['snapshots']['found']]);
        $ranked = [];
        $releaseNotes = null;
        if ($releaseFrom !== null) {
            $diff = $this->diffs->snapshotDiff($projectId, $releaseFrom, 'active', 100);
            foreach ($diff->presentation as $name => $counts) {
                if (str_starts_with($name, 'changes.')) {
                    $presentation['release_notes.' . $name] = $counts;
                    if (isset($diff->ranked[$name])) {
                        $ranked['release_notes.' . $name] = $diff->ranked[$name];
                    }
                }
            }
            $components = $diff->data['changes']['components']['counts'];
            $relationships = $diff->data['changes']['relationships']['counts'];
            $releaseNotes = [
                'from_snapshot' => $diff->data['from']['scan_id'], 'to_snapshot' => $diff->data['to']['scan_id'],
                'markdown' => sprintf(
                    "## Architecture changes\n\n- Components: +%d / -%d / %d changed / %d moved\n- Relationships: +%d / -%d / %d changed / %d moved\n- Confidence: %d raised / %d lowered\n%s",
                    $components['added'],
                    $components['removed'],
                    $components['changed'],
                    $components['moved'],
                    $relationships['added'],
                    $relationships['removed'],
                    $relationships['changed'],
                    $relationships['moved'],
                    $diff->data['confidence_changes']['raised'],
                    $diff->data['confidence_changes']['lowered'],
                    $diff->data['bounds']['changes_truncated'] ? "- Detail output was truncated by the 100-change release-note bound.\n" : '',
                ),
                'changes' => $diff->data['changes'], 'truncated' => $diff->data['bounds']['changes_truncated'],
            ];
        }
        $answers = [];
        foreach ($series as &$point) {
            $reason = $point['reason'] ?? null;
            $code = is_array($reason) ? $reason['code'] : $reason;
            $answers[] = $point['complete'] ? Answer::complete() : QueryCoverage::search([$code ?: 'incomplete_archive'], isset($point['counts']));
            $point['answer'] = $answers[array_key_last($answers)]->jsonSerialize();
        }
        unset($point);
        return [ResultFactory::analysis(
            $projectId,
            $project['active_scan_id'] ?? '',
            sprintf('Reported architecture trends across %d snapshot%s.', count($series), count($series) === 1 ? '' : 's'),
            [
                'series' => $series, 'release_notes' => $releaseNotes, 'suppressions_invalid' => $suppressions->invalid(), 'bounds' => ['limit' => $limit, 'available_truncated' => $listed->truncated, 'time_limited' => $timeLimited],
            ],
            warnings: ['Trend metrics are bounded static signals and scanner/config fingerprint changes can affect comparability.'],
            truncated: $listed->truncated || $timeLimited || ($releaseNotes['truncated'] ?? false),
            answer: $answers === [] ? Answer::complete() : Answer::aggregate($answers),
            presentation: $presentation,
            ranked: $ranked,
            bounds: ['limit' => $limit],
        ), $computed];
    }

    /**
     * The active graph's policy violations whose dependency is new: no impact
     * edge joined the two components before. Null without policies.
     *
     * The base's edges are left out while the check streams, so `count` is
     * exact however many violations the base already had; only `items` is
     * capped. Filtering a capped page afterwards counted a new violation past
     * the base's first 100 as none. `truncated` when the check stopped at its
     * edge or time limit, so the count is a floor.
     *
     * @param list<array<string, mixed>> $policies
     * @param array<string, true> $edgesBefore the base graph's impact edges as identity-key pairs
     * @param array<string, string> $keysNow the active graph's identity keys by id
     * @return array{status: string, count: int, items: list<array<string, mixed>>, truncated: bool}|null
     */
    private function newViolations(string $projectId, array $policies, array $edgesBefore, array $keysNow, int $limit): ?array
    {
        if ($policies === []) {
            return null;
        }
        $isNew = static fn(array $edge): bool => !isset($edgesBefore[($keysNow[(string) $edge['source_id']] ?? '') . "\0" . ($keysNow[(string) $edge['target_id']] ?? '')]);
        try {
            $check = $this->policyQueries->checkArchitecture($projectId, $policies, limit: 100, timeoutMs: 5000, include: $isNew);
        } catch (InvalidArgumentException) {
            return null;
        }
        $fresh = $check->data['violations'];
        // The check's own order follows the graph's storage; the list is the same on every read only once sorted.
        usort($fresh, static fn(array $a, array $b): int => [$a['policy_id'], $a['source']['canonical_name'], $a['target']['canonical_name']] <=> [$b['policy_id'], $b['source']['canonical_name'], $b['target']['canonical_name']]);

        return [
            'status' => 'evaluated',
            'count' => (int) $check->data['bounds']['violation_count'],
            'items' => array_map(static fn(array $v): array => ['policy_id' => (string) $v['policy_id'], 'source' => (string) $v['source']['canonical_name'], 'source_kind' => (string) $v['source']['kind'],
                'target' => (string) $v['target']['canonical_name'], 'target_kind' => (string) $v['target']['kind']], array_slice($fresh, 0, $limit)),
            // A full listing is no early stop: the count goes on past it.
            'truncated' => array_diff($check->data['bounds']['truncation_reasons'], ['result_limit']) !== [],
        ];
    }
}
