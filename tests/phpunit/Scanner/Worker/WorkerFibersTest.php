<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scanner\Worker;

use Fiber;
use Knossos\Scanner\Worker\WorkerFibers;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertFalse;
use function PHPUnit\Framework\assertLessThan;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertTrue;

use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * The tasks a scan drives at once wait on their pipes together: one task's
 * wait lets another run, each gets its own answer, and a failure ends the run
 * only once every started task has ended.
 */
#[Group('scan-runner')]
final class WorkerFibersTest extends KnossosTestCase
{
    public function testOneTasksWaitLetsAnotherRun(): void
    {
        [$reader, $writer] = self::pair();
        // Both ends kept: a socket whose other end is gone reads as ready.
        [$idle, $idleEnd] = self::pair();
        $started = hrtime(true);

        $results = WorkerFibers::run([
            // Waits for a line only the second task writes.
            'reads' => static function () use ($reader): string {
                $read = [$reader];
                $write = null;
                WorkerFibers::select($read, $write, 2_000_000_000);

                return (string) fgets($reader);
            },
            'writes' => static function () use ($idle, $writer): int {
                $read = [$idle];
                $write = null;
                $selected = WorkerFibers::select($read, $write, 100_000_000);
                fwrite($writer, "hello\n");

                return (int) $selected;
            },
        ], 2);

        assertSame(['reads' => "hello\n", 'writes' => 0], $results);
        assertLessThan(1_000.0, (hrtime(true) - $started) / 1e6, 'The reader blocked the writer.');
    }

    public function testATaskWaitsForItsPipeToTakeMore(): void
    {
        [$full, $drained] = self::pair();
        stream_set_blocking($full, false);
        while ((int) @fwrite($full, str_repeat('x', 65_536)) > 0) {
            // Filling the buffer until the pipe takes nothing more.
        }

        $results = WorkerFibers::run([
            'writer' => static function () use ($full): int {
                $read = null;
                $write = [$full];

                return (int) WorkerFibers::select($read, $write, 2_000_000_000);
            },
            'drainer' => static function () use ($drained): bool {
                $read = $write = null;
                WorkerFibers::select($read, $write, 50_000_000);
                stream_set_blocking($drained, false);
                while ((string) fread($drained, 65_536) !== '') {
                    // Emptying what the writer filled.
                }

                return true;
            },
        ], 2);

        assertSame(['writer' => 1, 'drainer' => true], $results);
    }

    public function testATaskWhosePipeStaysReadyStillLetsTheOthersRun(): void
    {
        [$ready, $writer] = self::pair();
        fwrite($writer, "always\n");
        $order = [];

        WorkerFibers::run([
            static function () use ($ready, &$order): void {
                // Never has to wait, as a worker writing faster than it is read.
                $until = hrtime(true) + 200_000_000;
                while (hrtime(true) < $until) {
                    $read = [$ready];
                    $write = null;
                    WorkerFibers::select($read, $write, 1_000_000_000);
                }
                $order[] = 'busy';
            },
            static function () use (&$order): void {
                $order[] = 'other';
            },
        ], 2);

        assertSame(['other', 'busy'], $order);
    }

    public function testOutsideATaskTheWaitBlocksInPlace(): void
    {
        [$idle, $idleEnd] = self::pair();
        // A fiber someone else started is never suspended from here.
        $fiber = new Fiber(static function () use ($idle): int {
            $read = [$idle];
            $write = null;

            return (int) WorkerFibers::select($read, $write, 20_000_000);
        });

        $fiber->start();

        assertTrue($fiber->isTerminated());
        assertSame(0, $fiber->getReturn());
    }

    public function testATaskSuspendedForSomethingElseIsResumedAtOnce(): void
    {
        assertSame([7], WorkerFibers::run([static fn(): int => Fiber::suspend('elsewhere') === null ? 7 : 0], 2));
    }

    public function testAFailureEndsTheRunOnceTheStartedTasksHaveEnded(): void
    {
        $ran = [];
        $error = captureThrows(static function () use (&$ran): array {
            return WorkerFibers::run([
                'slow' => static function () use (&$ran): void {
                    $read = $write = null;
                    WorkerFibers::select($read, $write, 50_000_000);
                    $ran[] = 'slow';
                },
                'fails' => static function (): void {
                    throw new RuntimeException('first');
                },
                'never' => static function () use (&$ran): void {
                    $ran[] = 'never';
                },
            ], 2);
        }, RuntimeException::class);

        assertSame('first', $error->getMessage());
        // The task already running finished; the one not yet started never did.
        assertSame(['slow'], $ran);
    }

    public function testOnlyTheFirstFailureIsRethrown(): void
    {
        $error = captureThrows(static fn(): array => WorkerFibers::run([
            static function (): void {
                $read = $write = null;
                WorkerFibers::select($read, $write, 20_000_000);
                throw new RuntimeException('second');
            },
            static function (): void {
                throw new RuntimeException('first');
            },
        ], 2), RuntimeException::class);

        assertSame('first', $error->getMessage());
    }

    public function testAPipeClosedWhileItsTaskWaitsWakesTheTask(): void
    {
        [$closing, $closingEnd] = self::pair();
        [$idle, $idleEnd] = self::pair();

        $results = WorkerFibers::run([
            'waits' => static function () use ($closing): string {
                $read = [$closing];
                $write = null;
                return WorkerFibers::select($read, $write, 2_000_000_000) === false ? 'failed' : 'woke';
            },
            'closes' => static function () use ($closing, $idle): bool {
                $read = [$idle];
                $write = null;
                WorkerFibers::select($read, $write, 20_000_000);
                fclose($closing);

                return true;
            },
        ], 2);

        // At once, as a failed wait the channel reports, not after two seconds.
        assertSame(['waits' => 'failed', 'closes' => true], $results);
    }

    public function testACapOfOneRunsTheTasksInTurn(): void
    {
        $order = [];
        WorkerFibers::run([
            static function () use (&$order): void {
                $order[] = 'a starts';
                $read = $write = null;
                WorkerFibers::select($read, $write, 20_000_000);
                $order[] = 'a ends';
            },
            static function () use (&$order): void {
                $order[] = 'b starts';
            },
        ], 1);

        assertSame(['a starts', 'a ends', 'b starts'], $order);
        assertFalse(in_array('b starts', array_slice($order, 0, 2), true));
    }

    /** @return array{0: resource, 1: resource} */
    private static function pair(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('No socket pair.');
        }

        return [$pair[0], $pair[1]];
    }
}
