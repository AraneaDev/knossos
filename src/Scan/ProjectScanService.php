<?php

declare(strict_types=1);

namespace Knossos\Scan;

use Knossos\Cancellation\CancellationToken;
use Knossos\Configuration\EnrichersFile;
use Knossos\Configuration\ProjectConfiguration;
use Knossos\Enrichment\EnrichmentPhase;
use Knossos\Git\DirtyPathResolver;
use Knossos\Git\GitHeadResolver;
use Knossos\Reconciliation\{LaunchHelpers, Milliseconds, NamedFiles};
use Knossos\Result\ResultEnvelope;
use Knossos\Scan\Conventions\FolderCompanionsBuilder;
use Knossos\Scan\Conventions\FolderFactsRefresher;
use Knossos\Store\ProjectRepository;
use Knossos\Store\SqliteConnection;
use Knossos\Store\SqliteGraphRepository;
use Knossos\TestFidelity\TestFidelityAnalysis;
use PDO;

/**
 * Runs a scan end to end: plan, discover, analyse, verify the snapshot the
 * workers read, reconcile, report.
 *
 * Persistent callers reuse workers across scans. One-shot callers release them
 * before building the graph. Nothing here loads or executes the
 * analysed project — the pipeline parses, and that is what makes scanning an
 * untrusted repository safe.
 */
final class ProjectScanService implements ProjectScanner
{
    /** How often one scan starts over because a file changed under it, before it gives up and says so. */
    private const MAX_RESTARTS = 2;

    private readonly ScanPlanner $planner;
    private readonly \Knossos\Roots\AllowedRoots $roots;
    private readonly LanguageWorkerPool $workerPool;
    private readonly LanguageScanRunner $languageRunner;
    private readonly ScanAnalysisPipeline $analysisPipeline;
    private readonly ScanSnapshotValidator $snapshotValidator;
    private readonly ScanResultFactory $resultFactory;
    private readonly EnrichmentPhase $enrichment;
    private readonly FolderFactsRefresher $folderFacts;
    private readonly ScanGraphWriter $graphWriter;

    /**
     * @param \Knossos\Roots\AllowedRoots|list<string> $allowedRoots
     * @param ?GitHeadResolver $gitHead injected only so a test can drive the
     *        commit capture without a subprocess; production builds its own.
     * @param ?DirtyPathResolver $dirtyPaths injected for the same reason.
     * @param ?EnrichersFile $enrichers the installation's enrichers file; null
     *        means the installation defines no enrichers.
     * @param ?ScanFailureLog $failures where a scan's failure is kept with its
     *        reason; null keeps none, as for an in-memory database.
     * @param ?FolderCompanionsBuilder $companions injected so a test can drive
     *        the companions' git run without a subprocess.
     * @param ?TestFidelityAnalysis $testFidelity the test-fidelity rules, injected
     *        so a test can run stand-in rules end to end; production runs its own.
     * @param ?MetricsWarmSpawner $warmer what starts the metrics warmer after a scan
     *        that publishes a snapshot; null starts none, as for a database that is
     *        no file or a test.
     * @param int $maxRestarts how often a scan starts over because a file changed
     *        under it; 0 stops at the first change.
     */
    public function __construct(
        private PDO $pdo,
        string $installationRoot,
        \Knossos\Roots\AllowedRoots|array $allowedRoots,
        ?GitHeadResolver $gitHead = null,
        ?DirtyPathResolver $dirtyPaths = null,
        ?EnrichersFile $enrichers = null,
        private ?ScanFailureLog $failures = null,
        ?FolderCompanionsBuilder $companions = null,
        ?TestFidelityAnalysis $testFidelity = null,
        private ?MetricsWarmSpawner $warmer = null,
        private ?HistorySpawner $history = null,
        private readonly int $maxRestarts = self::MAX_RESTARTS,
    ) {
        $this->roots = \Knossos\Roots\AllowedRoots::of($allowedRoots);
        $this->planner = new ScanPlanner($pdo, $allowedRoots, $gitHead, $dirtyPaths);
        $this->workerPool = new LanguageWorkerPool();
        $this->languageRunner = new LanguageScanRunner(
            LanguageDescriptor::installed($installationRoot),
            $this->workerPool,
            new ContributionCacheService(),
            installationRoot: $installationRoot,
            pdo: $pdo,
        );
        $this->analysisPipeline = $testFidelity === null ? new ScanAnalysisPipeline() : new ScanAnalysisPipeline($testFidelity);
        $this->snapshotValidator = new ScanSnapshotValidator();
        $this->resultFactory = new ScanResultFactory($installationRoot);
        $this->enrichment = new EnrichmentPhase($pdo, $enrichers);
        $this->folderFacts = new FolderFactsRefresher($pdo, $companions);
        $this->graphWriter = new ScanGraphWriter($pdo, $this->enrichment, $this->analysisPipeline);
    }

