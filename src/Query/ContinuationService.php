<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use Knossos\Mcp\NextStepPlanner;
use Knossos\Mcp\ResponseOptions;
use Knossos\Result\Answer;
use Knossos\Result\BudgetedResult;
use Knossos\Result\PageRows;
use Knossos\Result\PageScope;
use Knossos\Result\Presentation;
use Knossos\Result\ResultEnvelope;
use Knossos\Runtime\RuntimeFactory;
use PDO;

/** Retain and page a single query's observed rows without calling its search again. */
final readonly class ContinuationService
{
    private const PLACEHOLDER = '0000000000000000000000000000000000000000000000000000000000000000';
    private const RERUN = 'Bounded rerun required. Repeat the original query with a larger display limit or narrower scope.';

    /** @param (Closure(string): bool)|null $admit The MCP server's live root check. */
    public function __construct(private PDO $pdo, private ?Closure $admit = null) {}

    /**
     * Reserve fixed-width actions before storing any suffix. Adding one can
     * cause a second list to be trimmed, so repeat from the unsliced preview.
     *
     * @param array<string, mixed> $arguments
     * @param Closure(ResultEnvelope): ResultEnvelope $fit
     */
    public function retain(string $tool, array $arguments, ResultEnvelope $original, ResultEnvelope $preview, ResultEnvelope $first, Closure $fit, int $bytes, ?RequestBudget $budget = null): ResultEnvelope
    {
        if ($original->answer === null || !array_filter(array_column($first->presentation, 'more'))) {
            return $first;
        }
        try {
            $project = $this->project($original->projectId);
            if ($project === null || $project['active_scan_id'] !== $original->snapshotId) {
                return $this->fallback($first, $preview, $fit);
            }
            unset($arguments['response_profile'], $arguments['max_bytes'], $arguments['refresh_if_stale']);
            $digest = PageScope::digest($tool, $arguments);
            $store = RuntimeFactory::pageStore($this->pdo);
            $candidate = BudgetedResult::reserve($original, $preview, $first, $fit, $bytes, $budget);
            if ($budget?->spent()) {
                return $first;
            }
            if ($candidate === null) {
                return $this->fallback($first, $preview, $fit);
            }
            $actions = [];
            $rerun = false;
            $stored = false;
            foreach ($candidate->nextSteps as $step) {
                if (($step['tool'] ?? null) !== 'continue_result') {
                    $actions[] = $step;
                    continue;
                }
                $name = $step['section'];
                if (!($candidate->presentation[$name]['more'] ?? false)) {
                    continue;
                }
                $rows = PageRows::list($original, $name);
                $shown = $candidate->presentation[$name]['shown'];
                $scope = new PageScope($project['root_realpath'], $original->projectId, $original->snapshotId, $digest, $name, $original->answer, $project['generation'], $tool, PageRows::answer($original, $name));
                $cursor = $store->put($scope, $rows, $shown, projectRow: PageRows::project(...), budget: $budget);
                if ($budget?->spent()) {
                    return $first;
                }
                if ($cursor === null) {
                    $rerun = true;
                    continue;
                }
                $stored = true;
                $actions[] = NextStepPlanner::page($original->projectId, $name, $cursor);
            }
            if (!$stored) {
                return $this->fallback($first, $preview, $fit);
            }
            if ($rerun) {
                $actions[] = self::guidance(self::RERUN);
            }
            return BudgetedResult::measured($candidate->with(nextSteps: $actions));
        } catch (\PDOException) {
            return $this->fallback($first, $preview, $fit);
        }
    }

    /** Preserve the first answer if even short rerun guidance cannot fit.
     * @param Closure(ResultEnvelope): ResultEnvelope $fit
     */
    private function fallback(ResultEnvelope $first, ResultEnvelope $preview, Closure $fit): ResultEnvelope
    {
        $guided = $fit($preview->with(nextSteps: [...$preview->nextSteps, self::guidance(self::RERUN)]));
        return $guided->answer?->reasons === ['response_budget'] ? $first : $guided;
    }

    /** Read a cursor on its original authorized scan and independently recheck drift. */
    public function resume(string $projectId, string $cursor, ?ResponseOptions $response = null, ?RequestBudget $budget = null): ResultEnvelope
    {
        $profile = $response->profile ?? ResponseOptions::DEFAULT_PROFILE;
        $bytes = $response->maxBytes ?? ResponseOptions::DEFAULT_BYTES;
        $project = $this->project($projectId);
        $store = RuntimeFactory::pageStore($this->pdo);
        $scope = $project === null ? null : $store->resolve($project, $cursor, $project['generation']);
        if ($scope === null || ($page = $store->read($scope, $cursor, 1000, $bytes)) === []) {
            return self::restart($projectId, $profile, $bytes);
        }
        $snapshot = (new StalenessProbe($this->pdo, rootAdmitted: $this->admit))->snapshot($projectId, $budget);
        if ($snapshot->activeScanId !== $scope->snapshotId || $this->project($projectId) !== $project) {
            return self::restart($projectId, $profile, $bytes);
        }
        $remaining = $page['total'] - $page['offset'];
        $base = new ResultEnvelope(
            $projectId,
            $scope->snapshotId,
            "Retained {$scope->section} from {$scope->operation}. A deeper search requires a new query.",
            ['section' => $scope->section, 'offset' => $page['offset'], 'total' => $page['total'], 'rows' => $page['rows']]
                + ($scope->sectionAnswer === null ? [] : ['section_answer' => $scope->sectionAnswer->jsonSerialize()]) + $page['legends'],
            staleness: $snapshot->staleness,
            answer: $scope->answer,
            presentation: ['rows' => Presentation::list($remaining, count($page['rows']))],
        );
        $result = BudgetedResult::fit($base, $bytes, $profile, $budget);
        if (count($result->data['rows'] ?? []) === $remaining) {
            return $result;
        }
        $action = NextStepPlanner::page($projectId, $scope->section, self::PLACEHOLDER);
        $result = BudgetedResult::fit($base->with(nextSteps: [$action]), $bytes, $profile, $budget);
        $shown = count($result->data['rows'] ?? []);
        if ($shown === 0) {
            return BudgetedResult::error($base, $bytes, $profile);
        }
        $next = $store->advance($scope, $cursor, $shown);
        if ($next === null) {
            return self::restart($projectId, $profile, $bytes);
        }
        return BudgetedResult::measured($result->with(nextSteps: [NextStepPlanner::page($projectId, $scope->section, $next)]));
    }

    /**
     * A retained baseline may disappear without the active scan changing.
     * Bind to the ordered archive identities until a history index is present.
     * @return array<string, mixed>|null
     */
    private function project(string $id): ?array
    {
        $query = $this->pdo->prepare('SELECT p.id, p.root_realpath, p.active_scan_id FROM projects p
            JOIN scans s ON s.id=p.active_scan_id AND s.project_id=p.id
            WHERE p.id=?');
        $query->execute([$id]);
        $project = $query->fetch(PDO::FETCH_ASSOC);
        if (!$project || ($this->admit !== null && !($this->admit)($project['root_realpath'])) || realpath($project['root_realpath']) !== $project['root_realpath']) {
            return null;
        }
        $history = $this->pdo->prepare('SELECT scan_id FROM scan_snapshots WHERE project_id=? ORDER BY scan_id');
        $history->execute([$id]);
        $project['generation'] = PageScope::digest('archives', $history->fetchAll(PDO::FETCH_COLUMN));
        return $project;
    }

    /** Refuse all misses identically without disclosing any stored scope. */
    private static function restart(string $id, string $profile, int $bytes): ResultEnvelope
    {
        $why = 'Restart the original query. The cursor is unavailable for this project and snapshot.';
        return BudgetedResult::fit(new ResultEnvelope(
            $id,
            '',
            $why,
            [],
            nextSteps: [self::guidance($why)],
            answer: Answer::inconclusive('continuation_unavailable'),
        ), $bytes, $profile);
    }

    /** Explain how to recover without pretending a rerun is a page.
     * @return array<string, mixed>
     */
    private static function guidance(string $why): array
    {
        return ['kind' => 'guidance', 'args' => [], 'why' => $why];
    }
}
