<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use InvalidArgumentException;
use Knossos\Git\HistoryIndex;
use Knossos\Result\Answer;
use Knossos\Result\BudgetedResult;
use Knossos\Result\Presentation;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use PDO;

/**
 * Assembles a bounded evidence bundle for one coding task.
 *
 * Built for a caller with a context budget: it selects what is relevant to the
 * task and stops at a byte ceiling, reporting what it omitted rather than
 * truncating quietly. Optionally includes short source excerpts, read through the
 * same root guard as scanning.
 */
final readonly class ArchitectureContextService extends AbstractArchitectureQueryService
{
    /** Display rows from the ranked union, independently of the bounded graph walk. */
    private const IMPACT_PREVIEW = 25;

    public function __construct(PDO $pdo, ?Closure $clock, private GraphSummaryQuery $summaryQueries, private ChangeImpactQueryService $changeQueries, private ComponentQueryService $componentQueries, private LocationSuggestionService $locationQueries, ?RequestBudget $budget = null, private ?HistoryIndex $historyIndex = null)
    {
        parent::__construct($pdo, $clock, $budget);
    }

    /**
     * A bounded, task-shaped evidence bundle for one coding task.
     *
     * @param list<string> $files
     */
    public function architectureContext(string $projectId, string $taskDescription = '', array $files = [], int $maxBytes = 6_000, int $timeoutMs = 1500, bool $includeSource = false, bool $deferFit = false): ResultEnvelope
    {
        $project = $this->project($projectId);
        $taskDescription = trim($taskDescription);
        self::assertContextRequest($taskDescription, $files, $maxBytes, $timeoutMs);
        $allocations = [
            'summary' => (int) floor($maxBytes * 0.20),
            'locations' => (int) floor($maxBytes * 0.20),
            'change_impact' => (int) floor($maxBytes * 0.30),
            'dossiers' => $maxBytes - (int) floor($maxBytes * 0.70),
        ];
        $deadline = $this->deadline($timeoutMs);
        $summary = $this->now() >= $deadline ? null : $this->summaryQueries->architectureSummary($projectId, 10);
        $change = $files === [] || $this->now() >= $deadline ? null : $this->changeQueries->changedFilesImpact(
            $projectId,
            $files,
            maxDepth: 3,
            limit: ImpactAnalysisQuery::MAX_LIMIT,
            timeoutMs: $timeoutMs,
        );
        $budget = $this->budget ?? RequestBudget::start(max(0, intdiv($deadline - $this->now(), 1_000_000)), $this->now(...));
        // A missing declaration can hide a second seed or a governing boundary.
        $limited = in_array('direct_component_limit', $change->answer->reasons ?? [], true);
        $direct = $limited ? [] : ($change->data['direct_components'] ?? []);
        $relevance = ContextRelevance::forTask($this->pdo, $this->historyIndex, $projectId, $project['root_realpath'], $direct, $budget);
        if ($change !== null) {
            if ($budget->stopReason() === null) {
                $change = $relevance->impact($this->pdo, $change);
            }
            $change = self::impactPreview($change);
        }
        $locations = $taskDescription === '' || $this->now() >= $deadline ? null : $this->locationQueries->suggestLocation(
            $projectId,
            $taskDescription,
            3,
            5000,
            5000,
            $timeoutMs,
            context: $relevance,
        );
        $dossierIds = self::dossierIds($change, $locations);
        $cut = false;
        $dossiers = $this->dossiers($projectId, (string) $project['root_realpath'], $dossierIds, $includeSource, $deadline, $cut);
        $queries = array_filter(['summary' => $summary, 'locations' => $locations, 'change_impact' => $change]);
        $answers = [];
        foreach ($queries as $name => $query) {
            $answers[$name] = $query->answer ?? throw new \LogicException();
        }
        $skipped = [];
        foreach (['summary' => true, 'locations' => $taskDescription !== '', 'change_impact' => $files !== []] as $name => $requested) {
            if ($requested && !isset($queries[$name])) {
                $answers[$name] = Answer::inconclusive('time_limit');
                $skipped[$name] = true;
            }
        }
        $missing = array_filter($dossiers, static fn(array $item): bool => ($item['snippet']['status'] ?? null) === 'unavailable');
        $answers['dossiers'] = $cut || ($skipped !== [] && $dossierIds === [])
            ? QueryCoverage::search(['time_limit'], $dossiers !== [])
            : ($missing === [] ? Answer::complete() : Answer::partial('source_unavailable'));
        $payloads = [
            'summary' => $summary?->jsonSerialize(),
            'locations' => $locations?->jsonSerialize(),
            'change_impact' => $change?->jsonSerialize(),
            'dossiers' => ['items' => $dossiers],
        ];
        $sections = [];
        foreach ($payloads as $name => $payload) {
            $sections[$name] = $payload === null
                ? (isset($skipped[$name]) ? ['status' => 'not_evaluated', 'reason' => 'time_limit'] : ['status' => 'not_requested'])
                : ['status' => 'included', 'content' => $payload];
        }
        $context = [
            'task_description' => $taskDescription === '' ? null : $taskDescription,
            'files' => $files,
            'sections' => $sections,
        ];

        $presentation = QueryCoverage::lists(['context.files' => $files, 'context.sections.dossiers.content.items' => $dossiers], ['context.sections.dossiers.content.items' => count($dossierIds)]);
        foreach ($queries as $name => $query) {
            foreach ($query->presentation as $list => $counts) {
                $path = $list === 'evidence' ? $list : "data.$list";
                $presentation["context.sections.$name.content.$path"] = $counts;
            }
        }
        $history = [];
        $ranked = [];
        $reached = [];
        if (isset($change->ranked['impacted_components'])) {
            $ranked['context.sections.change_impact.content.data.impacted_components'] = $change->ranked['impacted_components'];
            $reached = array_column($change->ranked['impacted_components'], 'path', 'path');
        }
        if (isset($locations->ranked['candidates'])) {
            $ranked['context.sections.locations.content.data.candidates'] = $locations->ranked['candidates'];
        }
        $suggestions = array_diff_key($relevance->pairs, $reached);
        if ($suggestions !== []) {
            $leads = [];
            foreach ($suggestions as $pair) {
                $leads[] = ['reason_code' => 'co_change_only'] + $pair;
            }
            $history['historical_suggestions'] = array_slice($leads, 0, 5);
            $ranked['historical_suggestions'] = $leads;
            $presentation += QueryCoverage::lists($history, ['historical_suggestions' => count($leads)]);
        }
        $result = ResultFactory::analysis(
            $projectId,
            $project['active_scan_id'],
            $skipped !== [] || $cut ? 'The deadline expired before all architecture context sections could be read.' : sprintf('Built bounded architecture context for %s.', $taskDescription === '' ? implode(', ', $files) : $taskDescription),
            $history + ['context' => $context, 'sections' => array_map(static fn(Answer $section): array => $section->jsonSerialize(), $answers),
                'unresolved_files' => $change->data['unresolved_files'] ?? [], 'budget' => [
                    'max_bytes' => $maxBytes, 'allocations' => $allocations,
                    'dossier_candidates' => count($dossierIds), 'dossiers_included' => count($dossiers),
                ]],
            evidence: [],
            warnings: $includeSource
                ? ['Context sections are bounded static evidence and may omit dynamic runtime behavior.', 'Source snippets are read from the working tree now and may differ from the scanned graph.']
                : ['Context sections are bounded static evidence and may omit dynamic runtime behavior.'],
            truncated: $skipped !== [] || $cut,
            historyGeneration: $relevance->generation,
            ranked: $ranked,
            answer: Answer::aggregate($answers),
            presentation: $presentation,
            bounds: ['max_bytes' => $maxBytes, 'timeout_ms' => $timeoutMs],
        );
        return $deferFit ? $result : BudgetedResult::fit($result, $maxBytes, 'full', $this->budget);
    }

    /** Preserve the search verdict and complete ranked list for continuation. */
    private static function impactPreview(ResultEnvelope $change): ResultEnvelope
    {
        $data = $change->data;
        $data['impacted_components'] = array_slice($data['impacted_components'], 0, self::IMPACT_PREVIEW);
        $counts = $change->presentation;
        $counts['impacted_components'] = Presentation::list($counts['impacted_components']['found'], count($data['impacted_components']));
        return $change->withData($data)->with(presentation: $counts);
    }

    /**
     * Refuse a request with neither a task nor files, or a task, budget or timeout out of range.
     *
     * @param list<string> $files
     */
    public static function assertContextRequest(string $taskDescription, array $files, int $maxBytes, int $timeoutMs): void
    {
        if ($taskDescription === '' && $files === []) {
            throw new InvalidArgumentException('Provide task_description, files, or both.');
        }
        if (mb_strlen($taskDescription) > 2000) {
            throw new InvalidArgumentException('task_description must not exceed 2000 characters.');
        }
        if ($maxBytes < 2000 || $maxBytes > 100_000) {
            throw new InvalidArgumentException('max_bytes must be between 2000 and 100000.');
        }
        if ($timeoutMs < 1 || $timeoutMs > 5000) {
            throw new InvalidArgumentException('timeout_ms must be between 1 and 5000.');
        }
    }

    /**
     * The components a dossier may be built for: those the changed files declare, then the
     * related members of each suggested location, in that order and each once.
     *
     * @return array<string, true>
     */
    private static function dossierIds(?ResultEnvelope $change, ?ResultEnvelope $locations): array
    {
        $dossierIds = [];
        foreach ($change?->data['direct_components'] ?? [] as $component) {
            $dossierIds[$component['id']] = true;
        }
        foreach ($locations?->data['candidates'] ?? [] as $candidate) {
            foreach ($candidate['related_members'] ?? [] as $component) {
                $dossierIds[$component['id']] = true;
            }
        }

        return $dossierIds;
    }

    /**
     * The dossiers of the first three candidates, each with a source snippet when source is included.
     *
     * @param array<string, true> $dossierIds
     * @return list<array<string, mixed>>
     */
    private function dossiers(string $projectId, string $root, array $dossierIds, bool $includeSource, int $deadline, bool &$cut): array
    {
        $dossiers = [];
        $reader = $includeSource ? new SourceExcerptReader() : null;
        foreach (array_slice(array_keys($dossierIds), 0, 3) as $componentId) {
            if ($this->now() >= $deadline) {
                $cut = true;
                break;
            }
            $dossier = $this->componentQueries->inspectComponent($projectId, $componentId, 5, 5)->jsonSerialize();
            if ($reader !== null && $this->now() >= $deadline) {
                $dossiers[] = $dossier;
                $cut = true;
                break;
            }
            if ($reader !== null) {
                $evidence = $dossier['evidence'][0] ?? null;
                $dossier['snippet'] = $reader->read(
                    $root,
                    is_array($evidence) ? ($evidence['path'] ?? null) : null,
                    is_array($evidence) ? ($evidence['start_line'] ?? null) : null,
                    is_array($evidence) ? ($evidence['end_line'] ?? null) : null,
                );
            }
            $dossiers[] = $dossier;
        }

        return $dossiers;
    }
}