    /** Shut the worker pool down, including when a scan failed or was cancelled. */
    public function __destruct()
    {
        $this->workerPool->shutdown();
    }

    /** The id a project rooted at `$rootRealpath` has, known before its first scan registers it. */
    public static function projectIdOf(string $rootRealpath): string
    {
        return \Knossos\Store\StableId::project('root:' . $rootRealpath);
    }

    /**
     * Run a scan end to end and return its result envelope.
     *
     * A caller that already holds the project's write lease (a scanner that
     * reads the graph before the scan and must know nobody wrote in between)
     * passes it as the options' `lease`: the scan writes under it and leaves
     * releasing it to the caller. A lease for another project is not used.
     *
     * An explicit scan (`runEnrichers`) runs the project's external enrichers
     * and so always reconciles: their facts come from sources Knossos does
     * not hash, so an unchanged tree says nothing about them.
     */
    public function scan(string $root, ScanOptions $options = new ScanOptions()): ResultEnvelope
    {
        $startedAt = hrtime(true);
        try {
            return $this->run($root, $options, $startedAt);
        } catch (\Throwable $failure) {
            $this->failures?->recordThrowable($root, $options->startedBy, $failure, $startedAt);
            throw $failure;
        }
    }

    /** The scan itself, `$startedAt` being the clock reading the caller took when it began. */
    private function run(string $root, ScanOptions $options, int $startedAt): ResultEnvelope
    {
        $cancellation = $options->cancellation ?? new CancellationToken();
        $cancellation->throwIfCancelled();
        $options->progress?->stage('discover');
        $preparation = $this->prepare($root, $options);
        $cancellation->throwIfCancelled();
        $projectId = self::projectIdOf($preparation->discovery->rootRealpath);
        $existed = $this->projectExists($projectId);
        $published = false;
        $envelope = $this->withWriterLease($projectId, $options->lease, function (ProjectWriterLease $lease) use (&$preparation, $root, $options, $cancellation, $projectId, $startedAt, &$published): ResultEnvelope {
            $effectiveMode = 'full';
            // One repository for the whole scan, built per scan rather than held by
            // the service: a service lives across scans (a watcher, the MCP server),
            // and the repository caches every statement it prepares, including
            // pruning deletes whose SQL varies with the batch, so a held one would
            // keep them all for the life of the process.
            $repository = new SqliteGraphRepository($this->pdo, $options->progress === null ? null : $options->progress->tick(...));
            $attemptStartedAt = $startedAt;
            for ($restarts = 0;; ++$restarts) {
                try {
                    if ($restarts > 0) {
                        // Nothing of the last attempt was published, and what it
                        // read is not what is on disk now. By the path the lock
                        // was taken for: a link may lead elsewhere by now.
                        $cancellation->throwIfCancelled();
                        $attemptStartedAt = hrtime(true);
                        $lease->renew();
                        $options->progress?->stage('discover');
                        $preparation = $this->prepare($preparation->discovery->rootRealpath, $options);
                    }

                    return $this->attempt($preparation, $options, $cancellation, $projectId, $lease, $repository, $startedAt, $attemptStartedAt, $restarts, $effectiveMode, $published);
                } catch (\Throwable $error) {
                    if (!$error instanceof ScanSnapshotChangedException || $restarts >= $this->maxRestarts
                        || Milliseconds::since($startedAt) + Milliseconds::since($attemptStartedAt) > $options->restartWithinMs) {
                        ScanGraphWriter::recordFailedScan($repository, $projectId, $effectiveMode, $error);
                        throw $error;
                    }
                    $this->failures?->recordRestart($root, $options->startedBy, $error, $restarts + 1, $startedAt);
                }
            }
        });

        if ($published) {
            $this->warm($projectId, $preparation->configuration);
        }
        // A no-change scan can still see a new HEAD or a deeper shallow clone.
        if ($preparation->configuration->historyEnabled) {
            $this->history?->spawn($projectId, $preparation->discovery->rootRealpath, $this->roots);
        }
        $options->progress?->stage('done');

        return $existed ? $envelope : $this->orphanHint($envelope, $preparation->discovery->rootRealpath);
    }

