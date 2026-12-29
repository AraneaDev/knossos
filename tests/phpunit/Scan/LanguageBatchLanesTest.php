<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scan;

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
use Knossos\Scan\ScanPlan;
use Knossos\Scan\ScanPreparation;
use Knossos\Scan\WorkerHeadroom;
use Knossos\Scanner\Worker\ProcessScannerClient;
use Knossos\Scanner\Worker\WorkerExecutionPolicy;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\FakeMachine;
use Knossos\Tests\Phpunit\Support\FakeWorker;

use function PHPUnit\Framework\assertCount;
use function PHPUnit\Framework\assertLessThan;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;

/**
 * One language's batches over several workers: the same facts as one worker
 * gives, sooner, and never fewer when an extra worker is lost.
 */
#[AllowMockObjectsWithoutExpectations]
#[Group('scan-runner')]
final class LanguageBatchLanesTest extends KnossosTestCase
{
    private const FILES = 8;

    /** Workers started beside the pool's own in the last {@see scan()}. */
    private int $extra = 0;

    public function testSeveralWorkersGiveWhatOneGivesSooner(): void
    {
        $one = $this->scan('per_file_slow', freeMb: 0, threshold: 300);
        assertSame(0, $this->extra);
        $several = $this->scan('per_file_slow', freeMb: 16_000, threshold: 300);

        assertSame(WorkerHeadroom::MAX_WORKERS - 1, $this->extra);
        assertCount(self::FILES, $several['result']->contributions);
        assertSame(self::owners($one['result']), self::owners($several['result']));
        assertSame(self::metadata($one['result']), self::metadata($several['result']));
        assertSame($one['result']->batchBudgets, $several['result']->batchBudgets);
        // Four batches of 300 ms: one after another against all at once.
        assertLessThan($one['wall'] - 300.0, $several['wall'], 'The batches did not overlap.');
    }

    public function testOneLanguageAtATimeKeepsOneWorkerToo(): void
    {
        $this->scan('per_file_slow', freeMb: 16_000, threshold: 1, concurrency: 1);

        assertSame(0, $this->extra);
    }

    public function testWorkersKilledForMemoryLeaveTheRestToOne(): void
    {
        // Every request of more than one file is killed, whichever worker it
        // went to: each batch comes back as single files, none of them lost.
        // Not at once: were the first one dead before the others had their
        // turn, none of those would be started, which is right but not this test.
        $run = $this->scan('per_file_sigterm_slow', freeMb: 16_000, threshold: 1);

        assertSame([], $run['result']->workerDiagnostics);
        assertCount(self::FILES, $run['result']->contributions);
        // None is started again once memory ran out.
        assertSame(WorkerHeadroom::MAX_WORKERS - 1, $this->extra);
    }

    public function testAFailureOfOneWorkerFailsTheLanguageOnce(): void
    {
        $run = $this->scan('per_file_segv', freeMb: 16_000, threshold: 1);

        assertSame([], $run['result']->contributions);
        assertSame(['knossos.python'], array_column($run['result']->workerDiagnostics, 'owner'));
        assertSame([SIGSEGV], array_column($run['result']->workerDiagnostics, 'terminating_signal'));
    }

    public function testACancelledScanStopsEveryWorker(): void
    {
        $started = hrtime(true);
        $token = new CancellationToken(static fn(): bool => hrtime(true) - $started > 400_000_000);

        captureThrows(fn(): array => $this->scan('per_file_slow', freeMb: 16_000, threshold: 5_000, token: $token), ScanCancelledException::class);

        assertLessThan(3_000.0, (hrtime(true) - $started) / 1e6);
    }

    /** @return list<string> */
    private static function owners(LanguageScanResult $result): array
    {
        return array_map(static fn($contribution): string => $contribution->ownerKey, $result->contributions);
    }

    /**
     * What the worker said of its requests, without the label the fake gives
     * each: the last answer's is kept, and batches at once end in any order.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function metadata(LanguageScanResult $result): array
    {
        return array_map(static fn(array $metadata): array => array_diff_key($metadata, ['parser' => true]), $result->scannerMetadata);
    }

    /**
     * Scan {@see FILES} Python files, two to a batch, with a fake worker on a
     * machine with this much free memory (none at all: one that does not say).
     *
     * @return array{result: LanguageScanResult, wall: float}
     */
    private function scan(string $mode, int $freeMb, int $threshold, int $concurrency = 2, ?CancellationToken $token = null): array
    {
        $bare = new LanguageDescriptor(key: 'python', stage: 'python-analysis', languages: ['python'], command: ['php']);
        $descriptor = new LanguageDescriptor(
            key: 'python',
            stage: 'python-analysis',
            languages: ['python'],
            command: [PHP_BINARY, FakeWorker::path(), $mode, self::scratchPath('knossos-lanes'), (string) $threshold, FakeWorker::manifestFor($bare)],
            scanBatchFiles: 2,
            parallelWorkerMb: 100,
        );
        $this->extra = 0;
        // The real pool, counting the workers it starts beside its own.
        $real = new LanguageWorkerPool();
        $pool = $this->createPartialMock(LanguageWorkerPool::class, ['extra']);
        $pool->method('extra')->willReturnCallback(function (LanguageDescriptor $descriptor, WorkerExecutionPolicy $policy) use ($real): ProcessScannerClient {
            ++$this->extra;

            return $real->extra($descriptor, $policy);
        });
        $machine = $freeMb === 0 ? self::scratchPath('knossos-no-machine') : FakeMachine::with($freeMb);
        $runner = new LanguageScanRunner([$descriptor], $pool, new ContributionCacheService(), headroom: new WorkerHeadroom($machine));
        $started = hrtime(true);
        try {
            $result = $runner->run(self::plan($concurrency), $token ?? new CancellationToken());
        } finally {
            $pool->shutdown();
        }

        return ['result' => $result, 'wall' => (hrtime(true) - $started) / 1e6];
    }

    private static function plan(int $concurrency): ScanPlan
    {
        $files = [];
        for ($i = 0; $i < self::FILES; ++$i) {
            $files[] = new DiscoveredFile(relativePath: "src/m$i.py", absolutePath: "/tmp/foo/src/m$i.py", language: 'python', size: 0, mtime: 0, contentHash: "hash-$i");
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
                configurationHashes: ['python' => 'cfg'],
                configurationMilliseconds: 0.0,
                discoveryMilliseconds: 0.0,
                planningMilliseconds: 0.0,
            ),
            projectId: 'plan-lanes',
            effectiveMode: 'fast',
            cacheByScannerPath: [],
            deletedFiles: 0,
        );
    }
}
