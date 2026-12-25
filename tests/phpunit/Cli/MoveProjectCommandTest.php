<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Cli;

use InvalidArgumentException;
use Knossos\Cli\CliCommandContext;
use Knossos\Cli\CliInputLoader;
use Knossos\Cli\CliOptionParser;
use Knossos\Cli\Command\MaintenanceCommand;
use Knossos\Roots\AllowedRoots;
use Knossos\Roots\RootsFile;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\ProjectScanService;
use Knossos\Store\SqliteGraphRepository;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/** The shell form of a move, the one that may also update the roots file. */
final class MoveProjectCommandTest extends KnossosTestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = self::scratchPath('knossos-stale');
        mkdir($this->tempDir, 0o755, true);
    }

    protected function tearDown(): void
    {
        $this->removeTempTree($this->tempDir);
        parent::tearDown();
    }

    /** Execute moves the note and swaps the grant in the roots file the database uses. */
    #[Group('cli')]
    public function testExecuteMovesNotesAndSwapsTheGrant(): void
    {
        [$context, $oldRoot, $newRoot, $rootsPath] = $this->checkout();
        $pdo = $context->database();
        ob_start();
        $exit = (new MaintenanceCommand())->run('move-project', [$oldRoot, $newRoot], ['execute' => ['true'], 'json' => ['true']], $context);
        ob_end_clean();

        self::assertSame(0, $exit);
        $statement = $pdo->prepare('SELECT COUNT(*) FROM annotations WHERE project_id = :project');
        $statement->execute(['project' => ProjectScanService::projectIdOf((string) realpath($newRoot))]);
        self::assertSame(1, (int) $statement->fetchColumn());
        self::assertSame([(string) realpath($newRoot)], (new RootsFile($rootsPath))->read());
    }

    /** A busy history writer must refuse the move before granting or scanning the new checkout. */
    #[Group('cli')]
    public function testBusyHistoryLeavesBothRegistrationsNotesAndRootsUnchanged(): void
    {
        [$context, $oldRoot, $newRoot, $rootsPath] = $this->checkout();
        $pdo = $context->database();
        $registrations = $pdo->query('SELECT * FROM projects ORDER BY id')->fetchAll();
        $notes = $pdo->query('SELECT * FROM annotations')->fetchAll();
        $grants = file_get_contents($rootsPath);
        $lock = RuntimeFactory::historyIndex($pdo, [])->writerLock(ProjectScanService::projectIdOf($oldRoot));
        self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $error = self::captureThrown(fn() => (new MaintenanceCommand())->run('move-project', [$oldRoot, $newRoot], ['execute' => ['true']], $context), \RuntimeException::class);
            self::assertSame($grants, file_get_contents($rootsPath));
            self::assertSame($registrations, $pdo->query('SELECT * FROM projects ORDER BY id')->fetchAll());
            self::assertSame($notes, $pdo->query('SELECT * FROM annotations')->fetchAll());
            self::assertStringContainsString('Retry the original operation', $error->getMessage());
        } finally {
            fclose($lock);
        }
        ob_start();
        try {
            self::assertSame(0, (new MaintenanceCommand())->run('move-project', [$oldRoot, $newRoot], ['execute' => ['true']], $context));
        } finally {
            ob_end_clean();
        }
        self::assertSame(ProjectScanService::projectIdOf($newRoot), $pdo->query('SELECT project_id FROM annotations')->fetchColumn());
    }

    /** @return array{CliCommandContext, string, string, string} */
    private function checkout(): array
    {
        $context = $this->context();
        $pdo = $context->database();
        $oldRoot = '/nonexistent/knossos-move-cli/project';
        $oldId = StableId::project('root:' . $oldRoot);
        (new SqliteGraphRepository($pdo))->saveProject($oldId, 'project', $oldRoot);
        $pdo->prepare(
            'INSERT INTO annotations(project_id, canonical_name, kind, value, author, created_at, updated_at) ' .
            "VALUES (:project, 'App\\A', 'note', 'v', 'model', '2026-10-01T00:00:00Z', '2026-10-01T00:00:00Z')",
        )->execute(['project' => $oldId]);
        $newRoot = $this->tempDir . '/project';
        mkdir($newRoot . '/src', 0o700, true);
        file_put_contents($newRoot . '/src/A.php', "<?php\nnamespace App;\nfinal class A {}\n");
        $rootsPath = AllowedRoots::defaultConfigPath($context->databasePath());
        (new RootsFile($rootsPath))->write([$oldRoot]);

        return [$context, $oldRoot, $newRoot, $rootsPath];
    }

    /** Without --execute nothing is written, the roots file included. */
    #[Group('cli')]
    public function testThePreviewLeavesTheRootsFileAlone(): void
    {
        $context = $this->context();
        $oldRoot = '/nonexistent/knossos-move-cli/project';
        (new SqliteGraphRepository($context->database()))->saveProject(StableId::project('root:' . $oldRoot), 'project', $oldRoot);
        $rootsPath = AllowedRoots::defaultConfigPath($context->databasePath());
        (new RootsFile($rootsPath))->write([$oldRoot]);

        ob_start();
        (new MaintenanceCommand())->run('move-project', [$oldRoot, $this->tempDir], [], $context);
        $output = (string) ob_get_clean();

        self::assertStringContainsString('Dry run', $output);
        self::assertSame([$oldRoot], (new RootsFile($rootsPath))->read());
    }

    /** Two positionals are required; one is a usage error. */
    #[Group('cli')]
    public function testOneArgumentIsAUsageError(): void
    {
        $error = captureThrows(fn() => (new MaintenanceCommand())->run('move-project', ['/x'], [], $this->context()), InvalidArgumentException::class);

        self::assertStringContainsString('Usage: knossos move-project', $error->getMessage());
    }

    private function context(): CliCommandContext
    {
        return new CliCommandContext(
            new CliOptionParser(),
            new CliInputLoader(),
            new RuntimeFactory(self::repositoryRoot()),
            $this->tempDir . '/knossos.sqlite',
        );
    }
}
