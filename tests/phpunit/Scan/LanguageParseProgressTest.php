<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scan;

use Knossos\Cancellation\CancellationToken;
use Knossos\Configuration\ProjectConfiguration;
use Knossos\Discovery\DiscoveredFile;
use Knossos\Discovery\DiscoveryResult;
use Knossos\Scan\ContributionCacheService;
use Knossos\Scan\LanguageDescriptor;
use Knossos\Scan\LanguageScanRunner;
use Knossos\Scan\LanguageWorkerPool;
use Knossos\Scan\ScanPlan;
use Knossos\Scan\ScanPreparation;
use Knossos\Scan\ScanProgress;
use Knossos\Scanner\Worker\ProcessScannerClient;
use Knossos\Scanner\Worker\WorkerExecutionPolicy;
use Knossos\Scanner\Worker\WorkerLimits;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\FakeWorker;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * A language's parse count as the runner reports it, over a live fake worker.
 * The count ends at the language's total whether the worker answered every
 * file or the language failed: a reader that waits for `done == total` must
 * not wait for ever on a language the scan has already given up on.
 */
#[Group('scan-progress')]
final class LanguageParseProgressTest extends KnossosTestCase
{
    /** @var list<array{string, int, int}> */
    private array $counts = [];

    public function testAWorkerThatAnswersEveryFileCountsEachUpToTheTotal(): void
    {
        $this->runLanguage('per_file', new WorkerLimits());

        assertSame([['typescript', 0, 3], ['typescript', 1, 3], ['typescript', 2, 3], ['typescript', 3, 3]], $this->counts);
    }

    public function testALanguageWhoseWorkerTimesOutStillEndsAtItsTotal(): void
    {
        // The worker sleeps half a second without a word, past this timeout: the
        // language is given up on, as a TypeScript program build past its cap is.
        $result = $this->runLanguage('slow_scan', new WorkerLimits(requestTimeoutMs: 100, maxRequestMs: 100));

        assertSame('WORKER_TIMEOUT', $result['code']);
        assertSame([['typescript', 0, 3], ['typescript', 3, 3]], $this->counts);
    }

    public function testAWorkerThatSaysHowFarItCheckedMovesTheCountBeforeAnyAnswer(): void
    {
        // Every file checked and none collected is half the work: the worker then
        // dies, so nothing but its progress notifications moved the count.
        $this->runLanguage('per_file_progress_then_exit', new WorkerLimits());

        assertSame([['typescript', 0, 3], ['typescript', 1, 3], ['typescript', 3, 3]], $this->counts);
    }

    public function testTheClientHandsEveryWellFormedProgressNotificationOnAndStillYieldsTheAnswers(): void
    {
        $descriptor = new LanguageDescriptor(key: 'typescript', stage: 'typescript-analysis', languages: ['typescript'], command: ['php', '-r', 'echo 1']);
        $record = self::scratchFile('knossos-parse-progress');
        $client = new ProcessScannerClient([PHP_BINARY, FakeWorker::path(), 'per_file_progress', $record, '0', FakeWorker::manifestFor($descriptor)], new WorkerLimits());
        $reports = [];
        try {
            $answers = iterator_to_array($client->scan(['files' => ['src/a.ts', 'src/b.ts']], null, static function (int $checked, int $collected) use (&$reports): void {
                $reports[] = [$checked, $collected];
            }), false);
        } finally {
            $client->shutdown();
            @unlink($record);
        }

        // The one that says `"checked": "many"` is not a count, and is dropped.
        assertSame([[1, 0], [2, 0]], $reports);
        assertSame(2, count($answers));
    }

    /**
     * Runs three TypeScript files through a fake worker in `$mode`, recording
     * every parse count, and returns the first worker diagnostic, if any.
     *
     * @return array<string, mixed>
     */
    private function runLanguage(string $mode, WorkerLimits $limits): array
    {
        $descriptor = new LanguageDescriptor(key: 'typescript', stage: 'typescript-analysis', languages: ['typescript'], command: ['php', '-r', 'echo 1']);
        $record = self::scratchFile('knossos-parse-progress');
        $client = new ProcessScannerClient([PHP_BINARY, FakeWorker::path(), $mode, $record, '0', FakeWorker::manifestFor($descriptor)], $limits);
        $pool = $this->createStub(LanguageWorkerPool::class);
        $pool->method('client')->willReturn($client);
        $progress = new ScanProgress(function (string $line): void {
            $event = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if ($event['stage'] === 'parse') {
                $this->counts[] = [$event['language'], $event['done'], $event['total']];
            }
        }, parseMs: 0);

        try {
            $result = (new LanguageScanRunner([$descriptor], $pool, new ContributionCacheService()))
                ->run($this->plan(['src/a.ts', 'src/b.ts', 'src/c.ts']), new CancellationToken(), $progress);
        } finally {
            $client->shutdown();
            @unlink($record);
        }

        return $result->workerDiagnostics[0] ?? [];
    }

    /**
     * A full plan over the given TypeScript paths, none of them cached.
     *
     * @param list<string> $paths
     */
    private function plan(array $paths): ScanPlan
    {
        $files = array_map(static fn(string $path): DiscoveredFile => new DiscoveredFile(
            relativePath: $path,
            absolutePath: '/tmp/foo/' . $path,
            language: 'typescript',
            size: 0,
            mtime: 0,
            contentHash: 'hash-' . $path,
        ), $paths);

        return new ScanPlan(
            preparation: new ScanPreparation(
                configuration: new ProjectConfiguration(),
                discovery: new DiscoveryResult(rootRealpath: '/tmp/foo', files: $files, units: [], diagnostics: [], inputHash: '', configurationHash: ''),
                maxFiles: 0,
                maxFileBytes: 0,
                explicitBoundaries: [],
                requestedMode: 'full',
                snapshotRetention: 0,
                executionPolicy: new WorkerExecutionPolicy(),
                laravel: false,
                symfony: false,
                configurationHashes: ['typescript' => 'cfg-ts'],
                configurationMilliseconds: 0.0,
                discoveryMilliseconds: 0.0,
                planningMilliseconds: 0.0,
            ),
            projectId: 'plan-parse-progress',
            effectiveMode: 'full',
            cacheByScannerPath: [],
            deletedFiles: 0,
        );
    }
}
