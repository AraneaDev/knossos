<?php

declare(strict_types=1);

namespace Knossos\Scan;

use Closure;
use Knossos\Cancellation\CancellationToken;
use Knossos\Scanner\Protocol\ScanContribution;
use Knossos\Scanner\Protocol\ScannerManifest;
use Knossos\Scanner\Worker\ProcessScannerClient;
use Knossos\Scanner\Worker\WorkerErrorCode;
use Knossos\Scanner\Worker\WorkerException;
use Knossos\Scanner\Worker\WorkerFibers;
use Knossos\Scanner\Worker\WorkerSignal;
use Throwable;

/**
 * Sends one language's batches, over one worker or several at once.
 *
 * The main lane drives the pool's worker, which outlives the scan. An extra
 * lane starts a worker of its own, takes batches from the same queue while
 * the machine has the memory ({@see WorkerHeadroom}), and stops its worker
 * when it is done. It can only save time: one that cannot start, or that a
 * memory guard kills, leaves the queue to the others, and the main lane
 * finishes whatever is left.
 */
final class LanguageBatchLanes
{
    /** Set once a memory guard killed a worker: every extra lane stops after the batch it is on. */
    private bool $mainLaneOnly = false;

    /**
     * @param array<string, object> $discoveredByPath every path discovery hashed, keyed by relative path
     */
    public function __construct(
        private readonly LanguageBatchRun $run,
        private readonly LanguageWorkerPool $pool,
        private ProcessScannerClient $main,
        private readonly ScannerManifest $manifest,
        private readonly array $discoveredByPath,
        private readonly LanguageRunAccumulator $accumulator,
        private readonly ParseCounter $parsing,
        private readonly WorkerHeadroom $headroom,
    ) {}

    /** Send every batch, with `$workers` workers at most. */
    public function send(int $workers): void
    {
        if ($workers > 1) {
            $this->together($workers);
        }
        // All of them for one worker; for several, what the extra lanes left when they stopped early.
        $this->mainLane($this->run->cancellation);
    }

    /** Run the lanes side by side until the queue is empty; the first failure stops them all and is thrown. */
    private function together(int $workers): void
    {
        $failed = new CancellationToken();
        $cancellation = $this->run->cancellation;
        $shared = new CancellationToken(static fn(): bool => $failed->isCancelled() || $cancellation->isCancelled());
        $stopping = static function (Closure $lane) use ($failed): Closure {
            return static function () use ($lane, $failed): bool {
                try {
                    $lane();
                } catch (Throwable $error) {
                    $failed->cancel();
                    throw $error;
                }

                return true;
            };
        };
        $tasks = [$stopping(fn() => $this->mainLane($shared))];
        for ($lane = 1; $lane < $workers; ++$lane) {
            $tasks[] = $stopping(fn() => $this->extraLane($lane, $shared));
        }
        WorkerFibers::run($tasks, $workers);
    }

    /** Drive the pool's worker until the queue is empty. */
    private function mainLane(CancellationToken $cancellation): void
    {
        while (($item = $this->run->queue->next()) !== null) {
            if (!$this->batch($item, $this->main, 0, $cancellation)) {
                // The failed request closed its session, so this language needs a fresh worker.
                $this->main = $this->pool->restart($this->run->descriptor, $this->run->policy);
            }
        }
    }

    /** Drive a worker of this lane's own for as long as there is a batch and the memory for it. */
    private function extraLane(int $lane, CancellationToken $cancellation): void
    {
        $client = null;
        try {
            while ($this->mayGoOn()) {
                if ($client === null) {
                    $client = $this->pool->extra($this->run->descriptor, $this->run->policy);
                    try {
                        $client->initialize();
                    } catch (WorkerException) {
                        return;
                    }
                }
                $item = $this->mayGoOn() ? $this->run->queue->next() : null;
                if ($item === null) {
                    return;
                }
                if (!$this->batch($item, $client, $lane, $cancellation)) {
                    self::stop($client);
                    $client = null;
                }
            }
        } finally {
            if ($client !== null) {
                self::stop($client);
            }
        }
    }

