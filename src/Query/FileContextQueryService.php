<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use PDO;

/**
 * The `file_context` tool: {@see FileContextService} addressed by project id
 * and a path inside that project, with the declared policies whose source is
 * the file's boundary.
 *
 * A path is taken relative to the project root, or absolute under it; one that
 * leaves the root is refused rather than resolved to whichever project holds
 * it, so a project id never answers for a file outside its own tree.
 */
final readonly class FileContextQueryService extends AbstractArchitectureQueryService
{
    /** Share the authorized history index and request budget with test selection. */
    public function __construct(PDO $pdo, ?Closure $clock = null, private ?ChangeImpactQueryService $changes = null)
    {
        parent::__construct($pdo, $clock);
    }

    /** The context of `$path` in the project, or `status` not-found / unscanned with no file and no rules. */
    public function fileContext(string $projectId, string $path): ResultEnvelope
    {
        $project = $this->project($projectId);
        $root = rtrim((string) $project['root_realpath'], '/');
        $relative = ProjectRelativePath::of($root, $path);
        [$context, $tests, $boundaries, $ranked] = (new FileContextService($this->pdo, changes: $this->changes))->withCoverage($root . '/' . $relative);
        $file = $context['file'];
        // A link to another project's file resolves to that project: it is not this one's to answer.
        if ($context['status'] !== 'ok' && ProjectFile::exists($root, $relative)) {
            // A CI script, a workflow, a config file: part of the project, never
            // scanned. What git knows about it still answers "what changed here".
            return ResultFactory::analysis(
                $projectId,
                $project['active_scan_id'],
                sprintf('%s is a project file Knossos does not scan, so it has no components or dependents; its latest commits are listed. A note on it makes it a file component on the next scan.', $relative),
                $data = ['status' => 'not_scanned', 'path' => $relative, 'file' => null, 'commits' => (new FileContextService($this->pdo))->commits($root, $relative), 'policies' => []],
                answer: QueryCoverage::search(['not_scanned'], $data['commits'] !== []),
                presentation: QueryCoverage::lists($data),
            );
        }
        if ($context['status'] !== 'ok' || !is_array($file) || $context['project_id'] !== $projectId) {
            $status = $context['status'] === 'ok' ? 'not-found' : $context['status'];

            return ResultFactory::analysis(
                $projectId,
                $project['active_scan_id'],
                sprintf('%s is not in the graph: not a source file Knossos scans, or not scanned yet.', $relative),
                ['status' => $status, 'path' => $relative, 'file' => null, 'policies' => []],
                answer: Answer::inconclusive('unresolved_files'),
                presentation: QueryCoverage::lists(['policies' => []]),
            );
        }
        $boundary = $file['boundary'];
        // A policy names its boundary by id, name or a former name; resolved
        // here as the check resolves it, it is listed when it names the
        // boundary the file is labelled with.
        $references = $this->boundaryReferences($projectId);
        ['policies' => $declared, 'error' => $error] = FileViolationQuery::policies($root, null);
        $policies = $boundary === null ? [] : array_values(array_filter(
            $declared,
            static fn(array $policy): bool => is_string($policy['from_boundary'] ?? null) && $references->nameOf($policy['from_boundary']) === $boundary,
        ));

        $testAnswer = $tests->answer ?? throw new \LogicException();
        $warnings = TestRelevance::rankingWarnings($tests);
        if ($error !== null) {
            $warnings[] = sprintf('The project\'s knossos.json could not be read, so no declared rules are listed: %s', $error);
        }
        $policyAnswer = $error === null ? Answer::complete() : Answer::inconclusive('configuration_unavailable');
        $found = $tests->presentation['test_files']['found'] + $tests->presentation['test_files_via_wiring']['found'];
        return ResultFactory::analysis(
            $projectId,
            $project['active_scan_id'],
            sprintf('%s%s: %d dependent file%s, %d declared rule%s.', $relative, $boundary === null ? '' : ' (' . $boundary . ')', $file['dependents']['count'], $file['dependents']['count'] === 1 ? '' : 's', count($policies), count($policies) === 1 ? '' : 's')
            // A file nothing imports may be one a workflow or a manifest runs.
            . ($file['entered_by'] === [] ? '' : sprintf(' Run by %s.', implode(', ', $file['entered_by']))),
            ['status' => 'ok', 'path' => $relative, 'file' => $file, 'policies' => $policies, 'sections' => ['tests' => $testAnswer->jsonSerialize(), 'policies' => $policyAnswer->jsonSerialize()]],
            evidence: [],
            warnings: $warnings,
            truncated: $file['tests']['more'],
            answer: Answer::aggregate([Answer::complete(), $testAnswer, $policyAnswer]),
            ranked: $ranked,
            historyGeneration: $tests->historyGeneration,
            presentation: QueryCoverage::lists(['policies' => $policies]) + QueryCoverage::lists($file, prefix: 'file.')
                + QueryCoverage::lists($file['dependents'], ['top' => $file['dependents']['count'], 'boundaries' => $boundaries], 'file.dependents.')
                + QueryCoverage::lists($file['tests'], ['items' => $found], 'file.tests.'),
        );
    }
}
