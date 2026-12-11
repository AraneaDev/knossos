<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scan;

use Knossos\Cancellation\CancellationToken;
use Knossos\Scan\ProjectScanService;
use Knossos\Scan\ScanOptions;
use Knossos\Scan\ScanProgress;
use Knossos\Scanner\Worker\WorkerLimits;
use Knossos\Store\SqliteStatementCache;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\ScanLimits;
use PDO;

use function PHPUnit\Framework\assertGreaterThanOrEqual;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * Where a scan blocks, a heartbeat still gets out: PHP has no threads, so the
 * heartbeat rides on the loops that already wait. A worker that takes half a
 * second to answer is waited on in 100 ms polls of the cancellation token, and
 * each statement the commit prepares passes the tick it was given.
 */
#[Group('scan-progress')]
final class ScanProgressHeartbeatTest extends KnossosTestCase
{
    public function testWaitingOnASlowWorkerKeepsTheHeartbeatGoing(): void
    {
        $lines = [];
        $progress = new ScanProgress(static function (string $line) use (&$lines): void {
            $lines[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        }, heartbeatMs: 100);
        $progress->parsed('php', 0, 1);
        $token = $progress->watching(new CancellationToken());
        $client = $this->fakeWorkerClient('slow_scan', new WorkerLimits(requestTimeoutMs: 5_000));
        $client->initialize();

        iterator_to_array($client->scan(['limits' => ScanLimits::DEFAULT], $token->isCancelled(...)), false);
        $client->shutdown();

        $heartbeats = array_values(array_filter($lines, static fn(array $line): bool => $line['stage'] === 'heartbeat'));
        // The worker sleeps 500 ms: at 100 ms a beat, a handful arrive, not one.
        assertGreaterThanOrEqual(2, count($heartbeats));
        assertSame(['php', 0, 1], [$heartbeats[0]['language'], $heartbeats[0]['done'], $heartbeats[0]['total']]);
    }

    public function testTheAssemblyAndTheCommitTickBetweenTheirStages(): void
    {
        $stages = [];
        // A zero interval turns every tick into a heartbeat, so each one shows.
        $progress = new ScanProgress(static function (string $line) use (&$stages): void {
            $stages[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR)['stage'];
        }, heartbeatMs: 0);
        $root = self::repositoryRoot() . '/tests/Fixtures/mixed';

        (new ProjectScanService($this->freshTestDatabase(), self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(progress: $progress));

        $between = static fn(string $from, string $to): array => array_unique(array_slice(
            $stages,
            (int) array_search($from, $stages, true) + 1,
            (int) array_search($to, $stages, true) - (int) array_search($from, $stages, true) - 1,
        ));
        assertSame(['heartbeat'], array_values($between('reconcile', 'commit')));
        assertSame(['heartbeat'], array_values($between('commit', 'done')));
    }

    public function testEveryStatementTheCommitPreparesPassesTheTick(): void
    {
        $ticks = 0;
        $statements = new SqliteStatementCache(new PDO('sqlite::memory:'), static function () use (&$ticks): void {
            ++$ticks;
        });

        $statements->prepare('SELECT 1');
        $statements->prepare('SELECT 1');

        assertSame(2, $ticks);
    }
}
