<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scanner\Worker;

use Knossos\Scanner\Worker\RequestClock;
use Knossos\Scanner\Worker\WorkerException;
use Knossos\Scanner\Worker\WorkerExecutionPolicy;
use Knossos\Scanner\Worker\WorkerLimits;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\ScanLimits;

use function PHPUnit\Framework\assertGreaterThanOrEqual;
use function PHPUnit\Framework\assertLessThan;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * A request's hard cap measures time since the worker last moved forward, not
 * since the request began: a large TypeScript program can take longer than
 * the cap to check while saying, file by file, that it is getting somewhere.
 * A heartbeat, or a progress report whose counts did not rise, is no proof of
 * that and does not move the cap. However much it moves, a request ends at
 * the ceiling.
 */
#[Group('worker')]
final class ProgressExtendsCapTest extends KnossosTestCase
{
    private const MS = 1_000_000;

    public function testAWorkerThatKeepsMovingIsAnsweredPastTheCap(): void
    {
        // 1.2 s of reports 100 ms apart, against a 500 ms cap.
        $client = $this->fakeWorkerClient('progress_past_cap', new WorkerLimits(requestTimeoutMs: 300, maxRequestMs: 500));

        iterator_to_array($client->scan(['limits' => ScanLimits::DEFAULT]));

        assertSame(true, $client->lastScanResult() !== []);
    }

    public function testAWorkerThatStopsMovingIsEndedAtTheCap(): void
    {
        $client = $this->fakeWorkerClient('progress_stalls', new WorkerLimits(requestTimeoutMs: 300, maxRequestMs: 500));
        $started = hrtime(true);

        $error = captureThrows(fn() => iterator_to_array($client->scan(['limits' => ScanLimits::DEFAULT])), WorkerException::class);

        assertSame('WORKER_TIMEOUT', $error->diagnosticCode);
        // Its last move is at 200 ms, so the cap ends it near 700 ms.
        assertLessThan(2_000, (hrtime(true) - $started) / self::MS);
    }

    public function testAWorkerThatMovesForeverIsEndedAtTheCeiling(): void
    {
        $client = $this->fakeWorkerClient('progress_forever', new WorkerLimits(requestTimeoutMs: 300, maxRequestMs: 500, requestCeilingMs: 900));
        $started = hrtime(true);

        $error = captureThrows(fn() => iterator_to_array($client->scan(['limits' => ScanLimits::DEFAULT])), WorkerException::class);

        assertSame('WORKER_TIMEOUT', $error->diagnosticCode);
        $elapsed = (hrtime(true) - $started) / self::MS;
        assertGreaterThanOrEqual(900, $elapsed);
        assertLessThan(3_000, $elapsed);
    }

    public function testOnlyRisingCountsAndAnswersMoveTheCap(): void
    {
        $clock = new RequestClock(new WorkerLimits(requestTimeoutMs: 100, maxRequestMs: 1_000, requestCeilingMs: 5_000));
        assertSame(100 * self::MS, $clock->begin(0));

        $clock->noted(['method' => 'scan/progress', 'params' => ['checked' => 1, 'collected' => 0]], 800 * self::MS);
        assertSame(false, $clock->pastCap(1_799 * self::MS));
        assertSame(true, $clock->pastCap(1_800 * self::MS));

        // A heartbeat, the same counts again, and counts that are no counts renew only the inactivity wait.
        $clock->noted(['method' => 'scan/heartbeat'], 1_700 * self::MS);
        $clock->noted(['method' => 'scan/progress', 'params' => ['checked' => 1, 'collected' => 0]], 1_700 * self::MS);
        $clock->noted(['method' => 'scan/progress', 'params' => ['checked' => 'all']], 1_700 * self::MS);
        assertSame(true, $clock->pastCap(1_800 * self::MS));
        assertSame(1_800 * self::MS, $clock->renewed());

        $clock->noted(['method' => 'scan/progress', 'params' => ['checked' => 1, 'collected' => 1]], 1_700 * self::MS);
        assertSame(false, $clock->pastCap(2_699 * self::MS));
        $clock->noted(['method' => 'scan/contribution', 'params' => []], 2_600 * self::MS);
        assertSame(false, $clock->pastCap(3_599 * self::MS));

        // Never past the ceiling, however recent the move.
        $clock->noted(['method' => 'scan/contribution', 'params' => []], 4_900 * self::MS);
        assertSame(true, $clock->pastCap(5_000 * self::MS));
        assertSame(5_000 * self::MS, $clock->renewed());
    }

    public function testTheCeilingIsFarAboveTheCap(): void
    {
        assertSame(true, WorkerExecutionPolicy::REQUEST_CEILING_MS >= 10 * WorkerExecutionPolicy::MAX_REQUEST_TIMEOUT_MS);
        assertSame(WorkerExecutionPolicy::REQUEST_CEILING_MS, (new WorkerLimits())->requestCeilingMs);
    }
}
