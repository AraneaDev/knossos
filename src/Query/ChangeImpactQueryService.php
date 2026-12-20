<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use InvalidArgumentException;
use Knossos\Git\GitHistoryProvider;
use Knossos\Git\GitTimeout;
use Knossos\Git\GitWorkingTreeProvider;
use Knossos\Result\Answer;
use Knossos\Result\Presentation;
use Knossos\Result\ResultEnvelope;
use Knossos\Scanner\Protocol\RelativePath;
use Knossos\Store\ChunkedInQuery;
use Knossos\Store\NodeQueries;
use Knossos\Store\SharedNodeKinds;
use PDO;
use Throwable;

/**
 * Answers what a change can affect, from the graph and from Git.
 *
 * Git churn prioritizes frequent changes among the possible static dependants.
 */
final readonly class ChangeImpactQueryService extends AbstractArchitectureQueryService
{
    /** Most changed files one request may name, and most a working tree may contribute. */
    public const MAX_FILES = 50;

    /** The deepest test reach test_impact walks; a launch hop costs no depth. */
    public const MAX_TEST_DEPTH = 12;

    /** Most components the changed files map to directly, each of which fans out into its own impact search. */
    private const MAX_DIRECT_COMPONENTS = 1000;

    /** Most evidence records returned, so a wide change cannot bury the answer in citations. */
    private const MAX_EVIDENCE = 100;

    /** Most bytes of a Git failure quoted back, which is plenty to name the cause. */
    private const MAX_REASON_BYTES = 500;

    public function __construct(PDO $pdo, ?Closure $clock, private ImpactAnalysisQuery $impactQueries, private ?GitHistoryProvider $gitHistory = null, private ?GitWorkingTreeProvider $gitWorkingTree = null, ?RequestBudget $budget = null)
    {
        parent::__construct($pdo, $clock, $budget);
    }

    /**
     * Static blast radius weighted by recent Git churn.
     *
     * Every bound is required: the `change_impact` tool and the CLI take the
     * defaults from the tool catalogue and always pass them all.
     *
     * @param list<string> $edgeKinds
     */
    public function changeImpact(string $projectId, string $symbol, int $sinceDays, int $maxCommits, int $maxDepth, int $limit, array $edgeKinds, string $minConfidence, int $timeoutMs): ResultEnvelope
    {
        if ($sinceDays < 1 || $sinceDays > 3650) {
            throw new InvalidArgumentException('since_days must be between 1 and 3650.');
        }
        if ($maxCommits < 1 || $maxCommits > 5000) {
            throw new InvalidArgumentException('max_commits must be between 1 and 5000.');
        }
        $project = $this->project($projectId);
        $impact = $this->impactQueries->impactAnalysis($projectId, $symbol, $maxDepth, $limit, $edgeKinds, $minConfidence, $timeoutMs);
        $target = $impact->data['target'] ?? null;
        if (!is_array($target)) {
            $unmatched = ($impact->data['candidates'] ?? null) === [];
            return new ResultEnvelope(
                $projectId,
                $project['active_scan_id'],
                $unmatched ? sprintf('No component matched "%s".', $symbol) : 'Change-aware impact requires one unambiguous component.',
                ['impact' => $impact->data, 'git' => ['available' => false, 'reason' => $unmatched ? 'unmatched_target' : 'ambiguous_target'], 'risk_ranking' => []],
                $impact->evidence,
                $impact->warnings,
                $impact->truncated,
                answer: $impact->answer,
                presentation: QueryCoverage::lists($impact->data, prefix: 'impact.') + QueryCoverage::lists(['risk_ranking' => []]),
            );
        }
        $components = [$target['id'] => ['node' => $target, 'distance' => 0, 'path_confidence' => 'certain']];
        foreach ($impact->data['dependants'] ?? [] as $record) {
            $components[$record['node']['id']] = [
                'node' => $record['node'], 'distance' => $record['distance'], 'path_confidence' => $record['path_confidence'],
            ];
        }
        $paths = $this->nodePaths(array_keys($components));
        $gitMetadata = ['available' => false, 'reason' => 'provider_unavailable', 'since_days' => $sinceDays, 'max_commits' => $maxCommits];
        $history = ['files' => [], 'truncated' => false];
        $warnings = $impact->warnings;
        $gitMs = min($timeoutMs, $this->budget?->waitMs() ?? $timeoutMs);
        if ($gitMs === 0) {
            $gitMetadata['reason'] = 'time_limit';
        } elseif ($this->gitHistory !== null) {
            try {
                $history = $this->gitHistory->history($project['root_realpath'], $sinceDays, $maxCommits, $gitMs);
                $gitMetadata = [
                    'available' => true, 'reason' => null, 'since_days' => $sinceDays, 'max_commits' => $maxCommits,
                    'commits_examined' => $history['commits_examined'], 'truncated' => $history['truncated'],
                ];
            } catch (Throwable $error) {
                $gitMetadata['reason'] = $error instanceof GitTimeout ? 'time_limit' : substr($error->getMessage(), 0, self::MAX_REASON_BYTES);
            }
        }
        if (!$gitMetadata['available']) {
            $warnings[] = 'Git change signals were unavailable; static impact is returned with zero change scores: ' . $gitMetadata['reason'];
        }
        $warnings[] = 'Change frequency and authorship are historical signals, not proof of risk or ownership.';
        $ranking = [];
        foreach ($components as $id => $component) {
            $path = $paths[$id] ?? null;
            $signal = is_string($path) && isset($history['files'][$path])
                ? $history['files'][$path]
                : ['commit_count' => 0, 'authors' => [], 'last_changed_at' => null];
            $staticWeight = $maxDepth + 1 - $component['distance'];
            $score = ($signal['commit_count'] * 3) + count($signal['authors']) + $staticWeight;
            $ranking[] = [
                'component' => $component['node'], 'relative_path' => $path, 'distance' => $component['distance'],
                'path_confidence' => $component['path_confidence'], 'change_signals' => $signal,
                'score' => $score,
                'factors' => ['commit_weight' => $signal['commit_count'] * 3, 'author_weight' => count($signal['authors']), 'static_proximity_weight' => $staticWeight],
            ];
        }
        usort($ranking, static fn(array $a, array $b): int => ($b['score'] <=> $a['score'])
            ?: ($a['distance'] <=> $b['distance'])
            ?: ($a['component']['canonical_name'] <=> $b['component']['canonical_name']));
        $evidence = $impact->evidence;
        foreach ($ranking as $index => $record) {
            if ($record['relative_path'] !== null) {
                $evidence[] = [
                    'risk_index' => $index, 'component_id' => $record['component']['id'], 'path' => $record['relative_path'],
                    'change_signals' => $record['change_signals'],
                ];
            }
        }
        $reasons = $impact->answer->reasons ?? throw new \LogicException();
        if (!$gitMetadata['available']) {
            $reasons[] = $gitMetadata['reason'] === 'time_limit' ? 'time_limit' : 'git_unavailable';
        } elseif ($history['truncated']) {
            $reasons[] = 'commit_limit';
        }
        $answer = QueryCoverage::search($reasons, true);
        return new ResultEnvelope(
            $projectId,
            $project['active_scan_id'],
            !$gitMetadata['available'] ? 'Git history unavailable. Ranked components by static impact only.' : sprintf('Ranked %d statically impacted component%s with recent Git change signals.', count($ranking), count($ranking) === 1 ? '' : 's'),
            [...self::recovery($impact->data, $answer), 'target' => $target, 'git' => $gitMetadata, 'risk_ranking' => $ranking, 'static_impact' => $impact->data],
            $evidence,
            $warnings,
            $impact->truncated || $history['truncated'],
            answer: $answer,
            presentation: QueryCoverage::lists(['risk_ranking' => $ranking]) + QueryCoverage::lists($impact->data, array_map(static fn(array $counts): int => $counts['found'], $impact->presentation), 'static_impact.'),
            bounds: $impact->bounds + ['since_days' => $sinceDays, 'max_commits' => $maxCommits],
        );
    }

    /**
     * Walk each directly changed component under one deadline shared with Git.
     * A limit that stops a component walk affects coverage. Cutting the merged
     * list for display only affects presentation.
     * @param list<string> $files @param list<string> $edgeKinds
     */
    public function changedFilesImpact(string $projectId, array $files = [], bool $workingTree = false, ?string $baseRef = null, int $maxDepth = 4, int $limit = 100, array $edgeKinds = [], string $minConfidence = 'possible', int $timeoutMs = 1000): ResultEnvelope
    {
        if ($maxDepth < 1 || $maxDepth > 8) {
            throw new InvalidArgumentException('max_depth must be between 1 and 8.');
        }
        if ($limit < 1 || $limit > ImpactAnalysisQuery::MAX_LIMIT) {
            throw new InvalidArgumentException(sprintf('Limit must be between 1 and %d.', ImpactAnalysisQuery::MAX_LIMIT));
        }
        $this->confidenceThreshold($timeoutMs, $minConfidence);
        self::selectedEdgeKinds($edgeKinds, self::IMPACT_EDGE_KINDS, 'impact');
        // Git and the whole fan-out share one deadline.
        $deadline = $this->deadline($timeoutMs);
        $changeSet = $this->changeSet($projectId, $files, $workingTree, $baseRef, $deadline);
        ['project' => $project, 'files' => $files, 'git' => $git, 'direct' => $direct, 'unresolved' => $unresolved] = $changeSet;
        $impacted = [];
        $overflow = [];
        $entryPoints = [];
        $warnings = [];
        $truncated = $changeSet['truncation_reasons'] !== [];
        $reasons = $changeSet['truncation_reasons'];
        $searchReasons = $reasons;
        $timedOut = false;
        // The direct components whose impact was read in full.
        $read = 0;
        $walks = [];
        $recovery = [];
        foreach ($direct as $node) {
            if ($this->now() > $deadline || $this->budget?->spent() || $this->budget?->fallbackClaimed()) {
                $timedOut = true;
                break;
            }
            $workLimit = $this->budget?->workLimit();
            if ($workLimit !== null) {
                $truncated = true;
                $searchReasons[] = $reasons[] = $workLimit;
                break;
            }
            $walk = $this->impactQueries->impactWalk($projectId, $node['id'], $maxDepth, $limit, $edgeKinds, $minConfidence, $timeoutMs, $deadline);
            $walk->rewind();
            $walks[] = $walk;
        }
        // Release each frontier as soon as its result has been folded into the union.
        for ($index = 0; isset($walks[$index]); ++$index) {
            $walk = $walks[$index];
            unset($walks[$index]);
            $walk->next();
            [$impact, $overflowId] = $walk->getReturn();
            if (isset($impact->data['recovery'])) {
                $recovery = ['recovery' => $impact->data['recovery']];
            }
            if ($overflowId !== null) {
                $overflow[$overflowId] = true;
            }
            foreach ($impact->data['dependants'] ?? [] as $record) {
                $id = $record['node']['id'];
                if (!isset($impacted[$id]) || self::nearerOrSurer($record, $impacted[$id])) {
                    $impacted[$id] = $record;
                }
            }
            foreach ($impact->data['entry_points'] ?? [] as $entry) {
                $entryPoints[$entry['node']['id']] = $entry;
            }
            $warnings = [...$warnings, ...$impact->warnings];
            $truncated = $truncated || $impact->truncated;
            array_push($searchReasons, ...($impact->answer->reasons ?? throw new \LogicException()));
            $reasons[] = $impact->data['bounds']['truncation_reason'] ?? null;
            if (($impact->data['bounds']['truncation_reason'] ?? null) === 'time_limit') {
                $timedOut = true;
            } elseif ($impact->answer->state !== 'inconclusive') {
                ++$read;
            }
        }
        $stopped = $timedOut ? sprintf('Stopped at time_limit after %d of %d direct components were read in full', $read, count($direct)) : null;
        if ($stopped !== null) {
            $truncated = true;
            $reasons[] = 'time_limit';
            $searchReasons[] = 'time_limit';
            $warnings[] = $stopped . ': the dependants and entry points of the rest are not listed. Raise timeout_ms to read them all.';
        }
        uasort($impacted, static fn(array $a, array $b): int => ($a['distance'] <=> $b['distance']) ?: ($a['node']['canonical_name'] <=> $b['node']['canonical_name']));
        $found = count($impacted) + count(array_diff_key($overflow, $impacted));
        $answer = self::changeAnswer($searchReasons, $unresolved, $read > 0 || $found > 0);
        [$impacted, $cut] = Page::cut(array_values($impacted), $limit);
        $truncated = $truncated || $cut;
        $reasons[] = $cut ? 'result_limit' : null;
        ksort($entryPoints, SORT_STRING);
        $evidence = array_map(static fn(array $node): array => [
            'component_id' => $node['id'], 'path' => $node['relative_path'],
            'start_line' => $node['start_line'], 'end_line' => $node['end_line'],
        ], array_slice($direct, 0, self::MAX_EVIDENCE));

        return new ResultEnvelope(
            $projectId,
            $project['active_scan_id'],
            self::changeSummary($answer, count($files), count($direct), $found)
                . ($stopped === null ? '' : ' ' . $stopped . '.'),
            $data = [...self::recovery($recovery, $answer), 'changed_files' => $files, 'unresolved_files' => $unresolved, 'direct_components' => $direct,
                'impacted_components' => $impacted, 'entry_points' => array_values($entryPoints), 'git' => $git,
                'bounds' => ['max_files' => self::MAX_FILES, 'max_direct_components' => self::MAX_DIRECT_COMPONENTS, 'limit' => $limit, 'max_depth' => $maxDepth, 'timeout_ms' => $timeoutMs,
                    'truncation_reasons' => array_values(array_unique(array_filter($reasons, static fn(?string $reason): bool => $reason !== null)))]],
            $evidence,
            array_values(array_unique($warnings)),
            $truncated,
            answer: $answer,
            presentation: QueryCoverage::lists($data, ['impacted_components' => $found, 'direct_components' => $changeSet['direct_found']])
                + ['evidence' => Presentation::list($changeSet['direct_found'], min(count($direct), self::MAX_EVIDENCE))],
            bounds: self::bounds($data['bounds']),
        );
    }

    /**
     * Review the union of dependants in one walk with all direct components as sources.
     * Return the nearest page alongside every reached id for policy and cycle checks.
     * @param list<string> $files
     * @return array{0: ResultEnvelope, 1: list<string>}
     */
    public function changeReach(string $projectId, array $files, bool $workingTree, ?string $baseRef, int $maxDepth, int $limit, string $minConfidence, int $timeoutMs): array
    {
        if ($maxDepth < 1 || $maxDepth > 8) {
            throw new InvalidArgumentException('max_depth must be between 1 and 8.');
        }
        self::assertLimit($limit);
        $deadline = $this->deadline($timeoutMs);
        $changeSet = $this->changeSet($projectId, $files, $workingTree, $baseRef, $deadline);
        $direct = $changeSet['direct'];
        $reach = $direct === [] ? ['dependants' => [], 'truncation_reasons' => []]
            : $this->impactQueries->changeReach($projectId, $direct, $maxDepth, [], $minConfidence, $deadline);
        $impacted = $reach['dependants'];
        usort($impacted, static fn(array $a, array $b): int => ($a['distance'] <=> $b['distance'])
            ?: ($a['node']['canonical_name'] <=> $b['node']['canonical_name'])
            ?: strcmp((string) $a['node']['id'], (string) $b['node']['id']));
        $reasons = array_values(array_unique([...$changeSet['truncation_reasons'], ...$reach['truncation_reasons']]));
        $warnings = ['Impact is a conservative static blast radius; it does not guarantee that a dependant will break.'];
        if (in_array('time_limit', $reach['truncation_reasons'], true)) {
            $warnings[] = sprintf('Stopped at time_limit before every dependant of the %d direct components was read: those not reached are not listed. Raise timeout_ms to read them all.', count($direct));
        }

        $answer = self::changeAnswer($reasons, $changeSet['unresolved'], $impacted !== [] || ($direct !== [] && $reach['truncation_reasons'] === []));
        return [new ResultEnvelope(
            $projectId,
            $changeSet['project']['active_scan_id'],
            self::changeSummary($answer, count($changeSet['files']), count($direct), count($impacted)),
            $data = [...self::recovery($reach, $answer), 'changed_files' => $changeSet['files'], 'unresolved_files' => $changeSet['unresolved'], 'direct_components' => $direct,
                'impacted_components' => array_slice($impacted, 0, $limit), 'git' => $changeSet['git'],
                'bounds' => ['max_files' => self::MAX_FILES, 'max_direct_components' => self::MAX_DIRECT_COMPONENTS, 'limit' => $limit, 'max_depth' => $maxDepth, 'timeout_ms' => $timeoutMs, 'truncation_reasons' => $reasons]],
            array_map(static fn(array $node): array => [
                'component_id' => $node['id'], 'path' => $node['relative_path'],
                'start_line' => $node['start_line'], 'end_line' => $node['end_line'],
            ], array_slice($direct, 0, self::MAX_EVIDENCE)),
            $warnings,
            $reasons !== [],
            answer: $answer,
            presentation: QueryCoverage::lists($data, ['impacted_components' => count($impacted), 'direct_components' => $changeSet['direct_found']])
                + ['evidence' => Presentation::list($changeSet['direct_found'], min(count($direct), self::MAX_EVIDENCE))],
            bounds: self::bounds($data['bounds']),
        ), array_map(static fn(array $record): string => (string) $record['node']['id'], $impacted)];
    }

    /**
     * Return every observed test before display limits so pane readers can merge overlapping chunks.
     * @param list<string> $files
     * @param list<string> $edgeKinds
     * @return array{changeSet: array, search: array,
     *     testFiles: list<array{path: string, distance: int, via: list<string>}>,
     *     wiredFiles: list<array{path: string, distance: int, via: list<string>}>,
     *     reasons: list<string>, answer: Answer}
     */
    public function testReach(string $projectId, array $files, int $maxDepth, int $timeoutMs, bool $workingTree = false, ?string $baseRef = null, array $edgeKinds = [], string $minConfidence = 'possible'): array
    {
        if ($maxDepth < 1 || $maxDepth > self::MAX_TEST_DEPTH) {
            throw new InvalidArgumentException(sprintf('max_depth must be between 1 and %d.', self::MAX_TEST_DEPTH));
        }
        $minimumRank = $this->confidenceThreshold($timeoutMs, $minConfidence)[$minConfidence];
        $edgeKinds = self::selectedEdgeKinds($edgeKinds, self::IMPACT_EDGE_KINDS, 'impact');
        // One deadline for the whole request, Git included.
        $deadline = $this->deadline($timeoutMs);
        $changeSet = $this->changeSet($projectId, $files, $workingTree, $baseRef, $deadline);
        $search = (new TestReachSearch($this->pdo, $this->clock))
            ->search($projectId, array_column($changeSet['direct'], 'id'), $maxDepth, $edgeKinds, $minimumRank, $deadline, budget: $this->budget);
        // A file holding any test that reaches the change by a call is a direct one;
        // the rest reach it only because they build the application.
        $testFiles = $this->testFiles(array_diff_key($search['tests'], $search['wired']));
        $direct = array_flip(array_column($testFiles, 'path'));
        $wiredFiles = array_values(array_filter(
            $this->testFiles(array_intersect_key($search['tests'], $search['wired'])),
            static fn(array $entry): bool => !isset($direct[$entry['path']]),
        ));
        $reasons = [...$changeSet['truncation_reasons'], ...$search['truncation_reasons']];
        $answer = self::changeAnswer(
            $search['depth_horizon'] ? [...$reasons, 'depth_horizon'] : $reasons,
            $changeSet['unresolved'],
            $testFiles !== [] || $wiredFiles !== [] || ($search['edges_examined'] > 0 && !in_array('time_limit', $reasons, true)) || ($changeSet['direct'] !== [] && $reasons === []),
        );
        return compact('changeSet', 'search', 'testFiles', 'wiredFiles', 'reasons', 'answer');
    }

    /**
     * Find tests that statically reach the change. Search beyond production hubs
     * before limiting the direct and wiring lists. Data-driven tests and glob-only
     * discovery can remain invisible even after a complete graph walk.
     * @param list<string> $files @param list<string> $edgeKinds
     */
    public function testImpact(string $projectId, array $files = [], bool $workingTree = false, ?string $baseRef = null, int $maxDepth = 4, int $limit = 100, array $edgeKinds = [], string $minConfidence = 'possible', int $timeoutMs = 1000): ResultEnvelope
    {
        self::assertLimit($limit);
        ['changeSet' => $changeSet, 'search' => $search, 'testFiles' => $testFiles, 'wiredFiles' => $wiredFiles, 'reasons' => $reasons, 'answer' => $answer]
            = $this->testReach($projectId, $files, $maxDepth, $timeoutMs, $workingTree, $baseRef, $edgeKinds, $minConfidence);
        $found = count($testFiles);
        $foundWired = count($wiredFiles);
        $summary = match (true) {
            $answer->state === 'inconclusive' => QueryCoverage::cause($answer),
            $changeSet['files'] === [] => 'Git reported no changed files.',
            $found === 0 && $foundWired > 0 => sprintf('%s%d test file%s the change only through application wiring.', $answer->state === 'partial' ? 'At least ' : '', $foundWired, $foundWired === 1 ? ' reaches' : 's reach'),
            $found === 0 && $answer->state === 'partial' => QueryCoverage::cause($answer),
            default => sprintf('%s%d test file%s statically exercise%s the change.', $answer->state === 'partial' ? 'At least ' : '', $found, $found === 1 ? '' : 's', $found === 1 ? 's' : ''),
        };
        if ($found > 0 && $foundWired > 0) {
            $summary .= sprintf(' %d more reach it only through a composition root that builds the application (test_files_via_wiring).', $foundWired);
        }
        if ($reasons !== []) {
            $summary .= sprintf(' The search was truncated (%s), so test files beyond that bound are not listed.', implode(', ', $reasons));
        }
        if ($search['depth_horizon']) {
            $reasons[] = 'depth_horizon';
            $summary .= sprintf(
                ' The search stopped at max_depth %d with dependants still unread, so tests further away are not listed; raise max_depth (up to %d) to look further.',
                $maxDepth,
                self::MAX_TEST_DEPTH,
            );
        }
        // One limit for both lists, the direct files first.
        if ($found + $foundWired > $limit) {
            $reasons[] = 'result_limit';
            $summary .= sprintf(' The %s truncated to the first %d of %d test files.', $foundWired > 0 ? 'lists were' : 'list was', $limit, $found + $foundWired);
            $testFiles = array_slice($testFiles, 0, $limit);
            $wiredFiles = array_slice($wiredFiles, 0, $limit - count($testFiles));
        }

        $routes = QueryCoverage::routePreviews($testFiles, 'test_files') + QueryCoverage::routePreviews($wiredFiles, 'test_files_via_wiring');
        return new ResultEnvelope(
            $projectId,
            $changeSet['project']['active_scan_id'],
            $summary,
            $data = [
                'changed_files' => $changeSet['files'],
                'unresolved_files' => $changeSet['unresolved'],
                ...self::recovery($search, $answer),
                'test_files' => $testFiles,
                'test_files_via_wiring' => $wiredFiles,
                'bounds' => [
                    'max_files' => self::MAX_FILES, 'max_direct_components' => self::MAX_DIRECT_COMPONENTS, 'limit' => $limit, 'max_depth' => $maxDepth, 'timeout_ms' => $timeoutMs,
                    'max_visited' => TestReachSearch::MAX_VISITED, 'max_edges' => TestReachSearch::MAX_EDGES,
                    'visited_nodes' => $search['visited'], 'edges_examined' => $search['edges_examined'],
                    'test_files_found' => $found, 'test_files_via_wiring_found' => $foundWired, 'truncation_reasons' => $reasons,
                ],
            ],
            array_slice(array_map(static fn(array $entry): array => ['path' => $entry['path'], 'start_line' => null, 'end_line' => null], $testFiles), 0, self::MAX_EVIDENCE),
            ['Test impact is a static lower bound: run these first, not only these. Data-driven tests, fixtures, and glob-only discovery are not visible to the graph, and the test search is bounded; see answer.reasons and presentation.'],
            $reasons !== [],
            answer: $answer,
            presentation: QueryCoverage::lists($data, ['test_files' => $found, 'test_files_via_wiring' => $foundWired]) + $routes
                + ['evidence' => Presentation::list($found, min(count($testFiles), self::MAX_EVIDENCE))],
            bounds: self::bounds($data['bounds']),
        );
    }

    /**
     * Include unresolved inputs alongside any limits on the traversal.
     * @param list<string> $reasons @param list<string> $unresolved
     */
    private static function changeAnswer(array $reasons, array $unresolved, bool $hasEvidence): Answer
    {
        if ($unresolved !== []) {
            $reasons[] = 'unresolved_files';
        }
        return QueryCoverage::search($reasons, $hasEvidence);
    }

    /** @param array<string, mixed> $search @return array<string, mixed> */
    private static function recovery(array $search, Answer $answer): array
    {
        return isset($search['recovery']) ? ['recovery' => [...$search['recovery'], 'remaining_reasons' => $answer->reasons]] : [];
    }

    /** Describe the observed impact or the cause of an unsupported answer. */
    private static function changeSummary(Answer $answer, int $files, int $direct, int $found): string
    {
        if ($answer->state === 'inconclusive') {
            return QueryCoverage::cause($answer);
        }
        return sprintf('Mapped %d changed file%s to %d direct and %s%d impacted component%s.', $files, $files === 1 ? '' : 's', $direct, $answer->state === 'partial' ? 'at least ' : '', $found, $found === 1 ? '' : 's');
    }

    /**
     * Keep traversal limits and counts separate from legacy cut reasons.
     * @param array<string, mixed> $bounds @return array<string, mixed>
     */
    private static function bounds(array $bounds): array
    {
        unset($bounds['truncation_reasons']);
        return $bounds;
    }

    /**
     * Group test components by file: nearest distance first, then path.
     *
     * @param array<string, int> $tests test node id => shortest distance
     * @return list<array{path: string, distance: int, via: list<string>}>
     */
    private function testFiles(array $tests): array
    {
        $ids = array_map('strval', array_keys($tests));
        $paths = $this->nodePaths($ids);
        $names = $this->displayNames($ids);
        $byPath = [];
        foreach ($tests as $id => $distance) {
            $path = $paths[$id] ?? null;
            if ($path === null) {
                continue;
            }
            $byPath[$path] ??= ['path' => $path, 'distance' => PHP_INT_MAX, 'via' => []];
            $byPath[$path]['distance'] = min($byPath[$path]['distance'], $distance);
            $byPath[$path]['via'][] = $names[$id] ?? '';
        }
        $testFiles = [];
        foreach ($byPath as $entry) {
            sort($entry['via'], SORT_STRING);
            $entry['via'] = array_values(array_unique($entry['via']));
            $testFiles[] = $entry;
        }
        usort($testFiles, static fn(array $a, array $b): int => ($a['distance'] <=> $b['distance']) ?: ($a['path'] <=> $b['path']));
        return $testFiles;
    }

    /**
     * Display names for a node set, one query per 500 ids.
     *
     * @param list<string> $nodeIds @return array<string, string>
     */
    private function displayNames(array $nodeIds): array
    {
        $names = [];
        foreach (ChunkedInQuery::rows($this->pdo, 'SELECT id, display_name FROM nodes WHERE id IN (%s)', $nodeIds) as $row) {
            $names[(string) $row['id']] = (string) $row['display_name'];
        }
        return $names;
    }

    /**
     * The changed files, Git context and directly changed components both impact tools start from.
     *
     * Validates the file arguments, asks Git for the working tree when told to,
     * and maps each file to the components it declares (at most
     * MAX_DIRECT_COMPONENTS, in path, name and id order). A cut list or change
     * set is named in `truncation_reasons`. Git has what is left of the
     * request's `$deadline` as its timeout, not the request's whole budget.
     *
     * @param list<string> $files
     * @return array{project: array<string, mixed>, files: list<string>, git: array<string, mixed>, direct_found: int, direct: list<array<string, mixed>>, unresolved: list<string>, truncation_reasons: list<string>}
     */
    private function changeSet(string $projectId, array $files, bool $workingTree, ?string $baseRef, int $deadline): array
    {
        $project = $this->project($projectId);
        // A lone base_ref (no working_tree, no files) gets the specific coupling
        // message rather than the generic mutual-exclusion error.
        if (!$workingTree && $baseRef !== null && $files === []) {
            throw new InvalidArgumentException('base_ref requires working_tree.');
        }
        if ($workingTree === ($files !== [])) {
            throw new InvalidArgumentException('Provide either files or working_tree, but not both.');
        }
        if (count($files) > self::MAX_FILES) {
            throw new InvalidArgumentException(sprintf('files must contain at most %d paths.', self::MAX_FILES));
        }
        $git = ['used' => false, 'base_ref' => $baseRef, 'renames' => [], 'truncated' => false];
        if ($workingTree) {
            if ($this->gitWorkingTree === null) {
                throw new InvalidArgumentException('Working-tree change discovery is unavailable.');
            }
            try {
                $gitMs = GitTimeout::remaining($deadline, $this->now());
                $changes = $this->gitWorkingTree->changes($project['root_realpath'], $baseRef, self::MAX_FILES, $gitMs);
            } catch (GitTimeout) {
                return ['project' => $project, 'files' => [], 'git' => $git, 'direct' => [], 'unresolved' => [], 'direct_found' => 0, 'truncation_reasons' => ['time_limit']];
            } catch (Throwable $error) {
                throw new InvalidArgumentException('Working-tree change discovery failed: ' . substr($error->getMessage(), 0, self::MAX_REASON_BYTES), previous: $error);
            }
            $files = $changes['paths'];
            $git = ['used' => true, 'base_ref' => $baseRef, 'renames' => $changes['renames'], 'truncated' => $changes['truncated']];
        } elseif ($baseRef !== null) {
            throw new InvalidArgumentException('base_ref requires working_tree.');
        }
        foreach ($files as $path) {
            RelativePath::assertValid($path, 'Changed file');
        }
        $files = array_values(array_unique($files));
        sort($files, SORT_STRING);
        $direct = [];
        if ($files !== []) {
            $placeholders = implode(',', array_fill(0, count($files), '?'));
            // Read file first and exclude external symbols and endpoints
            // merely referenced from this file.
            $statement = $this->pdo->prepare(
                'SELECT n.id, n.kind, n.canonical_name, n.display_name, n.confidence, f.relative_path, n.start_line, n.end_line ' .
                'FROM files f CROSS JOIN nodes n ON n.file_id = f.id WHERE f.project_id = ? AND f.relative_path IN (' . $placeholders . ') AND +n.project_id = f.project_id ' .
                'AND ' . SharedNodeKinds::ownedByFileSql('n.kind') . ' ' .
                sprintf('ORDER BY f.relative_path, n.canonical_name, n.id LIMIT %d', self::MAX_DIRECT_COMPONENTS + 1),
            );
            $statement->execute([$projectId, ...$files]);
            $direct = $statement->fetchAll();
        }
        $resolvedPaths = array_fill_keys(array_column($direct, 'relative_path'), true);
        $unresolved = array_values(array_filter($files, static fn(string $path): bool => !isset($resolvedPaths[$path])));
        $reasons = [];
        if ($git['truncated']) {
            $reasons[] = 'changed_file_limit';
        }
        $directFound = count($direct);
        [$direct, $cut] = Page::cut($direct, self::MAX_DIRECT_COMPONENTS);
        if ($cut) {
            $reasons[] = 'direct_component_limit';
        }

        return ['project' => $project, 'files' => $files, 'git' => $git, 'direct' => $direct, 'unresolved' => $unresolved, 'direct_found' => $directFound, 'truncation_reasons' => $reasons];
    }

    /**
     * Whether a dependant reached from one changed component beats the record
     * already kept for it from another.
     *
     * The nearer path wins, and at the same distance the surer one, which is
     * the rule impact_analysis applies within a single search. Keeping the
     * first record found at equal distance reported a dependant as `possible`
     * whenever the alphabetically first changed component reached it that way,
     * even when another changed component reached it for certain.
     *
     * @param array{distance: int, path_confidence: string} $candidate
     * @param array{distance: int, path_confidence: string} $kept
     */
    private static function nearerOrSurer(array $candidate, array $kept): bool
    {
        return $candidate['distance'] < $kept['distance']
            || ($candidate['distance'] === $kept['distance']
                && self::CONFIDENCE_RANK[$candidate['path_confidence']] > self::CONFIDENCE_RANK[$kept['path_confidence']]);
    }

    /**
     * Evidence paths for a node set, used to map files back to components.
     *
     * @param list<string> $nodeIds @return array<string, string>
     */
    private function nodePaths(array $nodeIds): array
    {
        return NodeQueries::paths($this->pdo, $nodeIds);
    }
}
