<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scan;

use InvalidArgumentException;
use Knossos\Cancellation\CancellationToken;
use Knossos\Cancellation\ScanCancelledException;
use Knossos\Configuration\ProjectConfiguration;
use Knossos\Discovery\DiscoveredFile;
use Knossos\Discovery\DiscoveryResult;
use Knossos\Scan\ContributionCacheService;
use Knossos\Scan\LanguageDescriptor;
use Knossos\Scan\LanguageScanResult;
use Knossos\Scan\LanguageScanRunner;
use Knossos\Scan\LanguageWorkerPool;
use Knossos\Scan\ProjectScanService;
use Knossos\Scan\ScanOptions;
use Knossos\Scan\ScanPlan;
use Knossos\Scan\ScanPlanner;
use Knossos\Scan\ScanPreparation;
use Knossos\Scanner\Worker\ProcessScannerClient;
use Knossos\Scanner\Worker\WorkerExecutionPolicy;
use Knossos\Store\CachedPayload;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\FakeWorker;
use PDO;

use function PHPUnit\Framework\assertCount;
use function PHPUnit\Framework\assertGreaterThan;
use function PHPUnit\Framework\assertLessThan;
use function PHPUnit\Framework\assertNotSame;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * Languages' workers run side by side: the stage takes about as long as the
 * slowest language rather than all of them together, and what it produces is
 * what running them one after another produces.
 */
#[Group('scan-runner')]
final class ConcurrentLanguageScanTest extends KnossosTestCase
{
    public function testTwoSlowLanguagesTakeAboutAsLongAsOne(): void
    {
        $concurrent = $this->timed(2, ['php' => 'per_file_slow', 'typescript' => 'per_file_slow']);
        $sequential = $this->timed(1, ['php' => 'per_file_slow', 'typescript' => 'per_file_slow']);

        // Each worker sleeps 500 ms over its one request. Side by side the
        // stage is one sleep and the spawns; one after another it is two.
        assertCount(2, $concurrent['result']->manifests);
        assertSame(['php-analysis', 'typescript-analysis'], array_keys($concurrent['result']->stageMilliseconds));
        $slowest = max($concurrent['result']->stageMilliseconds);
        $sum = array_sum($concurrent['result']->stageMilliseconds);
        assertLessThan($sum * 0.8, $concurrent['wall'], 'The languages did not overlap.');
        assertLessThan($slowest + 300.0, $concurrent['wall']);
        assertGreaterThan($concurrent['wall'] + 300.0, $sequential['wall']);
    }

    public function testOneLanguageAtATimeIsTheSequentialRun(): void
    {
        // With a cap of one the second language starts only when the first
        // has ended, so their timings add up to the stage.
        $sequential = $this->timed(1, ['php' => 'per_file_slow', 'typescript' => 'per_file_slow']);

        assertGreaterThan(1_000.0, array_sum($sequential['result']->stageMilliseconds));
        assertGreaterThan(array_sum($sequential['result']->stageMilliseconds) - 1.0, $sequential['wall']);
    }

    public function testACapBelowTheLanguagesStartsTheRestInOrderAsOthersEnd(): void
    {
        $run = $this->timed(2, ['php' => 'per_file_slow', 'typescript' => 'per_file_slow', 'python' => 'per_file_slow']);

        // Three sleeps two at a time: two rounds, not one and not three.
        assertCount(3, $run['result']->manifests);
        assertSame(['knossos.php', 'knossos.typescript', 'knossos.python'], array_keys($run['result']->batchBudgets));
        assertGreaterThan(1_000.0, $run['wall']);
        assertLessThan(1_450.0, $run['wall']);
    }

    public function testAWorkerThatCrashesCostsOnlyItsOwnLanguage(): void
    {
        $run = $this->timed(2, ['php' => 'per_file_segv', 'typescript' => 'per_file_slow']);
        $result = $run['result'];

        // The crash is the PHP worker's own; the TypeScript worker, still
        // asleep in its request when it happened, finishes and keeps its facts.
        assertCount(1, $result->manifests);
        assertSame([self::descriptor('typescript')->scannerId() . ':file:src/a.ts'], array_map(static fn($contribution): string => $contribution->ownerKey, $result->contributions));
        assertCount(1, $result->workerDiagnostics);
        assertSame('knossos.php', $result->workerDiagnostics[0]['owner']);
        assertSame(['typescript-analysis'], array_keys($result->stageMilliseconds));
    }