    /**
     * Whether an extra lane may take another batch.
     *
     * @phpstan-impure the other lanes empty the queue, and the machine's memory moves
     */
    private function mayGoOn(): bool
    {
        return !$this->mainLaneOnly && !$this->run->queue->isEmpty() && $this->headroom->holds();
    }

    /**
     * Send one batch and keep its facts. False when the request failed in a
     * way the queue can get past, and the worker it was sent to is gone.
     *
     * @param array{files: list<object>, budget: int, halvings: int, retries: int} $item
     */
    private function batch(array $item, ProcessScannerClient $client, int $lane, CancellationToken $cancellation): bool
    {
        // Held aside rather than appended directly: an overflowing
        // request has already streamed some contributions, and the
        // retry re-sends those files, so keeping them would double-count
        // both `parsed` and the reconciled facts. Read after a failure
        // too, to tell which files the worker had already answered.
        /** @var list<ScanContribution> $received */
        $received = [];
        $requested = array_map(static fn(object $file): string => $file->relativePath, $item['files']);
        $reported = fn(int $checked, int $collected) => $this->parsing->reported($checked, $collected, $lane);
        try {
            foreach ($this->parsing->through($client->scan(['files' => $requested] + $this->run->request, $cancellation->isCancelled(...), $reported), count($requested), $lane) as $contribution) {
                $received[] = $contribution;
            }
        } catch (WorkerException $error) {
            $this->afterFailure($item, $error, $received, $cancellation);

            return false;
        }
        $this->accumulator->absorb($client->lastScanResult(), $this->manifest, $this->discoveredByPath, $received, $requested);
        // Between batches, so a cancelled scan stops at the next batch
        // boundary instead of running the language to completion.
        $cancellation->throwIfCancelled();

        return true;
    }

    /**
     * Decide what a failed batch costs.
     *
     * A failure a smaller batch can get past (see OversizedBatch) is queued
     * again for a fresh worker; anything else, and above all a cancellation, is
     * rethrown for the runner to degrade or propagate. A file whose own answer
     * outgrew a size limit is left out, since it would in any batch, and
     * failing the language for it threw away every other file's facts.
     *
     * @param array{files: list<object>, budget: int, halvings: int, retries: int} $item
     * @param list<ScanContribution> $received what the worker answered before failing
     */
    private function afterFailure(array $item, WorkerException $error, array $received, CancellationToken $cancellation): void
    {
        $queue = $this->run->queue;
        $leftOut = $this->run->leftOut;
        $queue->failed($error);
        if ($error->terminatingSignal !== null && WorkerSignal::isMemoryPressureKill($error->terminatingSignal)) {
            $this->mainLaneOnly = true;
        }
        if ($error->diagnosticCode === WorkerErrorCode::FrameTooLarge->value) {
            $file = $queue->searchFrame($item, $error, $received, $this->run->scannerId);
            if ($cancellation->isCancelled()) {
                throw $error;
            }
            if ($file !== null) {
                $leftOut->add($file, $error);
            }

            return;
        }
        $retryable = OversizedBatch::signalledBy($this->run->descriptor, $error, $this->run->request) && !$cancellation->isCancelled();
        if ($retryable && count($item['files']) === 1 && OversizedBatch::leavesAFileOut($error)) {
            $leftOut->add($item['files'][0], $error);

            return;
        }
        // A single file cannot be split any further, so retrying it would
        // only burn worker restarts on the same failure.
        if (!$retryable || count($item['files']) <= 1) {
            throw ScanBatchQueue::givenUp($item, $error);
        }
        $queue->retry($item, $error);
    }

    /** Stop an extra lane's worker; one already dead is what a failed batch leaves. */
    private static function stop(ProcessScannerClient $client): void
    {
        try {
            $client->shutdown();
        } catch (Throwable) {
        }
    }
}
