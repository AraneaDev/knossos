<?php

declare(strict_types=1);

namespace Knossos\Scan;

use Knossos\Cancellation\CancellationToken;
use Knossos\Cancellation\ScanCancelledException;
use Knossos\Discovery\SourceClassifier;
use Knossos\Filesystem\AnalysisHash;
use Knossos\Reconciliation\Milliseconds;
use Knossos\Scanner\Protocol\ScanContribution;
use Knossos\Scanner\Protocol\ScannerManifest;
use Knossos\Scanner\Worker\ProcessScannerClient;
use Knossos\Scanner\Worker\WorkerErrorCode;
use Knossos\Scanner\Worker\WorkerException;
use PDO;
use Throwable;

/**
 * Runs each language's worker over the files it claims.
 *
 * A worker that fails or times out degrades to a diagnostic rather than failing
 * the scan: a PHP graph is still worth having when the TypeScript worker died,
 * and the caller is told the answer is partial.
 */
final readonly class LanguageScanRunner
{
    /** @param list<LanguageDescriptor> $descriptors */
    public function __construct(
        private array $descriptors,
        private LanguageWorkerPool $pool,
        private ContributionCacheService $cache,
        // Test-only: overrides ScanBatchQueue::requestCap() for every
        // language. The cap is provably unreachable within the 2n - b tree
        // bound, so only a lower one set here can exercise it. Production
        // never passes it.
        private ?int $maxRequestsPerLanguage = null,
        // Where the workers' own files live, which is what their cache key
        // follows. Empty only where no descriptor names any.
        private string $installationRoot = '',
        // Where the payloads of reused cache rows are read from. Null only in
        // tests whose plans carry the payloads in the rows themselves.
        private ?PDO $pdo = null,
    ) {}

    /** Run each language's worker over the files it claims, degrading a failure to a diagnostic. */
    public function run(ScanPlan $plan, CancellationToken $cancellation, ?ScanProgress $progress = null): LanguageScanResult
    {
        $workerDiagnostics = $batchBudgets = $outcomes = [];
        foreach ($this->descriptors as $descriptor) {
            $outcome = $this->attempt($descriptor, $plan, $cancellation, $workerDiagnostics, $batchBudgets, progress: $progress);
            if ($outcome !== null) {
                $outcomes[$descriptor->key] = $outcome;
            }
        }
        $outcomes = $this->afterEnvironmentChanges($plan, $cancellation, $outcomes, $workerDiagnostics, $batchBudgets, $progress);

        $manifests = $contributions = $cacheEntries = [];
        $parsed = $unchanged = $added = $changed = 0;
        $leftOutPaths = [];
        $scannerMetadata = $stages = $readGroups = [];
        // One for the whole scan: the same file read with different results
        // by two languages fails the scan just as two requests of one do.
        $undiscoveredInputs = new UndiscoveredInputs();
        foreach ($this->descriptors as $descriptor) {
            $outcome = $outcomes[$descriptor->key] ?? null;
            if ($outcome === null) {
                continue;
            }
            // Only once the language is kept: a degraded language's facts are
            // dropped, so what it read has nothing left to vouch for. Outside
            // the worker's try, so a conflict fails the scan rather than
            // degrading the language that happened to arrive second.
            $undiscoveredInputs->add($outcome['undiscovered_inputs']);
            $manifests[] = $outcome['manifest'];
            array_push($contributions, ...$outcome['contributions']);
            array_push($cacheEntries, ...$outcome['cache_entries']);
            $parsed += $outcome['parsed'];
            $unchanged += $outcome['unchanged'];
            $added += $outcome['added'];
            $changed += $outcome['changed'];
            array_push($leftOutPaths, ...$outcome['left_out_paths']);
            $scannerMetadata += $outcome['scanner_metadata'];
            $readGroups += $outcome['read_groups'];
            $stages[$descriptor->stage] = $outcome['milliseconds'];
        }

        return new LanguageScanResult($manifests, $contributions, $cacheEntries, $parsed, $unchanged, $added, $changed, $scannerMetadata, $stages, $workerDiagnostics, $batchBudgets, $undiscoveredInputs->all(), count($leftOutPaths), $leftOutPaths, $readGroups);
    }

    /**
     * Run one language, or record why it is degraded and return null.
     *
     * @param list<array{owner: string, code: string, message: string, terminating_signal?: int}> $workerDiagnostics
     * @param array<string, array{files: int, source_bytes: int, source_bytes_used: int}> $batchBudgets
     * @param ?array<string, true> $only the paths to confine the language to, for a later pass; null for all of its files
     * @return array<string, mixed>|null the language's outcome ({@see runLanguage()})
     */
    private function attempt(LanguageDescriptor $descriptor, ScanPlan $plan, CancellationToken $cancellation, array &$workerDiagnostics, array &$batchBudgets, ?array $only = null, ?ScanProgress $progress = null): ?array
    {
        $files = array_values(array_filter(
            $plan->preparation->discovery->files,
            static fn($file): bool => in_array($file->language, $descriptor->languages, true)
                && ($only === null || isset($only[$file->relativePath])),
        ));
        // Keyed on the owner, like workerDiagnostics and scannerMetadata, so
        // a consumer can join the three. Recorded for every descriptor,
        // including one with nothing to scan, so the shape is stable. A
        // language run twice keeps the narrowest budget either pass used.
        $owner = $descriptor->scannerId();
        $batchBudgets[$owner] ??= [
            'files' => $descriptor->scanBatchFiles,
            'source_bytes' => $descriptor->scanBatchSourceBytes,
            'source_bytes_used' => $descriptor->scanBatchSourceBytes,
        ];
        if ($files === []) {
            return null;
        }
        // Read back from the accumulator below: the narrowest budget an ordinary
        // retry in this language settled on. Lower than the configured
        // value means a batch outgrew the worker's output cap or memory
        // and was re-split; a search for one oversized frame does not
        // count, since no batch of the language settled on it.
        $accumulator = new LanguageRunAccumulator($batchBudgets[$owner]['source_bytes_used']);
        $parsing = new ParseCounter($progress, $descriptor->key, count($files));
        try {
            return $this->runLanguage($descriptor, $files, $plan, $cancellation, $accumulator, $parsing);
        } catch (Throwable $error) {
            // A cancellation is the caller's decision, not a worker fault: it
            // must reach the transport so the response is suppressed rather
            // than reported as a degraded scan. The token may also have
            // flipped between the RPC returning and this catch.
            $this->pool->shutdown();
            if ($cancellation->isCancelled() || ($error instanceof WorkerException && $error->diagnosticCode === WorkerErrorCode::Cancelled->value)) {
                throw new ScanCancelledException('Scan was cancelled.', previous: $error);
            }
            // A changed tree is a fault of the whole scan, not of this
            // language. Degrading it would commit a graph missing this
            // language's facts while every recorded hash still matched disk.
            if ($error instanceof ScanSnapshotChangedException) {
                throw $error;
            }
            // Everything else costs this language only. The other languages'
            // facts are already collected and are still worth a graph.
            $workerDiagnostics[] = [
                'owner' => $descriptor->scannerId(),
                'code' => $error instanceof WorkerException ? $error->diagnosticCode : WorkerErrorCode::Failed->value,
                'message' => self::withRemedy(
                    sprintf('%s scanner failed: %s', $descriptor->key, $error->getMessage()),
                    $descriptor,
                    $plan->preparation->executionPolicy->workerMemoryMb,
                ),
            ] + ($error instanceof WorkerException && $error->terminatingSignal !== null ? ['terminating_signal' => $error->terminatingSignal] : []);

            return null;
        } finally {
            // Updated on both paths: a degraded language is exactly the one
            // whose batch bounds the reader wants to see.
            $batchBudgets[$owner]['source_bytes_used'] = $accumulator->sourceBytes;
            // A degraded language is over too: its count ends at the total, or a reader waits on it.
            $parsing->finish();
        }
    }

    /**
     * Run again every language that contributions reused under a changed
     * program environment reach ({@see ProgramEnvironments}): their facts
     * were derived from global declarations the program no longer holds as
     * they were, which only the worker's answer for the rebuilt program shows.
     * Any worker that labels its contributions is compared: the Python worker
     * labels each with the source roots its imports were resolved against.
     * The same pass retires the reused contributions of files no config
     * lists once a program a config describes was rebuilt, since which
     * program emits such a file follows the imports of the others.
     *
     * Repeated until a pass finds nothing new: a pass can build a program the
     * one before it did not, whose reused contributions were never compared.
     * Each pass adds at least one owner to a finite set, so it ends. A later
     * pass is sent only the owners it newly reached, the ones the passes
     * before it reused, and its answers are laid over theirs.
     *
     * @param array<string, array<string, mixed>> $outcomes by descriptor key
     * @param list<array{owner: string, code: string, message: string, terminating_signal?: int}> $workerDiagnostics
     * @param array<string, array{files: int, source_bytes: int, source_bytes_used: int}> $batchBudgets
     * @return array<string, array<string, mixed>>
     */
    private function afterEnvironmentChanges(ScanPlan $plan, CancellationToken $cancellation, array $outcomes, array &$workerDiagnostics, array &$batchBudgets, ?ScanProgress $progress): array
    {
        $stale = [];
        $current = $plan;
        while (true) {
            foreach ($this->descriptors as $descriptor) {
                if (isset($outcomes[$descriptor->key])) {
                    $outcome = $outcomes[$descriptor->key];
                    $stale += ProgramEnvironments::staleOwners($outcome['cache_entries'], $outcome['program_environments'])
                        + ProgramEnvironments::unlistedOwners($outcome['cache_entries']);
                }
            }
            $wider = ProgramEnvironments::widened($plan, $stale);
            $reached = [];
            foreach (array_diff_key($wider->invalidatedOwners, $current->invalidatedOwners) as $owner => $true) {
                $row = $wider->cachedReads?->rows[$owner] ?? ['scanner_id' => '', 'file_path' => ''];
                $reached[$row['scanner_id']][$row['file_path']] = true;
            }
            if ($reached === []) {
                return $outcomes;
            }
            $current = $wider;
            foreach ($this->descriptors as $descriptor) {
                if (!isset($outcomes[$descriptor->key], $reached[$descriptor->scannerId()])) {
                    continue;
                }
                $first = $outcomes[$descriptor->key];
                $paths = self::reusedAmong($first, $reached[$descriptor->scannerId()]);
                if ($paths === []) {
                    // Every owner reached was answered by a pass before: no
                    // request to make, and the first answer stands.
                    continue;
                }
                unset($outcomes[$descriptor->key]);
                $outcome = $this->attempt($descriptor, $wider, $cancellation, $workerDiagnostics, $batchBudgets, $paths, $progress);
                if ($outcome !== null) {
                    $outcomes[$descriptor->key] = self::mergedOutcome($first, $outcome);
                }
            }
        }
    }

    /**
     * Of the given paths, those an outcome reused from the cache and did not
     * leave out: what a later pass still has to scan. One the pass before
     * already scanned carries that pass's answer; one left out would be left
     * out again.
     *
     * @param array<string, mixed> $outcome
     * @param array<string, true> $paths
     * @return array<string, true>
     */
    private static function reusedAmong(array $outcome, array $paths): array
    {
        foreach ($outcome['cache_entries'] as $entry) {
            if (!$entry->fromCache) {
                unset($paths[$entry->filePath]);
            }
        }
        foreach ($outcome['left_out_paths'] as $path) {
            unset($paths[$path]);
        }

        return $paths;
    }

    /**
     * The first pass's outcome with a later pass's answers laid over it.
     *
     * The later pass scanned only the owners it was sent, so its contributions
     * and cache entries replace the first's for those owners and nothing else.
     * Its reads and the environments it saw are merged with the later pass
     * winning; what it read beyond discovery is checked against the first
     * pass's reads as one request's are against another's. The counts are
     * summed, less the reused entries the later pass rescanned; the language's
     * time is every pass.
     *
     * @param array<string, mixed> $first
     * @param array<string, mixed> $second
     * @return array<string, mixed>
     */
    private static function mergedOutcome(array $first, array $second): array
    {
        $replaced = [];
        foreach ($second['contributions'] as $contribution) {
            $replaced[$contribution->ownerKey] = true;
        }
        $kept = static fn(ScanContribution $contribution): bool => !isset($replaced[$contribution->ownerKey]);
        $contributions = [...array_filter($first['contributions'], $kept), ...$second['contributions']];
        usort($contributions, static fn(ScanContribution $a, ScanContribution $b): int => strcmp($a->ownerKey, $b->ownerKey));
        $reusedBefore = 0;
        $entries = [];
        foreach ($first['cache_entries'] as $entry) {
            if ($kept($entry->contribution)) {
                $entries[] = $entry;
            } elseif ($entry->fromCache) {
                ++$reusedBefore;
            }
        }
        $undiscovered = new UndiscoveredInputs();
        $undiscovered->add($first['undiscovered_inputs']);
        $undiscovered->add($second['undiscovered_inputs']);
        $metadata = [];
        foreach (array_keys($first['scanner_metadata'] + $second['scanner_metadata']) as $scanner) {
            $metadata[$scanner] = LanguageRunAccumulator::mergeScanResult($first['scanner_metadata'][$scanner] ?? [], $second['scanner_metadata'][$scanner] ?? []);
        }

        return [
            'manifest' => $second['manifest'],
            'contributions' => $contributions,
            'cache_entries' => [...$entries, ...$second['cache_entries']],
            'left_out_paths' => array_values(array_unique([...$first['left_out_paths'], ...$second['left_out_paths']])),
            'parsed' => $first['parsed'] + $second['parsed'],
            'unchanged' => $first['unchanged'] - $reusedBefore + $second['unchanged'],
            'added' => $first['added'] + $second['added'],
            'changed' => $first['changed'] + $second['changed'],
            'scanner_metadata' => $metadata,
            'milliseconds' => $first['milliseconds'] + $second['milliseconds'],
            'undiscovered_inputs' => $undiscovered->all(),
            'read_groups' => $second['read_groups'] + $first['read_groups'],
            'program_environments' => $second['program_environments'] + $first['program_environments'],
        ];
    }

    /**
     * Analyse one language's files, returning everything the caller accumulates.
     *
     * Extracted from run() so the per-language try/catch guards one unit: a
     * failure here costs this language's facts and nothing else.
     *
     * @param list<object> $files
     * @param LanguageRunAccumulator $accumulator owned by the caller, so the
     *        source-byte budget the batches settled on is readable even when
     *        this throws
     * @return array{
     *     manifest: \Knossos\Scanner\Protocol\ScannerManifest,
     *     contributions: list<\Knossos\Scanner\Protocol\ScanContribution>,
     *     cache_entries: list<\Knossos\Store\ContributionCacheEntry>,
     *     parsed: int,
     *     unchanged: int,
     *     added: int,
     *     changed: int,
     *     left_out_paths: list<string>,
     *     scanner_metadata: array<string, mixed>,
     *     milliseconds: float,
     *     undiscovered_inputs: array<string, string|null>,
     *     read_groups: array<string, array<string, ?string>>,
     *     program_environments: array<string, string>
     * }
     */
    private function runLanguage(
        LanguageDescriptor $descriptor,
        array $files,
        ScanPlan $plan,
        CancellationToken $cancellation,
        LanguageRunAccumulator $accumulator,
        ParseCounter $parsing,
    ): array {
        $started = hrtime(true);
        $cancellation->throwIfCancelled();
        // The key follows the worker's own files, so editing one invalidates what it produced;
        // a worker started from other code is replaced first, or it would fill the new key with old facts.
        $analysisHash = AnalysisHash::of($this->installationRoot, $descriptor->analysisInputs);
        $client = $this->pool->client($descriptor, $plan->preparation->executionPolicy, $analysisHash);
        $manifest = $client->initialize();
        // A worker answering as another, or for other languages, would file
        // its facts under the wrong scanner and leave routed files unread.
        $manifest->assertDescribes($descriptor->scannerId(), $descriptor->languages, SourceClassifier::extensionsFor($descriptor->languages), $descriptor->addedFilesAffectAll);
        // Where a file left out of the graph is cached: see
        // ContributionCacheService::leftOutConfigurationHash().
        $leftOutHash = ContributionCacheService::leftOutConfigurationHash(
            $plan->preparation->configurationHashes[$descriptor->key],
            $plan->preparation->executionPolicy->limits(),
        );
        $partition = $this->partitionFor($descriptor, $files, $plan, $manifest, $analysisHash, $leftOutHash, $cancellation);
        $parsing->begin(count($files) - count($partition->filesToScan));
        $request = ScanRequestBuilder::build($descriptor, $plan, $files);
        // One request per batch: ScannerProtocolSession::scan() calls
        // beginRequest() per invocation, which resets both the cumulative
        // output-byte counter and the deadline. Sending the whole project in
        // one request made a 20 MB cap and a 30 s budget apply to the project
        // rather than to a batch, so a full scan of a mid-sized codebase failed
        // on limits sized for a batch.
        $leftOut = new LeftOutFiles($this->cache, $manifest, $leftOutHash, $analysisHash);
        // Every path discovery hashed, not only this language's files: a worker
        // may read a file another language claims, or a manifest such as the
        // package.json module resolution reads or the Cargo.toml a crate is
        // named by, and that read is checked all the same.
        $discoveredByPath = $plan->preparation->discovery->hashedPaths();
        $queue = new ScanBatchQueue($partition->filesToScan, $descriptor, $accumulator->sourceBytes, $this->maxRequestsPerLanguage);
        $run = new LanguageBatchRun($descriptor, $plan->preparation->executionPolicy, $request, $cancellation, $manifest->id, $queue, $leftOut);
        while (($item = $queue->next()) !== null) {
            // Held aside rather than appended directly: an overflowing
            // request has already streamed some contributions, and the
            // retry re-sends those files, so keeping them would double-count
            // both `parsed` and the reconciled facts. Read after a failure
            // too, to tell which files the worker had already answered.
            /** @var list<ScanContribution> $received */
            $received = [];
            try {
                $requested = array_map(static fn(object $file): string => $file->relativePath, $item['files']);
                foreach ($parsing->through($client->scan(['files' => $requested] + $request, $cancellation->isCancelled(...), $parsing->reported(...)), count($requested)) as $contribution) {
                    $received[] = $contribution;
                }
            } catch (WorkerException $error) {
                $client = $this->afterFailure($run, $item, $error, $received);
                continue;
            }
            $accumulator->absorb($client->lastScanResult(), $manifest, $discoveredByPath, $received, $requested);
            // Inside the loop so a cancelled scan stops at the next batch
            // boundary instead of running the language to completion.
            $cancellation->throwIfCancelled();
        }
        self::assertNotEveryFileLeftOut(count($partition->filesToScan), count($leftOut->paths()));

        return $this->assemble($descriptor, $plan, $manifest, $analysisHash, $partition, $leftOut, $accumulator, $started);
    }

    /**
     * Split a language's files into what the cache can answer and what must be scanned.
     *
     * @param list<object> $files
     */
    private function partitionFor(
        LanguageDescriptor $descriptor,
        array $files,
        ScanPlan $plan,
        ScannerManifest $manifest,
        string $analysisHash,
        string $leftOutHash,
        CancellationToken $cancellation,
    ): ContributionPartition {
        return $this->cache->partition($files, $manifest, new PartitionContext(
            $plan->preparation->configurationHashes[$descriptor->key],
            $plan->cacheByScannerPath,
            // Only a full scan forces everything. An incremental one rescans
            // the owners a change reached, which the plan already named.
            $plan->effectiveMode === 'full',
            $analysisHash,
            $leftOutHash,
            $plan->invalidatedOwners,
            $this->pdo,
            $plan->projectId,
            $plan->cachedReads,
        ), $cancellation);
    }

    /**
     * The language's outcome: cached, scanned and left-out contributions with
     * their cache entries and counts ({@see runLanguage()}).
     *
     * @return array{
     *     manifest: ScannerManifest,
     *     contributions: list<ScanContribution>,
     *     cache_entries: list<\Knossos\Store\ContributionCacheEntry>,
     *     parsed: int,
     *     unchanged: int,
     *     added: int,
     *     changed: int,
     *     left_out_paths: list<string>,
     *     scanner_metadata: array<string, mixed>,
     *     milliseconds: float,
     *     undiscovered_inputs: array<string, string|null>,
     *     read_groups: array<string, array<string, ?string>>,
     *     program_environments: array<string, string>
     * }
     */
    private function assemble(
        LanguageDescriptor $descriptor,
        ScanPlan $plan,
        ScannerManifest $manifest,
        string $analysisHash,
        ContributionPartition $partition,
        LeftOutFiles $leftOut,
        LanguageRunAccumulator $accumulator,
        int $started,
    ): array {
        $scanned = $accumulator->scanned();
        $recorded = $this->cache->entriesForScanned(
            $scanned,
            array_values(array_filter(
                $partition->filesToScan,
                static fn(object $file): bool => !$leftOut->has($file->relativePath),
            )),
            $manifest,
            $plan->preparation->configurationHashes[$descriptor->key],
            $analysisHash,
            $accumulator->readsByOwner(),
        );

        // In owner order, not cached-then-scanned: when two files declare one
        // symbol, the declaration the graph keeps must not depend on which of
        // them this scan happened to reuse.
        $contributions = [...$partition->cached, ...$recorded['contributions'], ...$leftOut->contributions()];
        usort($contributions, static fn(ScanContribution $a, ScanContribution $b): int => strcmp($a->ownerKey, $b->ownerKey));

        return [
            'manifest' => $manifest,
            'contributions' => $contributions,
            'cache_entries' => [...$partition->cacheEntries, ...$recorded['cache_entries'], ...$leftOut->cacheEntries()],
            'left_out_paths' => [...$partition->leftOutPaths, ...$leftOut->paths()],
            'parsed' => count($scanned),
            // A left-out file is counted only as left out, on the scan that
            // found it (where it is not parsed) and on every reuse after it.
            'unchanged' => count($partition->cached) - count($partition->leftOutPaths),
            'added' => $partition->added,
            'changed' => $partition->changed,
            'scanner_metadata' => $partition->filesToScan === [] ? [] : [$manifest->id => $accumulator->metadata()],
            'milliseconds' => Milliseconds::since($started),
            'undiscovered_inputs' => $accumulator->undiscovered(),
            'read_groups' => $accumulator->groups(),
            'program_environments' => $accumulator->environments(),
        ];
    }

    /**
     * Decide what a failed batch costs, and return the client to carry on with.
     *
     * A failure a smaller batch can get past (see OversizedBatch) is retried
     * on a fresh worker; anything else, and above all a cancellation, is
     * rethrown for run() to degrade or propagate. A file whose own answer
     * outgrew a size limit is left out, since it would in any batch, and
     * failing the language for it threw away every other file's facts.
     *
     * @param array{files: list<object>, budget: int, halvings: int, retries: int} $item
     * @param list<ScanContribution> $received what the worker answered before failing
     */
    private function afterFailure(LanguageBatchRun $run, array $item, WorkerException $error, array $received): ProcessScannerClient
    {
        $queue = $run->queue;
        $leftOut = $run->leftOut;
        $descriptor = $run->descriptor;
        $cancellation = $run->cancellation;
        $queue->failed($error);
        if ($error->diagnosticCode === WorkerErrorCode::FrameTooLarge->value) {
            $file = $queue->searchFrame($item, $error, $received, $run->scannerId);
            if ($cancellation->isCancelled()) {
                throw $error;
            }
            if ($file !== null) {
                $leftOut->add($file, $error);
            }

            return $this->pool->restart($descriptor, $run->policy);
        }
        $retryable = OversizedBatch::signalledBy($descriptor, $error, $run->request) && !$cancellation->isCancelled();
        if ($retryable && count($item['files']) === 1 && OversizedBatch::leavesAFileOut($error)) {
            $leftOut->add($item['files'][0], $error);

            return $this->pool->restart($descriptor, $run->policy);
        }
        // A single file cannot be split any further, so retrying it would
        // only burn worker restarts on the same failure.
        if (!$retryable || count($item['files']) <= 1) {
            throw ScanBatchQueue::givenUp($item, $error);
        }
        $queue->retry($item, $error);

        // The failed request closed its session, so this language needs a
        // fresh worker before the smaller batches can be sent.
        return $this->pool->restart($descriptor, $run->policy);
    }

    /**
     * Fail a language whose every file (two or more) sent in this scan was
     * left out.
     *
     * Files reused from the cache as left out are not counted: they were not
     * sent, so they say nothing about the limits of this scan, and counting
     * them failed the language again on every rescan with no worker call.
     *
     * That is not that many oversized files: it is a limit set too low or a
     * broken worker, and a language with no facts at all must read as failed
     * rather than as a quiet success.
     */
    private static function assertNotEveryFileLeftOut(int $sent, int $leftOut): void
    {
        if ($sent < 2 || $leftOut !== $sent) {
            return;
        }

        throw new WorkerException(WorkerErrorCode::EveryFileLeftOut->value, sprintf(
            'Every one of the %1$d files was left out because its own answer outgrew a size limit. That points to '
            . 'a limit set too low or a broken worker rather than %1$d oversized files, so the language is reported '
            . 'as failed.',
            $sent,
        ));
    }

    /**
     * Name the setting that fixes a worker killed by its heap cap.
     *
     * A worker that exhausts its heap says so, but only in its runtime's own
     * words (V8's "heap out of memory", PHP's "Allowed memory size of N bytes
     * exhausted"), and the reader is then left to discover on their own that
     * the cap is a setting and what it is called. The failure is not a loud one either: the
     * scan still commits, with that language's facts missing. So when the
     * cause is recognisably heap exhaustion, the diagnostic carries the fix.
     */
    private static function withRemedy(string $message, LanguageDescriptor $descriptor, ?int $memoryMb): string
    {
        // A descriptor with no cap of its own encodes no memory flag, so
        // LanguageDescriptor::withMemoryMb() returns it unchanged and a
        // configured value never reaches that worker. Quoting the value at it
        // would state a cap it never ran under, and name a setting that would
        // not have helped.
        if ($descriptor->workerMemoryMb === null) {
            return $message;
        }
        $memoryMb ??= $descriptor->workerMemoryMb;
        if (!preg_match('/heap (?:limit|out of memory)|out of memory|allowed memory size of \d+ bytes exhausted/i', $message)) {
            return $message;
        }

        return $message . sprintf(
            ' The %s worker ran with a %d MB heap cap; raise limits.worker_memory_mb in knossos.json (or pass --worker-memory-mb) if this project needs more.',
            $descriptor->key,
            $memoryMb,
        );
    }
}