    public function testDegradedDiagnosticsFollowTheDescriptorOrderNotTheOrderTheyFailed(): void
    {
        // TypeScript crashes at once; PHP crashes only after its sleep. The
        // diagnostics still read PHP first, as a sequential scan lists them.
        $clients = [
            'php' => $this->client('php', 'per_file_slow_then_crash'),
            'typescript' => $this->client('typescript', 'per_file_segv'),
        ];
        $result = $this->runner(array_keys($clients), $clients)->run($this->plan(array_keys($clients), 2), new CancellationToken());

        assertSame(['knossos.php', 'knossos.typescript'], array_column($result->workerDiagnostics, 'owner'));
    }

    public function testCancellingMidRunStopsEveryLanguage(): void
    {
        $started = hrtime(true);
        // Both workers sleep five seconds; the scan is cancelled after 300 ms.
        $token = new CancellationToken(static fn(): bool => hrtime(true) - $started > 300_000_000);
        $clients = [
            'php' => $this->client('php', 'per_file_slow', 5_000),
            'typescript' => $this->client('typescript', 'per_file_slow', 5_000),
        ];
        $runner = $this->runner(array_keys($clients), $clients);

        $error = captureThrows(fn(): LanguageScanResult => $runner->run($this->plan(array_keys($clients), 2), $token), ScanCancelledException::class);

        assertSame(true, $error instanceof ScanCancelledException);
        assertLessThan(2_500.0, (hrtime(true) - $started) / 1e6, 'A language ran on after the scan was cancelled.');
    }

