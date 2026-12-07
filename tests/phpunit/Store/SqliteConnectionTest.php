<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Store;

use InvalidArgumentException;
use Knossos\Store\SqliteConnection;
use PDO;
use PHPUnit\Framework\Attributes\Group;

#[Group('sqlite-connection')]
final class SqliteConnectionTest extends \Knossos\Tests\Phpunit\KnossosTestCase
{
    private string $tempPath;

    protected function tearDown(): void
    {
        if (isset($this->tempPath) && is_file($this->tempPath)) {
            @unlink($this->tempPath);
        }
    }

    // ----- helpers -----

    private function tempSqliteFile(): string
    {
        $path = self::scratchFile('knossos-sqlite');
        $this->tempPath = $path;

        return $path;
    }

    private function pragmaValue(PDO $pdo, string $pragma): mixed
    {
        $row = $pdo->query('PRAGMA ' . $pragma)->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : reset($row);
    }

    // ----- validation -----

    public function testOpenInMemoryPathReturnsConfiguredPdo(): void
    {
        $pdo = SqliteConnection::open(':memory:');

        assertSame(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE));
        assertSame(PDO::FETCH_ASSOC, $pdo->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE));
        assertSame(1, $this->pragmaValue($pdo, 'foreign_keys'));
        assertSame(5000, $this->pragmaValue($pdo, 'busy_timeout'));
    }

    public function testOpenInMemoryDoesNotEnableWalJournalMode(): void
    {
        // WAL is only activated for file-backed dbs.
        $pdo = SqliteConnection::open(':memory:');

        $mode = $this->pragmaValue($pdo, 'journal_mode');
        $this->assertNotSame('wal', strtolower((string) $mode));
    }

    public function testOpenExistingFileAppliesAllPragmas(): void
    {
        $path = $this->tempSqliteFile();

        $pdo = SqliteConnection::open($path);

        assertSame(1, $this->pragmaValue($pdo, 'foreign_keys'));
        assertSame(5000, $this->pragmaValue($pdo, 'busy_timeout'));
        assertSame('wal', strtolower((string) $this->pragmaValue($pdo, 'journal_mode')));
    }

    public function testOpenEmptyPathThrows(): void
    {
        $error = captureThrows(
            static fn() => SqliteConnection::open(''),
            InvalidArgumentException::class,
        );

        assertSame('SQLite path must not be empty.', $error->getMessage());
    }

    public function testOpenNonExistentDirectoryThrows(): void
    {
        $missingDir = self::scratchPath('knossos-missing');

        $error = captureThrows(
            static fn() => SqliteConnection::open($missingDir . '/db.sqlite'),
            InvalidArgumentException::class,
        );

        $this->assertStringContainsString('SQLite directory does not exist', $error->getMessage());
        $this->assertStringContainsString($missingDir, $error->getMessage());
    }

    public function testOpenConfiguredPdoRaisesExceptionsOnBadSql(): void
    {
        $path = $this->tempSqliteFile();
        $pdo = SqliteConnection::open($path);

        $error = captureThrows(
            static fn() => $pdo->exec('CREATE TABLE no_such_thing_then_select'),
            \PDOException::class,
        );

        assertSame('PDOException', $error::class);
    }

    public function testConstructorIsPrivate(): void
    {
        $reflection = new \ReflectionClass(SqliteConnection::class);

        $constructor = $reflection->getConstructor();
        $this->assertNotNull($constructor);
        $this->assertTrue($constructor->isPrivate());
    }

    public function testClassIsFinal(): void
    {
        $reflection = new \ReflectionClass(SqliteConnection::class);

        $this->assertTrue($reflection->isFinal());
    }
    #[Group('storage')]
    public function testTheWriteAheadLogIsCappedSoItsHighWaterMarkIsNotPermanent(): void
    {
        // A WAL keeps whatever size its busiest transaction needed. A full scan
        // of this repository left 124 MB of allocated log holding two live
        // pages, and nothing shrank it until someone ran maintenance by hand.
        // A size limit truncates it back after each checkpoint instead.
        $pdo = SqliteConnection::open($this->tempSqliteFile());

        assertSame(64 * 1024 * 1024, $this->pragmaValue($pdo, 'journal_size_limit'));
    }

    public function testTheBusyTimeoutIsTheOneAskedFor(): void
    {
        $path = $this->tempSqliteFile();

        $this->assertSame(1000, (int) SqliteConnection::open($path, 1000)->query('PRAGMA busy_timeout')->fetchColumn());
        $this->assertSame(5000, (int) SqliteConnection::open($path)->query('PRAGMA busy_timeout')->fetchColumn());
    }

    public function testOpenFileSetsCacheMmapAndTempStore(): void
    {
        $pdo = SqliteConnection::open($this->tempSqliteFile());

        assertSame(-65536, $this->pragmaValue($pdo, 'cache_size'));
        assertSame(268435456, $this->pragmaValue($pdo, 'mmap_size'));
        assertSame(2, $this->pragmaValue($pdo, 'temp_store'));
    }

    public function testOpenInMemorySetsCacheAndTempStore(): void
    {
        $pdo = SqliteConnection::open(':memory:');

        assertSame(-65536, $this->pragmaValue($pdo, 'cache_size'));
        assertSame(2, $this->pragmaValue($pdo, 'temp_store'));
    }

    public function testRefreshPlannerStatisticsAnalysesAQueriedTableWithoutStatistics(): void
    {
        $pdo = SqliteConnection::open(':memory:');
        $pdo->exec('CREATE TABLE t (a INTEGER, b TEXT); CREATE INDEX t_a ON t(a)');
        $insert = $pdo->prepare("INSERT INTO t VALUES (?, 'x')");
        foreach (range(1, 200) as $a) {
            $insert->execute([$a]);
        }
        $pdo->query('SELECT b FROM t WHERE a = 5')->fetchAll();

        SqliteConnection::refreshPlannerStatistics($pdo);

        assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_stat1 WHERE idx = 't_a'")->fetchColumn());
        assertSame(0, $this->pragmaValue($pdo, 'analysis_limit'));
    }

    private function statEstimate(PDO $pdo, string $table): int
    {
        $stat = $pdo->query("SELECT stat FROM sqlite_stat1 WHERE tbl = '" . $table . "' LIMIT 1")->fetchColumn();

        return (int) explode(' ', (string) $stat)[0];
    }

    private function tableWithIndexAndRows(PDO $pdo, int $rows): \PDOStatement
    {
        $pdo->exec('CREATE TABLE t (a INTEGER, b TEXT); CREATE INDEX t_a ON t(a)');
        $insert = $pdo->prepare("INSERT INTO t VALUES (?, 'x')");
        foreach (range(1, $rows) as $a) {
            $insert->execute([$a]);
        }

        return $insert;
    }

    public function testRefreshPlannerStatisticsReanalysesATableWhoseEstimateIsTenfoldOff(): void
    {
        $pdo = SqliteConnection::open(':memory:');
        $insert = $this->tableWithIndexAndRows($pdo, 20);
        $pdo->exec('ANALYZE');
        foreach (range(21, 400) as $a) {
            $insert->execute([$a]);
        }
        assertSame(20, $this->statEstimate($pdo, 't'));

        SqliteConnection::refreshPlannerStatistics($pdo);

        assertSame(400, $this->statEstimate($pdo, 't'));
        assertSame(0, $this->pragmaValue($pdo, 'analysis_limit'));
    }

    public function testRefreshPlannerStatisticsLeavesAnAccurateEstimateAlone(): void
    {
        $pdo = SqliteConnection::open(':memory:');
        $insert = $this->tableWithIndexAndRows($pdo, 200);
        $pdo->exec('ANALYZE');
        foreach (range(201, 220) as $a) {
            $insert->execute([$a]);
        }

        SqliteConnection::refreshPlannerStatistics($pdo);

        assertSame(200, $this->statEstimate($pdo, 't'));
    }

    public function testRefreshPlannerStatisticsDoesNothingBeforeAnyAnalyze(): void
    {
        $pdo = SqliteConnection::open(':memory:');
        $this->tableWithIndexAndRows($pdo, 20);

        SqliteConnection::refreshPlannerStatistics($pdo);

        assertSame(0, $this->pragmaValue($pdo, 'analysis_limit'));
    }

    public function testRefreshPlannerStatisticsSkipsAStatisticsRowForADroppedTable(): void
    {
        $pdo = SqliteConnection::open(':memory:');
        $this->tableWithIndexAndRows($pdo, 20);
        $pdo->exec('ANALYZE');
        $pdo->exec("INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES ('gone', NULL, '5000')");

        SqliteConnection::refreshPlannerStatistics($pdo);

        assertSame(20, $this->statEstimate($pdo, 't'));
        assertSame(5000, $this->statEstimate($pdo, 'gone'));
    }
}
