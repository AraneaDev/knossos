<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Cli;

use Knossos\Cli\CliCommandContext;
use Knossos\Cli\CliInputLoader;
use Knossos\Cli\CliOptionParser;
use Knossos\Cli\Command\ActiveScanCommand;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Store\MigrationRunner;
use Knossos\Store\SqliteConnection;
use Knossos\Store\SqliteGraphRepository;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * `knossos active-scan`: which snapshot a project's graph is at, cheaply, so
 * the pane can tell a scan run elsewhere from nothing having happened. Asked
 * every few seconds while no watcher runs, so it must never create or migrate
 * a database, and never fail loudly.
 */
#[Group('cli')]
final class ActiveScanCommandTest extends KnossosTestCase
{
    /** @var string|false */
    private string|false $dataDirectory = false;

    /** @var list<string> */
    private array $directories = [];

    protected function setUp(): void
    {
        parent::setUp();
        // KNOSSOS_DATA_DIR would send every test at one shared graph; the path decides here.
        $this->dataDirectory = getenv('KNOSSOS_DATA_DIR');
        putenv('KNOSSOS_DATA_DIR');
    }

    protected function tearDown(): void
    {
        putenv(is_string($this->dataDirectory) ? 'KNOSSOS_DATA_DIR=' . $this->dataDirectory : 'KNOSSOS_DATA_DIR');
        foreach ($this->directories as $directory) {
            $this->removeTempTree($directory);
        }
        parent::tearDown();
    }

    /** A new empty directory, removed again after the test. */
    private function temporaryDirectory(): string
    {
        $directory = self::scratchPath('knossos-stale-active-scan');
        mkdir($directory, 0o777, true);
        $this->directories[] = $directory;

        return $directory;
    }

    public function testAScannedProjectNamesItsActiveSnapshot(): void
    {
        $root = $this->temporaryDirectory();
        mkdir($root . '/.knossos', 0o777, true);
        $database = $root . '/.knossos/knossos.sqlite';
        $pdo = SqliteConnection::open($database);
        (new MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();
        $repository = new SqliteGraphRepository($pdo);
        $projectId = StableId::project('active-scan-' . bin2hex(random_bytes(4)));
        $scanId = StableId::scan($projectId, 'scan-1');
        $repository->saveProject($projectId, 'Active Scan Fixture', (string) realpath($root));
        $repository->createScan($scanId, $projectId, 'full', hash('sha256', 'active-scan'));
        $repository->completeScan($projectId, $scanId);
        $finished = $pdo->query("SELECT finished_at FROM scans WHERE id = '{$scanId}'")?->fetchColumn();

        [$status, $answer] = $this->run_($root, []);

        self::assertSame(0, $status);
        self::assertSame(['status' => 'ok', 'project_id' => $projectId, 'snapshot_id' => $scanId, 'finished_at' => $finished], $answer);
    }

    public function testAPathWithNoDatabaseIsNoneAndCreatesNothing(): void
    {
        $root = $this->temporaryDirectory();
        $database = $root . '/missing/knossos.sqlite';

        [$status, $answer] = $this->run_($root, ['db' => [$database]], $database);

        self::assertSame(0, $status);
        self::assertSame(['status' => 'none'], $answer);
        self::assertFileDoesNotExist($database);
        self::assertDirectoryDoesNotExist($root . '/missing');
    }

    public function testAnUnscannedPathInAnExistingDatabaseIsNone(): void
    {
        $root = $this->temporaryDirectory();
        $database = $root . '/graph.sqlite';
        (new MigrationRunner(SqliteConnection::open($database), self::repositoryRoot() . '/migrations'))->migrate();

        [$status, $answer] = $this->run_($root, ['db' => [$database]], $database);

        self::assertSame(0, $status);
        self::assertSame(['status' => 'none'], $answer);
    }

    public function testAnUnknownOptionIsAnErrorAndExitsZero(): void
    {
        [$status, $answer] = $this->run_($this->temporaryDirectory(), ['bogus' => ['1']]);

        self::assertSame(0, $status);
        self::assertSame(['status' => 'error'], $answer);
    }

    /**
     * The command's exit status and its JSON answer, run on `$path` with `$options` (and `--json`).
     *
     * @param array<string, list<string>> $options
     * @return array{int, mixed}
     */
    private function run_(string $path, array $options, string $databasePath = ':memory:'): array
    {
        $context = new CliCommandContext(new CliOptionParser(), new CliInputLoader(), new RuntimeFactory(self::repositoryRoot()), $databasePath);
        ob_start();
        $status = (new ActiveScanCommand())->run('active-scan', [$path], $options + ['json' => ['1']], $context);
        $output = (string) ob_get_clean();

        return [$status, json_decode($output, true)];
    }
}