    public function testAMixedProjectScansToTheSameGraphEitherWay(): void
    {
        $root = self::repositoryRoot() . '/tests/Fixtures/mixed';
        $sequential = $this->freshTestDatabase();
        $concurrent = $this->freshTestDatabase();

        $one = (new ProjectScanService($sequential, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(mode: 'full', languageConcurrency: 1));
        $two = (new ProjectScanService($concurrent, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(mode: 'full', languageConcurrency: 2));

        assertSame(true, count($this->rows($sequential, 'nodes')) > 0);
        foreach (['nodes', 'edges', 'diagnostics', 'files', 'contribution_cache', 'contribution_reads'] as $table) {
            assertSame($this->rows($sequential, $table), $this->rows($concurrent, $table), $table . ' differ.');
        }
        assertSame($this->withoutTimings($one->data), $this->withoutTimings($two->data));
        assertNotSame([], $one->data['metrics']['stages_ms']['languages'] ?? []);
    }

    /** How many languages run at once comes from the option, else knossos.json, else the default. */
    public function testPrepareSettlesTheLanguageConcurrency(): void
    {
        $root = self::scratchPath('knossos-planner-concurrency');
        mkdir($root, 0700, true);
        try {
            $planner = new ScanPlanner($this->freshTestDatabase(), [$root]);
            assertSame(WorkerExecutionPolicy::DEFAULT_LANGUAGE_CONCURRENCY, $planner->prepare($root, null, null, null, 'auto', 0, null)->executionPolicy->languageConcurrency);

            file_put_contents($root . '/knossos.json', json_encode(['version' => 1, 'limits' => ['language_concurrency' => 1]], JSON_THROW_ON_ERROR));
            assertSame(1, $planner->prepare($root, null, null, null, 'auto', 0, null)->executionPolicy->languageConcurrency);
            assertSame(3, $planner->prepare($root, null, null, null, 'auto', 0, null, languageConcurrency: 3)->executionPolicy->languageConcurrency);
        } finally {
            @unlink($root . '/knossos.json');
            @rmdir($root);
        }
    }

    public function testALanguageConcurrencyOutsideItsRangeIsRefused(): void
    {
        foreach ([0, WorkerExecutionPolicy::MAX_LANGUAGE_CONCURRENCY + 1] as $concurrency) {
            $error = captureThrows(static fn(): WorkerExecutionPolicy => new WorkerExecutionPolicy(languageConcurrency: $concurrency), InvalidArgumentException::class);
            assertSame('language_concurrency must be between 1 and 8.', $error->getMessage());
        }
    }

    /**
     * Run the given languages' fake workers over one file each.
     *
     * @param array<string, string> $modes the fake worker's mode, by language key
     * @return array{result: LanguageScanResult, wall: float}
     */
    private function timed(int $concurrency, array $modes): array
    {
        $clients = [];
        foreach ($modes as $key => $mode) {
            $clients[$key] = $this->client($key, $mode);
        }
        $runner = $this->runner(array_keys($modes), $clients);
        $plan = $this->plan(array_keys($modes), $concurrency);
        $started = hrtime(true);
        $result = $runner->run($plan, new CancellationToken());

        return ['result' => $result, 'wall' => (hrtime(true) - $started) / 1e6];
    }

    /** A fake worker answering as `$key`'s worker in the given mode. */
    private function client(string $key, string $mode, int $threshold = 0): ProcessScannerClient
    {
        return new ProcessScannerClient([PHP_BINARY, FakeWorker::path(), $mode, '', (string) $threshold, FakeWorker::manifestFor(self::descriptor($key))]);
    }

    /**
     * A runner over the given languages whose pool hands out the given clients.
     *
     * @param list<string> $keys
     * @param array<string, ProcessScannerClient> $clients
     */
    private function runner(array $keys, array $clients): LanguageScanRunner
    {
        $pool = $this->createStub(LanguageWorkerPool::class);
        $pool->method('client')->willReturnCallback(static fn(LanguageDescriptor $descriptor): ProcessScannerClient => $clients[$descriptor->key]);

        return new LanguageScanRunner(array_map(self::descriptor(...), $keys), $pool, new ContributionCacheService());
    }

    private static function descriptor(string $key): LanguageDescriptor
    {
        return new LanguageDescriptor(key: $key, stage: $key . '-analysis', languages: [$key], command: ['php', '-r', 'echo 1']);
    }

    /**
     * A plan with one file per language, none cached.
     *
     * @param list<string> $keys
     */
    private function plan(array $keys, int $concurrency): ScanPlan
    {
        $files = [];
        $hashes = [];
        foreach ($keys as $key) {
            $path = 'src/a.' . ['php' => 'php', 'typescript' => 'ts', 'python' => 'py'][$key];
            $files[] = new DiscoveredFile(
                relativePath: $path,
                absolutePath: '/tmp/foo/' . $path,
                language: $key,
                size: 0,
                mtime: 0,
                contentHash: 'hash-' . $key,
            );
            $hashes[$key] = 'cfg-' . $key;
        }

        return new ScanPlan(
            preparation: new ScanPreparation(
                configuration: new ProjectConfiguration(),
                discovery: new DiscoveryResult(rootRealpath: '/tmp/foo', files: $files, units: [], diagnostics: [], inputHash: '', configurationHash: ''),
                maxFiles: 0,
                maxFileBytes: 0,
                explicitBoundaries: [],
                requestedMode: 'fast',
                snapshotRetention: 0,
                executionPolicy: new WorkerExecutionPolicy(languageConcurrency: $concurrency),
                laravel: false,
                symfony: false,
                configurationHashes: $hashes,
                configurationMilliseconds: 0.0,
                discoveryMilliseconds: 0.0,
                planningMilliseconds: 0.0,
            ),
            projectId: 'plan-concurrent',
            effectiveMode: 'fast',
            cacheByScannerPath: [],
            deletedFiles: 0,
        );
    }

    /**
     * A table's rows, sorted, without what names a particular scan or moment.
     *
     * @return list<string>
     */
    private function rows(PDO $pdo, string $table): array
    {
        $rows = [];
        foreach ($pdo->query('SELECT * FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($table === 'contribution_cache') {
                $row['payload_json'] = CachedPayload::decode((string) $row['payload_json']);
            }
            $rows[] = json_encode(array_filter(
                $row,
                // A diagnostic's id is derived from the scan's.
                static fn(string $column): bool => preg_match('/(_at|scan_id|snapshot_id|_ms)$/', $column) !== 1 && !($table === 'diagnostics' && $column === 'id'),
                ARRAY_FILTER_USE_KEY,
            ), JSON_THROW_ON_ERROR);
        }
        sort($rows);

        return $rows;
    }

    /**
     * A scan result without what differs between any two runs: its ids,
     * clock readings, timings and the workers' heap readings.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function withoutTimings(array $data): array
    {
        array_walk_recursive($data, static function (mixed &$value, int|string $key): void {
            if (is_string($key) && preg_match('/(_at|_ms|_mb|scan_id|snapshot_id|duration.*)$/', $key) === 1) {
                $value = null;
            }
        });
        unset($data['metrics']['stages_ms']);

        return $data;
    }
}
