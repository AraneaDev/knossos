<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use InvalidArgumentException;
use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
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
    public function __construct(PDO $pdo, ?Closure $clock, private GraphSummaryQuery $summaryQueries, private ChangeImpactQueryService $changeQueries, private ComponentQueryService $componentQueries, private LocationSuggestionService $locationQueries, ?RequestBudget $budget = null)
    {
        parent::__construct($pdo, $clock, $budget);
    }

    /**
     * A bounded, task-shaped evidence bundle for one coding task.
     *
     * @param list<string> $files
     */
    public function architectureContext(string $projectId, string $taskDescription = '', array $files = [], int $maxChars = 30_000, int $timeoutMs = 1500, bool $includeSource = false): ResultEnvelope
    {
        $project = $this->project($projectId);
        $taskDescription = trim($taskDescription);
        self::assertContextRequest($taskDescription, $files, $maxChars, $timeoutMs);
        $allocations = [
            'summary' => (int) floor($maxChars * 0.20),
            'locations' => (int) floor($maxChars * 0.20),
            'change_impact' => (int) floor($maxChars * 0.30),
            'dossiers' => $maxChars - (int) floor($maxChars * 0.70),
        ];
        $deadline = $this->deadline($timeoutMs);
        $summary = $this->now() >= $deadline ? null : $this->summaryQueries->architectureSummary($projectId, 10);
        $locations = $taskDescription === '' || $this->now() >= $deadline ? null : $this->locationQueries->suggestLocation(
            $projectId,
            $taskDescription,
            3,
            5000,
            5000,
            $timeoutMs,
        );
        $change = $files === [] || $this->now() >= $deadline ? null : $this->changeQueries->changedFilesImpact(
            $projectId,
            $files,
            maxDepth: 3,
            limit: 25,
            timeoutMs: $timeoutMs,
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
                : $this->fitContextSection($payload, $allocations[$name]);
        }
        $context = $this->reclaimed([
            'task_description' => $taskDescription === '' ? null : $taskDescription,
            'files' => $files,
            'sections' => $sections,
        ], $payloads, $allocations, $maxChars);
        [$context, $encoded] = self::withinTotal($context, $maxChars);

        $presentation = QueryCoverage::lists(['context.files' => $files, 'context.sections.dossiers.content.items' => $context['sections']['dossiers']['content']['items'] ?? []], ['context.sections.dossiers.content.items' => count($dossierIds)]);
        foreach ($queries as $name => $query) {
            foreach ($query->presentation as $list => $counts) {
                $path = $list === 'evidence' ? $list : "data.$list";
                $presentation["context.sections.$name.content.$path"] = isset($context['sections'][$name]['content'])
                    ? $counts : \Knossos\Result\Presentation::list($counts['found'], 0);
            }
        }
        return new ResultEnvelope(
            $projectId,
            $project['active_scan_id'],
            $skipped !== [] || $cut ? 'The deadline expired before all architecture context sections could be read.' : sprintf('Built bounded architecture context for %s.', $taskDescription === '' ? implode(', ', $files) : $taskDescription),
            ['context' => $context, 'sections' => array_map(static fn(Answer $section): array => $section->jsonSerialize(), $answers),
                'unresolved_files' => $change->data['unresolved_files'] ?? [], 'budget' => [
                    'max_chars' => $maxChars, 'actual_chars' => strlen($encoded), 'allocations' => $allocations,
                    'dossier_candidates' => count($dossierIds), 'dossiers_included' => count($dossiers),
                ]],
            [],
            $includeSource
                ? ['Context sections are bounded static evidence and may omit dynamic runtime behavior.', 'Source snippets are read from the working tree now and may differ from the scanned graph.']
                : ['Context sections are bounded static evidence and may omit dynamic runtime behavior.'],
            $skipped !== [] || $cut || self::isTruncated($context['sections']),
            answer: Answer::aggregate($answers),
            presentation: $presentation,
            bounds: ['max_chars' => $maxChars, 'timeout_ms' => $timeoutMs],
        );
    }

    /**
     * Refuse a request with neither a task nor files, or a task, budget or timeout out of range.
     *
     * @param list<string> $files
     */
    private static function assertContextRequest(string $taskDescription, array $files, int $maxChars, int $timeoutMs): void
    {
        if ($taskDescription === '' && $files === []) {
            throw new InvalidArgumentException('Provide task_description, files, or both.');
        }
        if (mb_strlen($taskDescription) > 2000) {
            throw new InvalidArgumentException('task_description must not exceed 2000 characters.');
        }
        if ($maxChars < 4000 || $maxChars > 100_000) {
            throw new InvalidArgumentException('max_chars must be between 4000 and 100000.');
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

    /**
     * The context with each section that was cut against its own share offered what the whole
     * context leaves spare, kept only where it then fits.
     *
     * A section is fitted against its own share first, so the proportions
     * hold whenever everything fits. What the fixed shares got wrong was the
     * case where they do not: a section over its slice was dropped whole
     * while the budget its neighbours left unspent went nowhere, so a caller
     * asking for 12,000 characters could be handed 2,481 with three of four
     * sections empty. Anything still dropped is offered the remainder, most
     * task-specific section first. The remainder is measured against the
     * whole context, not just the sections, so reclaiming can never overrun
     * the total and force the backstop in {@see self::withinTotal()} to drop a
     * section that fitted. The summary reclaims last because it is the least
     * task-specific, but it must reclaim: leaving it out of this pass made the
     * one section a caller always wants, and the cheapest to hold, the only
     * one that could be dropped over budget its neighbours never spent.
     *
     * @param array<string, mixed> $context
     * @param array<string, ?array<string, mixed>> $payloads
     * @param array<string, int> $allocations
     * @return array<string, mixed>
     */
    private function reclaimed(array $context, array $payloads, array $allocations, int $maxChars): array
    {
        foreach (['change_impact', 'locations', 'dossiers', 'summary'] as $name) {
            if (($context['sections'][$name]['status'] ?? null) !== 'truncated') {
                continue;
            }
            $spare = $maxChars - self::encodedLength($context);
            if ($spare <= $allocations[$name]) {
                continue;
            }
            $reclaimed = $this->fitContextSection($payloads[$name], $spare);
            $candidate = $context;
            $candidate['sections'][$name] = $reclaimed;
            if (self::encodedLength($candidate) <= $maxChars) {
                $context = $candidate;
            }
        }

        return $context;
    }

    /**
     * The context within the total budget, with its encoding: the dossiers, then the locations,
     * then the change impact are omitted until it fits.
     *
     * @param array<string, mixed> $context
     * @return array{0: array<string, mixed>, 1: string}
     */
    private static function withinTotal(array $context, int $maxChars): array
    {
        $encoded = json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        foreach (['dossiers', 'locations', 'change_impact'] as $sectionName) {
            if (strlen($encoded) <= $maxChars) {
                break;
            }
            $context['sections'][$sectionName] = ['status' => 'omitted', 'reason' => 'total_budget'];
            $encoded = json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        return [$context, $encoded];
    }

    /**
     * Whether a section was truncated or omitted, read from each section's own status rather
     * than by substring-matching serialized JSON, which a scanned attribute containing
     * "status":"truncated" would otherwise trip.
     *
     * @param array<string, array<string, mixed>> $sections
     */
    private static function isTruncated(array $sections): bool
    {
        foreach ($sections as $section) {
            if (in_array($section['status'] ?? null, ['truncated', 'omitted'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Serialized size of the context assembled so far, which is what the
     * remaining budget is measured against.
     *
     * @param array<string, mixed> $context
     */
    private static function encodedLength(array $context): int
    {
        return strlen(json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Fit one section inside the remaining byte budget, reporting what it dropped.
     *
     * @param array<string, mixed> $section @return array<string, mixed>
     */
    private function fitContextSection(array $section, int $budget): array
    {
        $encoded = json_encode($section, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (strlen($encoded) <= $budget) {
            return ['status' => 'included', 'chars' => strlen($encoded), 'content' => $section];
        }
        $data = is_array($section['data'] ?? null) ? $section['data'] : $section;
        return [
            'status' => 'truncated',
            'reason' => 'section_budget',
            'original_chars' => strlen($encoded),
            'summary' => is_string($section['summary'] ?? null) ? $section['summary'] : null,
            'available_keys' => array_keys($data),
        ];
    }
}
