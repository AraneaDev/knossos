<?php

declare(strict_types=1);

namespace Knossos\Scan;

use Knossos\Cancellation\CancellationToken;
use Knossos\Cancellation\ScanCancelledException;
use Knossos\Enrichment\EnrichmentPhase;
use Knossos\Reconciliation\{FullScanRequest, GraphReconciler, LaunchHelpers, ReconciliationResult, ScannerSetHash};
use Knossos\Scanner\Protocol\ScanContribution;
use Knossos\Store\ProjectRepository;
use Knossos\Store\ScanBusyException;
use Knossos\Store\SqliteGraphRepository;
use Knossos\Store\StableId;
use PDO;

/**
 * Writes one {@see ProjectScanService} scan's graph under the project's write
 * lease: the no-change fast path, which re-verifies the stored graph without
 * rebuilding it, or a full reconcile of every contribution; and, when the scan
 * fails, the failed scan's row.
 *
 * Every write first renews the lease, so a scan that lost it to another writer
 * writes nothing.
 */
final readonly class ScanGraphWriter
{
    public function __construct(
        private PDO $pdo,
        private EnrichmentPhase $enrichment,
        private ScanAnalysisPipeline $analysisPipeline,
    ) {}

    /**
     * Rebuilds the graph from this scan's contributions, the enrichers' among
     * them, and records each reconciliation phase on `$clock`.
     *
     * @param array<string, mixed> $projectConfig
     */
    public function reconcileFull(
        ScanPreparation $preparation,
        ScanPlan $plan,
        LanguageScanResult $language,
        ScanAnalysis $analysis,
        array $projectConfig,
        ScanContribution $named,
        LaunchHelpers $launchHelpers,
        ScanOptions $options,
        CancellationToken $cancellation,
        ProjectWriterLease $lease,
        SqliteGraphRepository $repository,
        StageClock $clock,
    ): ReconciliationResult {
        $projectId = $plan->projectId;
        $scanId = StableId::scan($projectId, bin2hex(random_bytes(16)));
        $discovered = array_fill_keys(array_map(static fn($file): string => $file->relativePath, $preparation->discovery->files), true);
        $enriched = $this->enrichment->contributions($preparation->configuration, $projectId, $scanId, $preparation->discovery->rootRealpath, $language->contributions, $discovered, $options->runEnrichers, $cancellation);
        if ($enriched !== []) {
            // Enrichers can take minutes; a scan cancelled meanwhile stops here, before the write.
            $cancellation->throwIfCancelled();
        }
        // Refresh the lease immediately before the exclusive reconcile write.
        self::renewLease($lease, $projectId);
        $result = (new GraphReconciler($repository, $options->progress === null ? null : $options->progress->tick(...)))->reconcile(
            self::fullScanRequest($preparation, $plan, $language, $analysis, $projectConfig, $options->name, [...$language->contributions, $named, ...$enriched], $this->enrichment->active(), $scanId, $launchHelpers->extendedWith($enriched)),
            self::undiscoveredVerifier($preparation, $language, $plan, $options->progress),
        );
        $clock->recordAll($result->phaseMilliseconds, 'reconciliation.');

        return $result;
    }

    /**
     * Renews the write lease before a write. A legitimately long scan can
     * outlive the lease window; if another scanner expired-and-stole it in the
     * meantime, renew() reports zero matched rows and the scan must not write:
     * two "exclusive" writers would corrupt the graph.
     *
     * @throws ScanBusyException when another writer holds the lease now
     */
    private static function renewLease(ProjectWriterLease $lease, string $projectId): void
    {
        if (!$lease->renew()) {
            throw new ScanBusyException(sprintf('The writer lease for project %s was lost during the scan; another writer took over.', $projectId));
        }
    }

    /**
     * What this scan's requests read, and then what every kept entry read,
     * reused ones included: a reused file sent no request, so a dependency of
     * it edited since planning shows up only here. Checked at the final write
     * boundary, which is where the commit begins.
     *
     * @return \Closure(): void
     */
    private static function undiscoveredVerifier(ScanPreparation $preparation, LanguageScanResult $language, ScanPlan $plan, ?ScanProgress $progress = null): \Closure
    {
        return static function () use ($preparation, $language, $plan, $progress): void {
            $verifier = new UndiscoveredInputVerifier();
            $root = $preparation->discovery->rootRealpath;
            $verifier->verify($root, $language->undiscoveredInputs, $preparation->maxFileBytes);
            $verifier->verify($root, self::entryReads($language, $plan, $preparation->discovery->hashedPaths()), $preparation->maxFileBytes);
            $progress?->stage('commit');
        };
    }

    /**
     * What reconciliation is asked to write for this scan.
     *
     * @param array<string, mixed> $projectConfig
     * @param list<ScanContribution> $contributions every language's, then the file components (NamedFiles), then the enrichers'
     * @param list<\Knossos\Configuration\EnricherDefinition> $enrichers the active enrichers, for the scanner-set hash
     * @param LaunchHelpers $launchHelpers the scan's, extended by the enrichers' contributions when they change what it reads
     */
    private static function fullScanRequest(
        ScanPreparation $preparation,
        ScanPlan $plan,
        LanguageScanResult $language,
        ScanAnalysis $analysis,
        array $projectConfig,
        ?string $name,
        array $contributions,
        array $enrichers,
        string $scanId,
        LaunchHelpers $launchHelpers,
    ): FullScanRequest {
        return new FullScanRequest(
            'root:' . $preparation->discovery->rootRealpath,
            $name ?? basename($preparation->discovery->rootRealpath),
            $preparation->discovery,
            $language->manifests,
            $contributions,
            $projectConfig,
            $analysis->classifications,
            $analysis->boundaries,
            $plan->effectiveMode,
            $language->cacheEntries,
            $language->workerDiagnostics,
            // Captured before discovery walked the tree, so the commit the
            // scan records is one its own bytes cannot predate.
            $preparation->gitHead,
            $preparation->dirtyPaths,
            self::workerInputs($language, $plan, $preparation->discovery->hashedPaths()),
            $language->readGroups,
            $enrichers,
            $scanId,
            $analysis->testFindings,
            $analysis->testFidelityRules,
            $launchHelpers,
        );
    }

    /**
     * Persist the terminal attempt so it is observable and reapable by
     * stale-scan cleanup. Best-effort: never let bookkeeping mask the
     * original failure, and never record for a project that reconcile
     * never created (recordFailedScan no-ops when the project is absent).
     */
    public static function recordFailedScan(SqliteGraphRepository $repository, string $projectId, string $effectiveMode, \Throwable $error): void
    {
        $status = $error instanceof ScanCancelledException ? 'cancelled' : 'failed';
        try {
            $repository->recordFailedScan(
                StableId::scan($projectId, bin2hex(random_bytes(16))),
                $projectId,
                $effectiveMode,
                $status,
            );
        } catch (\Throwable) {
            // Ignore: the original failure is what matters.
        }
    }

    /**
     * Every file a kept contribution read that discovery did not hash, with
     * the hash it was read at, recorded on the scan for drift checks.
     *
     * Derived from the cache entries rather than from this scan's requests: a
     * contribution reused from the cache still depends on what it read when it
     * was built, and a scan that sent no request for it must record that too.
     * A probed miss is left out; it names no bytes to compare.
     *
     * @param array<string, object> $discovered every path discovery hashed
     * @return array<string, string>
     */
    private static function workerInputs(LanguageScanResult $language, ScanPlan $plan, array $discovered): array
    {
        $inputs = array_filter(self::entryReads($language, $plan, $discovered), static fn(?string $hash): bool => $hash !== null);
        ksort($inputs, SORT_STRING);

        return $inputs;
    }

    /**
     * Every file a kept contribution read that discovery did not hash, with
     * the hash it was read at, or null for a probed miss.
     *
     * @param array<string, object> $discovered every path discovery hashed
     * @return array<string, ?string>
     */
    private static function entryReads(LanguageScanResult $language, ScanPlan $plan, array $discovered): array
    {
        $groups = $language->readGroups + ($plan->cachedReads->groupReads ?? []);
        $reads = [];
        foreach ($language->cacheEntries as $entry) {
            foreach ([$entry->reads, $entry->readGroup === null ? [] : ($groups[$entry->readGroup] ?? [])] as $entryReads) {
                foreach ($entryReads as $path => $hash) {
                    if (!isset($discovered[(string) $path])) {
                        $reads[(string) $path] = $hash;
                    }
                }
            }
        }

        return $reads;
    }

    /**
     * When an incremental scan discovered zero added/changed/deleted files and
     * neither the scanner set nor the persisted configuration moved, the
     * stored graph is already the correct result: skip teardown/rebuild and
     * snapshot archiving entirely. No graph row is rewritten and no scan row is
     * created; only the stored file mtimes and the active scan's finished_at are
     * refreshed, so the staleness probe agrees with reality. That refresh is a
     * write like any other, so it too happens only under a renewed lease.
     *
     * @param array<string, mixed> $projectConfig
     * @param list<array<string, mixed>>|null $explicitBoundaries boundaries given with the call; null when none were
     * @throws ScanBusyException when another writer took the lease meanwhile
     */
    public function tryNoChangeFastPath(ScanPlan $plan, LanguageScanResult $language, ScanPreparation $preparation, array $projectConfig, ?string $name, ?array $explicitBoundaries, SqliteGraphRepository $repository, ProjectWriterLease $lease): ?ReconciliationResult
    {
        // A degraded language contributes nothing to added/changed, so those tallies
        // cannot see it, and the scanner-set hash only differs when the failed
        // language was in the previously active scan. Without this guard the first
        // scan to discover a language whose worker is missing would take the fast
        // path and never reconcile, so the error diagnostic this scan produced would
        // never reach the graph. A degraded scan is by definition not a no-change one.
        if ($plan->effectiveMode !== 'incremental' || $language->added !== 0 || $language->changed !== 0 || $plan->deletedFiles !== 0 || $language->workerDiagnostics !== []) {
            return null;
        }
        // Boundaries given with the call (even an empty list, which clears the
        // configured ones) are not part of $projectConfig, so the stored state cannot
        // vouch for them. Boundaries declared in knossos.json are: that file feeds
        // configuration_hash, so editing it fails the config comparison below.
        if ($explicitBoundaries !== null) {
            return null;
        }
        $row = (new ProjectRepository($this->pdo))->withActiveScan($plan->projectId);
        if ($row === null) {
            return null;
        }
        if ($name !== null && $name !== (string) $row['name']) {
            return null;
        }
        $stored = ProjectRepository::decodedConfig($row['config_json']);
        if ($stored === null) {
            return null;
        }
        ksort($stored, SORT_STRING);
        ksort($projectConfig, SORT_STRING);
        if ($stored !== $projectConfig) {
            return null;
        }
        if ($row['scanner_set_hash'] !== ScannerSetHash::of($language->manifests, $this->enrichment->active(), $this->analysisPipeline->testFidelityRuleIds())) {
            return null;
        }
        self::undiscoveredVerifier($preparation, $language, $plan)();
        self::renewLease($lease, $plan->projectId);
        $this->recordVerifiedGraph($repository, $plan->projectId, (string) $row['active_scan_id'], $preparation->discovery->files);
        return $this->currentGraphCounts($plan->projectId, (string) $row['active_scan_id']);
    }

    /**
     * Record that this scan re-verified the stored graph without rebuilding it:
     * refresh stored mtimes for files whose content was unchanged, and restamp
     * the active scan's completion.
     *
     * Both halves exist for StalenessProbe, which compares stored file mtimes
     * against the tree AND the directories holding tracked files against the
     * active scan's finished_at. Refreshing mtimes alone left that second
     * comparison anchored to a timestamp the fast path never advanced, so any
     * directory-mtime bump discovery cannot see -- a `__pycache__` appearing, a
     * build artefact, an editor swap file written and removed -- marked the
     * project stale permanently: every rescan took this path, changed nothing
     * the probe reads, and left the same verdict behind.
     *
     * One transaction, so a crash cannot leave refreshed mtimes measured against
     * a completion that was never restated, or the reverse.
     *
     * @param list<\Knossos\Discovery\DiscoveredFile> $files
     */
    private function recordVerifiedGraph(SqliteGraphRepository $repository, string $projectId, string $activeScanId, array $files): void
    {
        $repository->transaction(function () use ($repository, $projectId, $activeScanId, $files): void {
            // Positional params: the mtime value is used twice (SET and guard).
            $update = $this->pdo->prepare(
                'UPDATE files SET mtime = ? WHERE project_id = ? AND relative_path = ? AND mtime <> ?',
            );
            foreach ($files as $file) {
                $update->execute([$file->mtime, $projectId, $file->relativePath, $file->mtime]);
            }
            $repository->refreshScanCompletion($projectId, $activeScanId);
        });
    }

    /** Node and edge counts before reconciliation, for the scan report's delta. */
    private function currentGraphCounts(string $projectId, string $activeScanId): ReconciliationResult
    {
        $count = function (string $sql) use ($projectId): int {
            $statement = $this->pdo->prepare($sql);
            $statement->execute(['project' => $projectId]);
            return (int) $statement->fetchColumn();
        };
        return new ReconciliationResult(
            $projectId,
            $activeScanId,
            $count('SELECT COUNT(*) FROM files WHERE project_id = :project'),
            $count('SELECT COUNT(*) FROM nodes WHERE project_id = :project'),
            $count('SELECT COUNT(*) FROM edges WHERE project_id = :project'),
            $count('SELECT COUNT(*) FROM diagnostics WHERE project_id = :project'),
            $count("SELECT COUNT(*) FROM nodes WHERE project_id = :project AND kind LIKE 'external!_%' ESCAPE '!'"),
        );
    }
}