    /** Discover the files and decide how to scan them. */
    private function prepare(string $root, ScanOptions $options): ScanPreparation
    {
        return $this->planner->prepare(
            $root,
            $options->maxFiles,
            $options->maxFileBytes,
            $options->explicitBoundaries,
            $options->mode,
            $options->snapshotRetention,
            $options->workerTimeoutMs,
            $options->workerMemoryMb,
            $options->languageConcurrency,
        );
    }

    /**
     * One go at the scan, from planning to publishing. A changed file ends it
     * with nothing published, and {@see self::run()} decides whether there is
     * another. `$effectiveMode` and `$published` tell the caller how far it came.
     */
    private function attempt(
        ScanPreparation $preparation,
        ScanOptions $options,
        CancellationToken $cancellation,
        string $projectId,
        ProjectWriterLease $lease,
        SqliteGraphRepository $repository,
        int $startedAt,
        int $attemptStartedAt,
        int $restarts,
        string &$effectiveMode,
        bool &$published,
    ): ResultEnvelope {
        $clock = new StageClock();
        $clock->record('configuration', $preparation->configurationMilliseconds);
        $clock->record('discovery', $preparation->discoveryMilliseconds);
        $options->progress?->stage('discover', done: count($preparation->discovery->files));
        $planningStarted = hrtime(true);
        $options->progress?->stage('plan');
        $plan = $this->planner->finalize($preparation);
        $effectiveMode = $plan->effectiveMode;
        $this->workerPool->prepare($preparation->executionPolicy);
        $clock->record('planning', $preparation->planningMilliseconds + Milliseconds::since($planningStarted));

        // The stage's wall time: the languages' own timings overlap when they run at once.
        $language = $clock->time('languages', function () use ($plan, $cancellation, $options): LanguageScanResult {
            if ($options->releaseWorkers) {
                $this->workerPool->beginOneShot($cancellation);
            }
            try {
                return $this->languageRunner->run($plan, $cancellation, $options->progress);
            } finally {
                if ($options->releaseWorkers) {
                    $this->workerPool->shutdown();
                }
            }
        });
        $options->progress?->stage('reconcile');
        $clock->recordAll($language->stageMilliseconds);
        // Cancellation wins over fidelity reporting: an abandoned scan
        // must surface ScanCancelledException, not a worker degradation.
        $cancellation->throwIfCancelled();
        (new DegradedRescanGuard($this->pdo))->check($plan, $language, $projectId);
        // The workers read every file themselves, so their facts descend
        // from bytes this process never hashed. Discovery's own files are
        // checked before analysis; undiscovered worker inputs are checked at
        // the final write boundary below, after reconciliation preparation.
        $clock->time('snapshot_validation', fn() => $this->snapshotValidator->validateDiscovery($preparation->discovery));
        // Only now: an attempt that ends above starts over, and may well end with every language.
        $this->recordKilledWorkers($language, $preparation->discovery->rootRealpath, $options, $startedAt);
        $analysis = $clock->time('analysis', fn(): ScanAnalysis => $this->analysisPipeline->analyze($plan, $language->contributions));
        $cancellation->throwIfCancelled();

        $reconciliationStarted = hrtime(true);
        $projectConfig = $this->projectConfig($preparation);
        $namedFiles = new NamedFiles($this->pdo);
        // One for the file components and the graph assembly: its method index is built once.
        $launchHelpers = new LaunchHelpers($language->contributions);
        $named = $namedFiles->contribution($projectId, $preparation->discovery, $preparation->configuration->ignores, $language->contributions, $launchHelpers);
        // Enough to hash the scanner set; the enrichers themselves wait until the fast path is ruled out.
        $this->enrichment->prepare($preparation->configuration);
        // A note added or removed changes the file components with nothing changed on disk.
        $sameNamedFiles = array_map(static fn($node): string => $node->canonicalName, $named->nodes) === $namedFiles->current($projectId);
        $fastPath = $sameNamedFiles && !($options->runEnrichers && $preparation->configuration->enrichers !== [])
            ? $this->graphWriter->tryNoChangeFastPath($plan, $language, $preparation, $projectConfig, $options->name, $options->explicitBoundaries, $repository, $lease)
            : null;
        $companionHead = $preparation->configuration->historyEnabled ? $preparation->gitHead : null;
        if ($fastPath !== null) {
            $clock->record('reconciliation', Milliseconds::since($reconciliationStarted));
            // Nothing changed on disk, but the facts may never have been built and the commit may have moved.
            $this->folderFacts->refreshUnchanged($projectId, $preparation->discovery->rootRealpath, $companionHead, $clock);

            return $this->resultFactory->create($plan, $language, $fastPath, $startedAt, $clock->stages(), 'no_change', $analysis->warnings, $restarts);
        }
        $result = $this->graphWriter->reconcileFull($preparation, $plan, $language, $this->analysisPipeline->withNamedFiles($analysis, $plan, $named), $projectConfig, $named, $launchHelpers, $options, $cancellation, $lease, $repository, $clock);
        $clock->record('reconciliation', Milliseconds::since($reconciliationStarted));
        // Between two stretches nothing polls in: the commit statement and the folder facts' git run.
        $options->progress?->tick();
        $this->folderFacts->refresh($projectId, $preparation->discovery->rootRealpath, $companionHead, $clock);
        $clock->time('planner_stats', fn() => $this->refreshPlannerStatistics());
        // What rebuilding this graph cost, end to end, recorded here
        // because this is the only place that knows it: reconciliation
        // completes the scan row but sees neither discovery nor analysis.
        // RefreshPolicy reads it to decide whether repeating the work fits
        // inside a query the caller is already waiting on, so an attempt a
        // changed file ended is no part of it.
        $repository->recordScanDuration(
            $result->projectId,
            $result->scanId,
            (int) round(Milliseconds::since($attemptStartedAt)),
        );
        $published = true;

        return $this->resultFactory->create($plan, $language, $result, $startedAt, $clock->stages(), analysisWarnings: $analysis->warnings, restarts: $restarts);
    }

