<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use InvalidArgumentException;
use Knossos\Configuration\ProjectConfigurationLoader;
use Knossos\Result\Answer;
use Knossos\Result\Presentation;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use PDO;
use Throwable;

/**
 * One-call architectural review of a change set: blast radius, boundary
 * policy violations touching the change, quality-gate delta, and cycles the
 * change participates in. Sections degrade to not_evaluated (with a reason)
 * instead of failing the whole call — a review with partial signal beats an
 * error. The `change` section is the one exception: it stays unguarded by
 * design, because it is the spine of the review and nothing downstream can
 * run without it.
 */
final readonly class ReviewDiffService extends AbstractArchitectureQueryService
{
    public function __construct(
        PDO $pdo,
        ?Closure $clock,
        private ChangeImpactQueryService $changeQueries,
        private ArchitecturePolicyQueryService $policyQueries,
        private QualityGateQueryService $gateQueries,
        private DependencyCycleQuery $cycleQueries,
        ?RequestBudget $budget = null,
    ) {
        parent::__construct($pdo, $clock, $budget);
    }

    /**
     * The review's default `timeout_ms`: the whole call's budget. Measured on
     * this repository's own graph (about 38,000 components, 156,000
     * dependencies, 24 policies, 41 changed files): about 7 s once the
     * baseline's gate figures are kept, and about 11 s the first time, which
     * decodes the baseline archive. The first review after a scan is that
     * first time unless the scan's warmer has kept the figures, so the
     * default holds it with room to spare. 1,000 ms, the old default, held
     * no gate here even warm; it was never enforced on the gate, which ran
     * for 10 s.
     */
    public const DEFAULT_TIMEOUT_MS = 15_000;

    /** The longest budget a review takes, in milliseconds. */
    public const MAX_TIMEOUT_MS = 30_000;

    /** The most one section's own walk accepts, in milliseconds: the checks it runs take 5,000 at most. */
    private const SECTION_MAX_MS = 5000;

    /**
     * One-call review: impact, policy violations, gate delta, and cycles.
     *
     * `$timeoutMs` bounds the whole call. The change's impact has a fifth of
     * it (at least 1,000 ms, at most 5,000), the policy checks and the cycle scan what is
     * left (5,000 ms each at most), and the quality gate, which runs last,
     * the rest. The gate checks its deadline between phases and during graph
     * walks. Snapshot decoding can finish after the deadline. The change's impact
     * is one walk from all its direct components at once
     * ({@see ChangeImpactQueryService::changeReach()}), every dependant within
     * `$maxDepth` and every edge of each, until its share is spent; past it,
     * the walk stops and names `time_limit` in its warnings. A change cut by
     * that or by the change set's limits is `truncated`, with
     * `truncation_reasons` naming the bounds, never `evaluated` on a part;
     * so is the policy or cycle section whose own check was cut.
     * `$limit` bounds only how many impacted components are listed: the
     * policy and cycle sections match the whole impacted set, and
     * `impacted_total` counts it, direct components apart. The cycle section
     * lists 100 cycles at most and `cycles_total` counts them all, given
     * only when the search finished: a cut graph read can split one cycle
     * into several, so a `truncated` section has no total. The baseline's gate
     * figures are kept per archive, so the first review against a new
     * baseline (after any scan, a refresh_if_stale rescan included) decodes
     * the archive and is the slow one.
     *
     * @param list<string> $files
     * @param list<array<string, mixed>>|null $policies
     * @param array<string, int>|null $budgets
     */
    public function reviewDiff(string $projectId, ?string $baseRef = null, array $files = [], ?array $policies = null, ?array $budgets = null, ?string $baselineSnapshot = null, int $maxDepth = 4, int $limit = 100, string $minConfidence = 'possible', int $timeoutMs = self::DEFAULT_TIMEOUT_MS): ResultEnvelope
    {
        self::assertReviewRequest($files, $baseRef, $timeoutMs);
        $deadline = $this->deadline($timeoutMs);
        $project = $this->project($projectId);
        [$change, $impactedIds] = $this->changeQueries->changeReach(
            $projectId,
            $files,
            $files === [],
            $files === [] ? $baseRef : null,
            $maxDepth,
            $limit,
            $minConfidence,
            // A share, not all of it: every millisecond it takes is one the gate does not have. A fifth: the
            // whole walk of a 26-file change of this repository (523 components, 1,908 dependants) took 1.65 s,
            // which a tenth (1.5 s of the default) cut short.
            $this->msLeft($deadline, 1, min(5000, max(1000, intdiv($timeoutMs, 5)))),
        );
        $touched = [];
        foreach ($change->data['direct_components'] as $component) {
            $touched[$component['id']] = true;
        }
        // The whole impacted set, not the `limit` listed: the list is for reading, and
        // a policy or cycle past it touches the change all the same.
        foreach ($impactedIds as $id) {
            $touched[$id] = true;
        }
        $files = $this->budget?->spent() ? [] : $change->data['changed_files'];
        foreach ($this->fileComponents($projectId, $files) as $id) {
            $touched[$id] = true;
        }
        $requestedGate = $baselineSnapshot !== null || ($budgets ?? []) !== [];
        [$policies, $budgets, $configReason] = $this->budget?->spent()
            ? [$policies ?? [], $budgets ?? [], 'The review deadline expired.']
            : $this->withProjectConfig($project, $policies, $budgets);
        $touchingIds = array_map('strval', array_keys($touched));
        [$policyCheck, $wholeCheck] = $this->policySection($projectId, $policies, $touchingIds, $minConfidence, $deadline, $configReason);
        $cycles = $this->cyclesSection($projectId, $touchingIds, $minConfidence, $this->msLeft($deadline));
        // Last, so it has whatever the others left; its check counts the whole project's violations
        // with the policy section's when that one ran at the gate's confidence.
        $qualityGate = $this->gateSection($projectId, $project, $budgets, $policies, $baselineSnapshot, $baseRef, $configReason, $deadline, $requestedGate, $minConfidence === 'possible' ? $wholeCheck : null);
        $sections = [$policyCheck, $qualityGate, $cycles];
        // What cut the reading of the change, never its list.
        $changeReasons = $change->data['bounds']['truncation_reasons'];

        $scope = $change->answer ?? throw new \LogicException();
        $policyAnswer = $policyCheck->answer;
        $cycleAnswer = self::scoped($scope, $cycles->answer);
        $policyData = $policyCheck->data;
        if (isset($policyData['sections'])) {
            $policyData['sections']['touching_violation_count'] = self::scoped($scope, $policyData['sections']['touching_violation_count']);
            $policyAnswer = Answer::aggregate($policyData['sections']);
            $policyData['sections'] = array_map(static fn(Answer $section): array => $section->jsonSerialize(), $policyData['sections']);
        }
        $answer = Answer::aggregate([$scope, $policyAnswer, $qualityGate->answer, $cycleAnswer]);
        $sectionEvidence = array_merge(...array_map(static fn(ReviewSection $section): array => $section->evidence, $sections));
        $evidence = [...$change->ranked['evidence'], ...$sectionEvidence];
        return ResultFactory::analysis(
            $projectId,
            $project['active_scan_id'],
            self::summaryLine($change, count($impactedIds), $policyData, $qualityGate),
            $data = [
                // A change whose analysis was cut (its time share, Git's or the components' cap)
                // was matched in part: truncated, naming the bounds, never evaluated. A list cut at `limit`
                // is neither: `impacted_total` says how many it was cut from.
                'change' => ['answer' => $scope->jsonSerialize(), 'status' => $changeReasons === [] ? 'evaluated' : 'truncated']
                    + array_intersect_key($change->data, array_flip(['changed_files', 'unresolved_files', 'direct_components', 'impacted_components']))
                    + ['impacted_total' => count($impactedIds), 'git' => $change->data['git']]
                    + ['truncation_reasons' => $changeReasons],
                'policy_check' => $policyData + ['answer' => $policyAnswer->jsonSerialize()],
                'quality_gate' => $qualityGate->data + ['answer' => $qualityGate->answer->jsonSerialize()],
                'cycles_touching_change' => $cycles->data + ['answer' => $cycleAnswer->jsonSerialize()],
                // The review's whole budget, not the impact share the change section reported, and
                // not the change's truncation reasons, which its section carries.
                'bounds' => ['timeout_ms' => $timeoutMs] + array_diff_key($change->data['bounds'], ['truncation_reasons' => true]) + ['cycle_scan_limit' => 100],
            ],
            evidence: array_slice($evidence, 0, 100),
            warnings: array_values(array_unique([...$change->warnings, ...array_merge(...array_map(static fn(ReviewSection $section): array => $section->warnings, $sections))])),
            truncated: $changeReasons !== [] || $policyCheck->truncated || $qualityGate->truncated || $cycles->truncated,
            answer: $answer,
            presentation: QueryCoverage::lists($data['change'], ['impacted_components' => count($impactedIds), 'direct_components' => $change->presentation['direct_components']['found']], 'change.')
                + QueryCoverage::lists($policyCheck->data, ['violations_touching_change' => $policyCheck->data['touching_violation_count'] ?? 0], 'policy_check.')
                + QueryCoverage::lists($qualityGate->data, prefix: 'quality_gate.')
                + $cycles->presentation
                + ['evidence' => Presentation::list(count($evidence), min(100, count($evidence)))],
            bounds: $data['bounds'],
            ranked: $cycles->ranked + $policyCheck->ranked + ['change.direct_components' => $change->ranked['direct_components'], 'change.impacted_components' => $change->ranked['impacted_components'], 'evidence' => $evidence],
        );
    }

    /**
     * Validate the review scope and timeout before reading the diff.
     *
     * @param list<string> $files
     */
    public static function assertReviewRequest(array $files, ?string $baseRef, int $timeoutMs): void
    {
        if ($files !== [] && $baseRef !== null) {
            throw new InvalidArgumentException('Provide either files or base_ref, not both.');
        }
        if ($timeoutMs < 1 || $timeoutMs > self::MAX_TIMEOUT_MS) {
            throw new InvalidArgumentException(sprintf('timeout_ms must be between 1 and %d.', self::MAX_TIMEOUT_MS));
        }
    }

    /** Scope a touching check to the part of the change that could be resolved. */
    private static function scoped(Answer $scope, Answer $section): Answer
    {
        if ($section->state === 'not_evaluated' || $scope->state === 'complete') {
            return $section;
        }
        return QueryCoverage::search([...$scope->reasons, ...$section->reasons], $scope->state === 'partial' && $section->state !== 'inconclusive');
    }

    /**
     * The file components among the changed paths: a shell script or another
     * file no worker scans, which has no file row and so is no direct
     * component of the change, though the edges it is the source of
     * (`launches`) are the change's all the same.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private function fileComponents(string $projectId, array $paths): array
    {
        if ($paths === []) {
            return [];
        }
        $statement = $this->pdo->prepare(
            "SELECT id FROM nodes WHERE project_id = ? AND kind = 'file' AND file_id IS NULL " .
            'AND canonical_name IN (SELECT value FROM json_each(?)) ORDER BY id',
        );
        $statement->execute([$projectId, json_encode(array_values($paths), JSON_THROW_ON_ERROR)]);

        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * What is left of the review's budget, in whole milliseconds, between
     * `$floor` and `$cap`.
     */
    private function msLeft(int $deadline, int $floor = 1, int $cap = self::SECTION_MAX_MS): int
    {
        return min($cap, max($floor, (int) ceil(($deadline - $this->now()) / 1_000_000)));
    }

    /**
     * The boundary policy violations touching the change, against the
     * whole project's count, and the whole project's check, for the gate.
     *
     * @param list<array<string, mixed>> $policies
     * @param list<string> $touchingIds
     * @return array{0: ReviewSection, 1: ?ResultEnvelope}
     */
    private function policySection(string $projectId, array $policies, array $touchingIds, string $minConfidence, int $deadline, ?string $configReason): array
    {
        if (($reason = $this->stopped()) !== null) {
            return [self::skipped($reason), null];
        }
        if ($policies === []) {
            return [ReviewSection::notEvaluated($configReason ?? 'No boundary policies declared in knossos.json or supplied.'), null];
        }
        try {
            // Two checks: the whole project's for the total, and one scoped
            // to edges touching the change for those violations. Both
            // counts are the checks' exact `violation_count`, never the
            // length of a 100-violation page, and the touching ones are not
            // filtered out of the whole project's first page.
            $check = $this->policyQueries->checkArchitecture($projectId, $policies, $minConfidence, 100, ArchitecturePolicyQueryService::DEFAULT_MAX_EDGES, $this->msLeft($deadline));
            // More touching components than the narrowed read takes (a change's whole impacted set can be
            // thousands): every edge is read again and those with neither end among them are left out.
            $narrow = count($touchingIds) <= ArchitecturePolicyQueryService::MAX_TOUCHING_IDS;
            $touchingSet = $narrow ? [] : array_fill_keys($touchingIds, true);
            $blocked = $touchingIds === [] ? null : $this->stopped();
            $touching = $touchingIds === [] || $blocked !== null ? null : $this->policyQueries->checkArchitecture(
                $projectId,
                $policies,
                $minConfidence,
                100,
                ArchitecturePolicyQueryService::DEFAULT_MAX_EDGES,
                $this->msLeft($deadline),
                touchingIds: $narrow ? $touchingIds : [],
                include: $narrow ? null : static fn(array $edge): bool => isset($touchingSet[$edge['source_id']]) || isset($touchingSet[$edge['target_id']]),
            );
        } catch (InvalidArgumentException $error) {
            return [ReviewSection::notEvaluated('Policy check failed: ' . $error->getMessage(), 'invalid_policy', true), null];
        }

        // What cut either check short: both counts are then lower bounds. A list cut at its 100 is not one.
        $wholeAnswer = $check->answer ?? throw new \LogicException();
        $touchingAnswer = $blocked !== null ? Answer::inconclusive($blocked) : ($touching->answer ?? Answer::complete());
        $answer = Answer::aggregate([$wholeAnswer, $touchingAnswer]);
        $reasons = $answer->reasons;

        return [new ReviewSection(
            $answer,
            [
                'status' => $reasons === [] ? 'evaluated' : 'truncated',
                'sections' => ['total_violations' => $wholeAnswer, 'touching_violation_count' => $touchingAnswer],
                'policies_evaluated' => count($check->data['policies_evaluated']),
                'total_violations' => (int) ($check->data['bounds']['violation_count'] ?? count($check->data['violations'])),
                'touching_violation_count' => $touching === null ? 0 : (int) ($touching->data['bounds']['violation_count'] ?? count($touching->data['violations'])),
                'violations_touching_change' => $touching === null ? [] : $touching->data['violations'],
                'truncation_reasons' => $reasons,
            ],
            $touching === null ? $check->evidence : $touching->evidence,
            [...$check->warnings, ...($touching === null ? [] : $touching->warnings)],
            $check->truncated || ($touching !== null && $touching->truncated),
            ranked: ['policy_check.violations_touching_change' => $touching->ranked['violations'] ?? []],
        ), $check];
    }

    /**
     * The quality gate against the given baseline snapshot, or the latest
     * retained one other than the active scan, in what is left of the
     * review's budget: `truncated` when that ran out first.
     *
     * @param array<string, mixed> $project
     * @param array<string, int> $budgets
     * @param list<array<string, mixed>> $policies
     * @param ResultEnvelope|null $wholeCheck the policy section's whole-project check, when it is the one the gate would run
     */
    private function gateSection(string $projectId, array $project, array $budgets, array $policies, ?string $baselineSnapshot, ?string $baseRef, ?string $configReason, int $deadline, bool $requested, ?ResultEnvelope $wholeCheck): ReviewSection
    {
        if (($reason = $this->stopped()) !== null) {
            return self::skipped($reason);
        }
        if ($budgets === []) {
            return ReviewSection::notEvaluated($configReason ?? 'No quality budgets declared in knossos.json or supplied.', 'missing_budgets', $requested);
        }
        $source = $baselineSnapshot === null ? 'previous_scan' : 'argument';
        $baselineSnapshot ??= $this->latestNonActiveSnapshot($projectId, (string) $project['active_scan_id']);
        if ($baselineSnapshot === null) {
            return ReviewSection::notEvaluated('No retained snapshot other than the active scan; scan again after the next change to establish a baseline.', 'missing_baseline', $requested);
        }
        try {
            $gate = $this->gateQueries->qualityGate($projectId, $baselineSnapshot, $budgets, $policies, timeoutMs: $this->msLeft($deadline, 0, PHP_INT_MAX), policyCheck: $wholeCheck);
            $baseline = $this->baseline($projectId, (string) $gate->data['baseline_snapshot'], $source);
        } catch (InvalidArgumentException $error) {
            return ReviewSection::notEvaluated('Quality gate failed: ' . $error->getMessage(), 'baseline_unavailable', true);
        }
        $warnings = $gate->warnings;
        if ($baseRef !== null && $source === 'previous_scan') {
            // The changed files come from base_ref; the gate's baseline does not.
            $warnings[] = sprintf(
                'The quality gate compared against the previous scan %s, not the graph of base_ref %s: it shows no regression since that scan. Pass baseline_snapshot with a scan of %s to gate against it.',
                $baseline['snapshot'],
                $baseRef,
                $baseRef,
            );
        }

        if (($gate->data['status'] ?? null) === 'truncated') {
            // Stopped part-way: no budget passed or failed, so there is no verdict to report.
            return new ReviewSection(
                $gate->answer ?? throw new \LogicException(),
                ['status' => 'truncated', 'reason' => $gate->data['reason'], 'baseline_snapshot' => $gate->data['baseline_snapshot'], 'baseline' => $baseline],
                [],
                $warnings,
                true,
            );
        }

        return new ReviewSection(
            $gate->answer ?? throw new \LogicException(),
            [
                'status' => 'evaluated',
                'passed' => $gate->data['passed'],
                'checks' => $gate->data['checks'],
                'baseline_snapshot' => $gate->data['baseline_snapshot'],
                'baseline' => $baseline,
            ],
            $gate->evidence,
            $warnings,
        );
    }

    /**
     * A later graph walk may only use the allowance left by earlier sections.
     * @phpstan-impure
     */
    private function stopped(): ?string
    {
        return match (true) {
            $this->budget?->spent() => 'time_limit',
            $this->budget?->allowance('edges') === 0 => 'edge_limit',
            $this->budget?->allowance('nodes') === 0 => 'node_limit',
            $this->budget?->allowance('paths') === 0 => 'path_limit',
            default => null,
        };
    }

    /** A requested check which earlier sections left no allowance to start. */
    private static function skipped(string $reason): ReviewSection
    {
        return new ReviewSection(Answer::inconclusive($reason), ['status' => 'truncated', 'reason' => $reason], truncated: true);
    }

    /**
     * The dependency cycles the change takes part in.
     *
     * @param list<string> $touchingIds
     */
    private function cyclesSection(string $projectId, array $touchingIds, string $minConfidence, int $timeoutMs): ReviewSection
    {
        if (($reason = $this->stopped()) !== null) {
            return self::skipped($reason);
        }
        // Filtered inside the search, before its limit of 100, so a touching
        // cycle is found however many others sort ahead of it. An empty
        // filter means every cycle, so a change touching nothing skips it.
        if ($touchingIds === []) {
            return new ReviewSection(Answer::complete(), ['status' => 'evaluated', 'cycles' => [], 'cycles_total' => 0, 'truncation_reasons' => []], presentation: QueryCoverage::lists(['cycles_touching_change.cycles' => []]));
        }
        try {
            $cycleResult = $this->cycleQueries->dependencyCycles($projectId, [], $minConfidence, 100, QueryBounds::MAX_NODES, QueryBounds::MAX_EDGES, $timeoutMs, touchingIds: $touchingIds);
        } catch (InvalidArgumentException $error) {
            return ReviewSection::notEvaluated('Cycle scan failed: ' . $error->getMessage(), 'cycle_scan_unavailable', true);
        }

        // A search cut short may have missed a touching cycle: truncated, never
        // evaluated on a part, and with no total. A graph read cut short can
        // split one cycle into several, so its count bounds nothing either
        // way. A list cut only at its 100 is complete as a count: evaluated,
        // as the change is, with the exact total.
        $answer = $cycleResult->answer ?? throw new \LogicException();
        $reasons = $answer->reasons;
        $section = $reasons === []
            ? ['status' => 'evaluated', 'cycles' => $cycleResult->data['cycles'], 'cycles_total' => $cycleResult->data['bounds']['touching_total']]
            : ['status' => 'truncated', 'cycles' => $cycleResult->data['cycles']];

        $presentation = [];
        foreach ($cycleResult->presentation as $path => $counts) {
            $presentation['cycles_touching_change.' . $path] = $counts;
        }

        return new ReviewSection(
            $answer,
            $section + ['truncation_reasons' => $reasons],
            $cycleResult->evidence,
            $cycleResult->warnings,
            $cycleResult->truncated,
            $presentation,
            ['cycles_touching_change.cycles' => $cycleResult->ranked['cycles']],
        );
    }

    /**
     * The review's one-line summary.
     *
     * @param array<string, mixed> $policyCheck
     */
    private static function summaryLine(ResultEnvelope $change, int $impactedTotal, array $policyCheck, ReviewSection $qualityGate): string
    {
        return sprintf(
            '%s, %s, gate %s.',
            $change->answer?->state === 'inconclusive' ? rtrim($change->summary, '.') : sprintf(
                '%d changed file%s, %s%d impacted component%s',
                count($change->data['changed_files']),
                count($change->data['changed_files']) === 1 ? '' : 's',
                $change->answer?->state === 'partial' ? 'at least ' : '',
                $impactedTotal,
                $impactedTotal === 1 ? '' : 's',
            ),
            match ($policyCheck['status']) {
                'evaluated' => $policyCheck['sections']['touching_violation_count']['state'] !== 'complete'
                    ? 'policy coverage incomplete'
                    : sprintf('%d policy violation%s touching the change', $policyCheck['touching_violation_count'], $policyCheck['touching_violation_count'] === 1 ? '' : 's'),
                'truncated' => 'policies truncated',
                default => 'policies not evaluated',
            },
            match ($qualityGate->data['status']) {
                'evaluated' => $qualityGate->answer->state !== 'complete' ? 'incomplete' : ($qualityGate->data['passed'] ? 'passed' : 'FAILED'),
                'truncated' => 'truncated',
                default => $qualityGate->answer->state === 'inconclusive' ? 'blocked (' . rtrim($qualityGate->data['reason'], '.') . ')' : 'not evaluated',
            },
        );
    }

    /**
     * Fill policies and budgets from the project configuration when not supplied.
     *
     * @param array<string, mixed> $project
     * @param list<array<string, mixed>>|null $policies
     * @param array<string, int>|null $budgets
     * @return array{0: list<array<string, mixed>>, 1: array<string, int>, 2: ?string}
     */
    private function withProjectConfig(array $project, ?array $policies, ?array $budgets): array
    {
        if ($policies !== null && $budgets !== null) {
            return [$policies, $budgets, null];
        }
        $reason = null;
        try {
            $root = (string) $project['root_realpath'];
            $configuration = ProjectConfigurationLoader::load($root, [$root]);
            $policies ??= $configuration->policies;
            $budgets ??= $configuration->qualityBudgets;
        } catch (Throwable $error) {
            $reason = 'Project configuration unavailable: ' . substr($error->getMessage(), 0, 300);
            $policies ??= [];
            $budgets ??= [];
        }
        return [$policies, $budgets, $reason];
    }
    /**
     * What the gate compared against: the snapshot, whether it was asked for or
     * is the scan before the active one, and when it was taken.
     *
     * @return array{snapshot: string, source: string, captured_at: ?string, age_seconds: ?int}
     */
    private function baseline(string $projectId, string $snapshot, string $source): array
    {
        $statement = $this->pdo->prepare('SELECT captured_at FROM scan_snapshots WHERE project_id = :project AND scan_id = :scan');
        $statement->execute(['project' => $projectId, 'scan' => $snapshot]);
        $captured = $statement->fetchColumn();
        $at = is_string($captured) ? strtotime($captured) : false;

        return [
            'snapshot' => $snapshot,
            'source' => $source,
            'captured_at' => is_string($captured) ? $captured : null,
            'age_seconds' => $at === false ? null : max(0, time() - $at),
        ];
    }

    /** The most recent retained snapshot, used as the gate baseline. */

    private function latestNonActiveSnapshot(string $projectId, string $activeScanId): ?string
    {
        $statement = $this->pdo->prepare(
            'SELECT scan_id FROM scan_snapshots WHERE project_id = :project AND scan_id <> :active ' .
            'ORDER BY captured_at DESC, rowid DESC LIMIT 1',
        );
        $statement->execute(['project' => $projectId, 'active' => $activeScanId]);
        $scanId = $statement->fetchColumn();
        return is_string($scanId) ? $scanId : null;
    }
}
