<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Store;

use Knossos\Store\SqliteConnection;
use Knossos\Store\WalCheckpoint;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;

use function PHPUnit\Framework\assertFalse;
use function PHPUnit\Framework\assertGreaterThan;
use function PHPUnit\Framework\assertLessThan;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertTrue;

use PHPUnit\Framework\Attributes\Group;

/**
 * The write-ahead log only shrinks when something checkpoints it at a quiet
 * moment. SQLite's own checkpoint runs on commit, and a reader open at that
 * moment leaves the log at its peak size until the next write: on a database
 * that a watcher and servers only read for hours, that is for hours.
 */
#[Group('sqlite-connection')]
final class WalCheckpointTest extends KnossosTestCase
{
    /**
     * A file database whose log a reader kept from being checkpointed, and the path of that log.
     *
     * @return array{0: PDO, 1: PDO, 2: string} [writer, reader, log path]
     */
    private static function grownLog(): array
    {
        $path = self::scratchFile('knossos-wal') . '.sqlite';
        $writer = SqliteConnection::open($path);
        $writer->exec('CREATE TABLE payload (data BLOB)');

        // A reader whose snapshot predates the write pins every frame of it: the
        // checkpoint SQLite runs on commit can copy none of them back.
        $reader = SqliteConnection::open($path);
        $reader->beginTransaction();
        $reader->query('SELECT COUNT(*) FROM payload')->fetchColumn();

        $insert = $writer->prepare('INSERT INTO payload (data) VALUES (?)');
        $writer->beginTransaction();
        for ($i = 0; $i < 64; $i++) {
            $insert->execute([random_bytes(32 * 1024)]);
        }
        $writer->commit();

        $reader->commit();

        return [$writer, $reader, $path . '-wal'];
    }

    public function testAQuietCheckpointEmptiesALogThatAReaderHadKeptLarge(): void
    {
        [$writer, , $wal] = self::grownLog();
        clearstatcache();
        assertGreaterThan(1024 * 1024, filesize($wal), 'the reader should have kept the log from being reset');

        assertTrue(WalCheckpoint::truncate($writer));

        clearstatcache();
        assertSame(0, filesize($wal));
    }

    public function testABusyCheckpointNeitherWaitsNorThrowsAndLeavesTheBusyTimeoutAlone(): void
    {
        [$writer, $reader, $wal] = self::grownLog();
        $reader->beginTransaction();
        $reader->query('SELECT COUNT(*) FROM payload')->fetchColumn();
        try {
            $started = hrtime(true);
            $done = WalCheckpoint::truncate($writer);
            $elapsedMs = (hrtime(true) - $started) / 1_000_000;
        } finally {
            $reader->commit();
        }

        assertFalse($done);
        assertLessThan(1000, $elapsedMs, 'a reader must not make the checkpoint wait out the busy timeout');
        assertSame(5000, (int) $writer->query('PRAGMA busy_timeout')->fetchColumn());
        clearstatcache();
        assertGreaterThan(0, filesize($wal));
    }

    public function testInsideATransactionNothingIsCheckpointedAndTheTransactionStaysOpen(): void
    {
        [$writer] = self::grownLog();
        $writer->beginTransaction();

        assertFalse(WalCheckpoint::truncate($writer));

        assertTrue($writer->inTransaction());
        $writer->rollBack();
    }

    public function testADatabaseWithoutALogIsLeftAlone(): void
    {
        $pdo = SqliteConnection::open(':memory:');

        assertFalse(WalCheckpoint::truncate($pdo));
        assertSame(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE));
    }
}