    /**
     * Refreshes the planner statistics after a scan rewrote the graph. The scan
     * has succeeded by now, so a failure (a locked database, say) must not fail it.
     */
    private function refreshPlannerStatistics(): void
    {
        try {
            SqliteConnection::refreshPlannerStatistics($this->pdo);
        } catch (\Throwable) {
            // The next scan that rewrites the graph tries again.
        }
    }

    /**
     * Starts the metrics warmer for the snapshot this scan published, unless
     * warming is off ({@see MetricsWarmSpawner::disabled()}). The scan has
     * succeeded by now, so nothing here may fail it.
     */
    private function warm(string $projectId, ProjectConfiguration $configuration): void
    {
        if ($this->warmer === null || MetricsWarmSpawner::disabled($configuration)) {
            return;
        }
        try {
            $this->warmer->spawn($projectId);
        } catch (\Throwable) {
            // The figures are computed by the next read that needs them instead.
        }
    }

    /**
     * Keep a line for each worker an outside signal ended in a scan that went on without it.
     *
     * The scan still succeeds, with that language missing from the graph, so no
     * exception reaches {@see self::scan()} to explain the gap afterwards.
     */
    private function recordKilledWorkers(LanguageScanResult $language, string $root, ScanOptions $options, int $startedAt): void
    {
        foreach ($language->workerDiagnostics as $diagnostic) {
            if (isset($diagnostic['terminating_signal'])) {
                $this->recordFailure($root, $options, ScanFailureClass::KILLED, $diagnostic['message'], $diagnostic['terminating_signal'], $startedAt);
            }
        }
    }

