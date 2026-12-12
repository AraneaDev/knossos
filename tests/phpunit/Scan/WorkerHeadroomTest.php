<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scan;

use Knossos\Scan\WorkerHeadroom;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\FakeMachine;

use function PHPUnit\Framework\assertFalse;
use function PHPUnit\Framework\assertNull;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertTrue;

use PHPUnit\Framework\Attributes\DataProvider;

/** How many workers a machine is said to carry, read from a `/proc` and `/sys` of the test's own. */
final class WorkerHeadroomTest extends KnossosTestCase
{
    /** @return iterable<string, array{int, string, int, int}> free memory, cores, batches, workers */
    public static function machines(): iterable
    {
        yield 'room for all' => [16_000, '0-7', 20, WorkerHeadroom::MAX_WORKERS];
        yield 'memory for two beside the reserve' => [WorkerHeadroom::RESERVE_MB + 1_000, '0-7', 20, 2];
        yield 'memory for less than one' => [WorkerHeadroom::RESERVE_MB + 100, '0-7', 20, 1];
        yield 'less than the reserve' => [300, '0-7', 20, 1];
        yield 'one batch' => [16_000, '0-7', 1, 1];
        yield 'a core is left to the host' => [16_000, '0,2-3', 20, 2];
        yield 'one core' => [16_000, '0', 20, 1];
    }

    #[DataProvider('machines')]
    public function testTheWorkersFollowWhatIsFree(int $freeMb, string $cores, int $batches, int $workers): void
    {
        assertSame($workers, (new WorkerHeadroom(FakeMachine::with($freeMb, $cores)))->workers(500, $batches));
    }

    public function testAMachineThatDoesNotSayGetsOneWorker(): void
    {
        $unknown = new WorkerHeadroom(self::scratchPath('knossos-no-proc'));

        assertNull($unknown->availableMb());
        assertSame(1, $unknown->workers(500, 20));
        assertFalse($unknown->holds());
    }

    public function testAContainersCapCountsWithoutItsFileCache(): void
    {
        $root = FakeMachine::with(16_000);
        FakeMachine::write($root, '/sys/fs/cgroup/memory.max', (string) (4_096 * 1_048_576));
        FakeMachine::write($root, '/sys/fs/cgroup/memory.current', (string) (3_000 * 1_048_576));
        FakeMachine::write($root, '/sys/fs/cgroup/memory.stat', "anon 1\ninactive_file " . (500 * 1_048_576) . "\n");

        assertSame(1_596, (new WorkerHeadroom($root))->availableMb());
        assertFalse((new WorkerHeadroom($root))->holds());
    }

    public function testAnUncappedContainerCountsAsTheMachine(): void
    {
        $root = FakeMachine::with(16_000);
        FakeMachine::write($root, '/sys/fs/cgroup/memory.max', "max\n");

        assertSame(16_000, (new WorkerHeadroom($root))->availableMb());
        assertTrue((new WorkerHeadroom($root))->holds());
    }
}
