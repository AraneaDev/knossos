<?php

declare(strict_types=1);

namespace Knossos\Scan;

use Knossos\Reconciliation\{Milliseconds, ReconciliationResult};
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;

/**
 * Builds the envelope a scan returns.
 *
 * Reports counts, timings, per-scanner metadata, and diagnostics together, so a
 * caller can tell a complete scan from one where a worker degraded.
 */
final readonly class ScanResultFactory
{
    /** @param string $installationRoot where the workers live, so a stale worker binary can be reported; empty reports none */
    public function __construct(private string $installationRoot = '') {}

    /**
     * Build the scan's result envelope from its counts, timings, and diagnostics.
     *
     * @param array<string, float> $stageMilliseconds
     * @param list<string> $analysisWarnings what role rules could not resolve; shown after the worker diagnostics
     */
    public function create(
        ScanPlan $plan,
        LanguageScanResult $language,
        ReconciliationResult $result,
        int $startedAt,
        array $stageMilliseconds,
        ?string $fastPath = null,
        array $analysisWarnings = [],
        int $restarts = 0,
    ): ResultEnvelope {
        $warnings = array_map(
            static fn($diagnostic): string => sprintf('%s: %s', $diagnostic->code, $diagnostic->message),
            $plan->preparation->discovery->diagnostics,
        );
        foreach ($language->workerDiagnostics as $diagnostic) {
            $warnings[] = sprintf('%s: %s', $diagnostic['code'], $diagnostic['message']);
        }
        array_push($warnings, ...$analysisWarnings);
        $idleHints = array_values(array_diff($plan->preparation->configuration->frameworks, array_keys(ScanPlanner::EFFECTIVE_HINTS)));
        if ($idleHints !== []) {
            $warnings[] = sprintf('FRAMEWORK_HINT_NO_EFFECT: Framework hints have no effect yet: %s. Knossos detects those frameworks from imports and manifests.', implode(', ', $idleHints));
        }
        $leftOut = self::leftOutSentence($language);
        if ($leftOut !== '') {
            $warnings[] = sprintf("SCANNER_FILES_LEFT_OUT: %s Each file's diagnostic names the limit.", $leftOut);
        }
        array_push($warnings, ...StaleWorkerBinaries::warnings($this->installationRoot, $language->manifests));
        $treeFailure = $plan->preparation->dirtyPathsFailure;
        if ($treeFailure !== null) {
            $warnings[] = sprintf(
                'GIT_HEAD_TREE_UNAVAILABLE: Git could not list the tree of the scanned commit (%s). The graph itself is complete, '
                . 'but the freshness check cannot answer from git for this snapshot: it walks the project instead, and reports unverified where the walk is over its own limit.',
                $treeFailure,
            );
        }
        $degraded = array_values(array_unique(array_column($language->workerDiagnostics, 'owner')));
        $data = [
            'files' => $result->files,
            'nodes' => $result->nodes,
            'edges' => $result->edges,
            'diagnostics' => $result->diagnostics,
            'unresolved_nodes' => $result->unresolvedNodes,
            'mode' => $plan->effectiveMode,
            'parsed_files' => $language->parsed,
            'unchanged_files' => $language->unchanged,
            'added_files' => $language->added,
            'changed_files' => $language->changed,
            'deleted_files' => $plan->deletedFiles,
            // Files whose own answer outgrew a size limit: in the graph with a
            // diagnostic and no facts, and reused as such while unchanged.
            'left_out_files' => $language->leftOut,
            'scanner_metadata' => $language->scannerMetadata,
            'degraded_languages' => $degraded,
            // Batch bounds are reported per language rather than as one pair of
            // numbers: they differ per language, and the source-byte budget can
            // differ per scan once a worker's output cap forces it down.
            'worker_execution' => $plan->preparation->executionPolicy->metadata() + ['scan_batches' => $language->batchBudgets],
            'configuration' => [
                'source' => $plan->preparation->configuration->path,
                'precedence' => 'explicit override > project configuration > built-in default',
                'framework_hints' => $plan->preparation->configuration->frameworks,
                'policies' => count($plan->preparation->configuration->policies),
                'quality_budgets' => $plan->preparation->configuration->qualityBudgets,
            ],
            'metrics' => [
                'elapsed_ms' => Milliseconds::since($startedAt),
                'peak_memory_bytes' => memory_get_peak_usage(true),
                'discovered_files' => count($plan->preparation->discovery->files),
                'parsed_files' => $language->parsed,
                'replayed_files' => $language->unchanged,
                'stages_ms' => $stageMilliseconds,
            ],
        ];
        if ($fastPath !== null) {
            $data['fast_path'] = $fastPath;
        }
        // Only when a file changed under the scan and it started over.
        if ($restarts > 0) {
            $data['restarts'] = $restarts;
        }
        // Only when one happened: a worker an outside signal ended, by owner, so a caller can say why a language is missing.
        $signals = array_column(array_filter($language->workerDiagnostics, static fn(array $diagnostic): bool => isset($diagnostic['terminating_signal'])), 'terminating_signal', 'owner');
        if ($signals !== []) {
            $data['worker_signals'] = $signals;
        }
        // Only when a language was dropped: the plain reason for each, by owner, which the pane shows as the scan's failure.
        $reasons = array_column(array_map(static fn(array $diagnostic): array => ['owner' => $diagnostic['owner'], 'reason' => DegradedReason::of($diagnostic)], $language->workerDiagnostics), 'reason', 'owner');
        if ($reasons !== []) {
            $data['degraded_reasons'] = $reasons;
        }
        return ResultFactory::operation(
            $result->projectId,
            $result->scanId,
            self::summaryLine($result, $degraded, $leftOut),
            $data,
            [],
            $warnings,
        );
    }

    /**
     * The one line every caller sees, and the only place a partial graph can say so.
     *
     * A worker that dies mid-scan degrades its language: the scan still
     * commits, still reports `fresh`, and still counts its nodes, so a graph
     * missing an entire language is indistinguishable at a glance from a
     * complete one — a Vue/TypeScript frontend simply was not there, and only
     * the `degraded_languages` field said so. A caller reading the summary and
     * moving on would answer architecture questions from half a codebase. The
     * detail stays in the field; the fact that it happened belongs here.
     *
     * Files left out of the graph are named here for the same reason: each
     * is in the graph with no facts, which a count alone does not show.
     *
     * @param list<string> $degraded
     */
    private static function summaryLine(ReconciliationResult $result, array $degraded, string $leftOut): string
    {
        $line = sprintf(
            'Scanned %d files into %d nodes and %d relationships.',
            $result->files,
            $result->nodes,
            $result->edges,
        );
        if ($leftOut !== '') {
            $line .= ' ' . $leftOut;
        }
        if ($degraded === []) {
            return $line;
        }

        return $line . sprintf(
            ' PARTIAL GRAPH: %s failed, so nothing it scans is represented. Re-run before trusting this graph.',
            implode(', ', $degraded),
        );
    }

    /** How many files were left out of the graph, and which, as one sentence; empty when none were. */
    private static function leftOutSentence(LanguageScanResult $language): string
    {
        if ($language->leftOut === 0) {
            return '';
        }
        $shown = array_slice($language->leftOutPaths, 0, 3);
        $more = $language->leftOut - count($shown);

        return sprintf(
            '%s left out of the graph because %s own answer outgrew a size limit%s%s.',
            $language->leftOut === 1 ? '1 file was' : $language->leftOut . ' files were',
            $language->leftOut === 1 ? 'its' : 'their',
            $shown === [] ? '' : ': ' . implode(', ', $shown),
            $more > 0 ? sprintf(' and %d more', $more) : '',
        );
    }
}