    /** Append one failure to the log, if there is one; recording never throws. */
    private function recordFailure(string $root, ScanOptions $options, string $class, string $message, ?int $signal, int $startedAt): void
    {
        $this->failures?->record([
            'root' => $root,
            'started_by' => $options->startedBy,
            'class' => $class,
            'message' => $message,
            'elapsed_ms' => (int) round(Milliseconds::since($startedAt)),
            'signal' => $signal,
        ]);
    }

    /**
     * Runs `$work` under the project's write lease: `$lease` when it is the
     * caller's for this project, otherwise one taken here and released once
     * `$work` is done, however it ends.
     *
     * @param \Closure(ProjectWriterLease): ResultEnvelope $work
     */
    private function withWriterLease(string $projectId, ?ProjectWriterLease $lease, \Closure $work): ResultEnvelope
    {
        $held = $lease !== null && $lease->projectId() === $projectId;
        if ($lease === null || !$held) {
            $lease = (new ProjectWriterLock($this->pdo))->acquire($projectId);
        }
        try {
            return $work($lease);
        } finally {
            if (!$held && $lease->release() === 0) {
                error_log(sprintf('Knossos: writer lease for project %s released zero rows (already expired or stolen).', $projectId));
            }
        }
    }

    /**
     * `$envelope` with a warning about an older project this new one replaces,
     * if there is one. Only the scan that created the project looks, and after
     * the scan is committed and its lease released: a hint that cannot be
     * worked out is no reason to report a good scan as failed.
     */
    private function orphanHint(ResultEnvelope $envelope, string $rootRealpath): ResultEnvelope
    {
        try {
            $hint = (new OrphanedProjectHint($this->pdo))->warning($envelope->projectId, $rootRealpath);
        } catch (\Throwable) {
            $hint = null;
        }

        return $hint === null ? $envelope : $envelope->withWarnings([$hint]);
    }

    /** Whether a project row exists yet, read before the scan registers one. */
    private function projectExists(string $projectId): bool
    {
        return (new ProjectRepository($this->pdo))->exists($projectId);
    }

    /**
     * The project's stored configuration, needed to honour snapshot retention on completion.
     *
     * The ignores are recorded because the staleness probe has to exclude what
     * this scan excluded, and the scan is the only thing that knows what that
     * was: knossos.json can be edited or deleted after the fact, and a probe
     * rebuilding the set from the file it finds later would be describing a
     * different walk. Stored, a probe counting an ignored path as drift is
     * impossible rather than merely unlikely.
     *
     * @return array<string, mixed>
     */
    private function projectConfig(ScanPreparation $preparation): array
    {
        return [
            'input_hash' => $preparation->discovery->inputHash,
            'configuration_hash' => $preparation->discovery->configurationHash,
            'ignores' => $preparation->configuration->ignores,
            'snapshot_retention' => $preparation->snapshotRetention,
            'dead_code_suppressions' => $preparation->configuration->deadCodeSuppressions,
            'diagnostic_suppressions' => $preparation->configuration->diagnosticSuppressions,
        ];
    }
}
