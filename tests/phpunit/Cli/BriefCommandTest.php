<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Cli;

use Knossos\Cli\CliCommandContext;
use Knossos\Cli\CliCommandRouter;
use Knossos\Cli\CliHelpRenderer;
use Knossos\Cli\CliInputLoader;
use Knossos\Cli\CliOptionParser;
use Knossos\Cli\Command\BriefCommand;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\ProjectScanService;
use Knossos\Store\MigrationRunner;
use Knossos\Store\SqliteConnection;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertContains;
use function PHPUnit\Framework\assertFalse;
use function PHPUnit\Framework\assertIsList;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertStringContainsString;

use PHPUnit\Framework\Attributes\Group;

/**
 * The two commands a Claude Code mod calls after every turn: both exit 0
 * whatever happens, and a failure is a status in the JSON.
 */
final class BriefCommandTest extends KnossosTestCase
{
    private const TARGET = 'src/Core/Greeter.php';

    private string|false $dataDirectory = false;

    private string|false $allowedRoots = false;

    private string|false $rootsFile = false;

    /** Clears the variables that would redirect the database or the scan roots; restored in tearDown. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->dataDirectory = getenv('KNOSSOS_DATA_DIR');
        $this->allowedRoots = getenv('KNOSSOS_ALLOWED_ROOTS');
        $this->rootsFile = getenv('KNOSSOS_ROOTS_FILE');
        putenv('KNOSSOS_DATA_DIR');
        putenv('KNOSSOS_ALLOWED_ROOTS=' . sys_get_temp_dir());
        putenv('KNOSSOS_ROOTS_FILE');
    }

    protected function tearDown(): void
    {
        putenv(is_string($this->dataDirectory) ? 'KNOSSOS_DATA_DIR=' . $this->dataDirectory : 'KNOSSOS_DATA_DIR');
        putenv(is_string($this->allowedRoots) ? 'KNOSSOS_ALLOWED_ROOTS=' . $this->allowedRoots : 'KNOSSOS_ALLOWED_ROOTS');
        putenv(is_string($this->rootsFile) ? 'KNOSSOS_ROOTS_FILE=' . $this->rootsFile : 'KNOSSOS_ROOTS_FILE');
        parent::tearDown();
    }

    private function context(): CliCommandContext
    {
        return new CliCommandContext(
            new CliOptionParser(),
            new CliInputLoader(),
            new RuntimeFactory(self::repositoryRoot()),
            ':memory:',
        );
    }

    /**
     * Runs one command in process and decodes its JSON output.
     *
     * @param list<string> $positionals
     * @param array<string, list<string>> $options
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function runJson(string $command, array $positionals, array $options, ?CliCommandContext $context = null): array
    {
        ob_start();
        $status = (new BriefCommand())->run($command, $positionals, $options + ['json' => ['true']], $context ?? $this->context());
        $decoded = json_decode((string) ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);

        return [$status, $decoded];
    }

    /**
     * A brief command takes a project id in place of the path, and answers
     * for that project's root. An unknown path still answers `unscanned`,
     * which the pane reads.
     */
    #[Group('cli')]
    public function testADashboardTakesAProjectIdAndAnUnknownPathStaysUnscanned(): void
    {
        $root = $this->scannedFixtureOnDisk();
        // An id is no path to walk up from: the database comes from the data directory.
        $dataDir = getenv('KNOSSOS_DATA_DIR');
        putenv('KNOSSOS_DATA_DIR=' . $root . '/.knossos');
        try {
            $database = $root . '/.knossos/knossos.sqlite';
            $projectId = (string) SqliteConnection::open($database)->query('SELECT id FROM projects')->fetchColumn();
            $unpinned = new CliCommandContext(new CliOptionParser(), new CliInputLoader(), new RuntimeFactory(self::repositoryRoot()), null);
            [, $byId] = $this->runJson('dashboard', [$projectId], [], $unpinned);
            assertSame(['ok', $projectId], [$byId['status'], $byId['project_id'] ?? null]);
            [, $unknown] = $this->runJson('dashboard', ['/nowhere/at/all'], [], $unpinned);
            assertSame('unscanned', $unknown['status']);
        } finally {
            putenv($dataDir === false ? 'KNOSSOS_DATA_DIR' : 'KNOSSOS_DATA_DIR=' . $dataDir);
            $this->removeTempTree($root);
        }
    }

    /** A copy of the fixture scanned into its own on-disk database, with a roots file allowing it. */
    private function scannedFixtureOnDisk(): string
    {
        $root = self::scratchPath('knossos-stale');
        $this->copyTree(self::repositoryRoot() . '/tests/Fixtures/turn-brief', $root);
        file_put_contents($root . '/a, b.php', "<?php\n\ndeclare(strict_types=1);\n\nfinal class Comma {}\n");
        mkdir($root . '/.knossos', 0o777, true);
        file_put_contents(
            $root . '/.knossos/roots.json',
            json_encode(['roots' => [(string) realpath($root)]], JSON_THROW_ON_ERROR),
        );
        $pdo = SqliteConnection::open($root . '/.knossos/knossos.sqlite');
        (new MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();
        (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);
        $this->backdateDirectories($root, 10);

        return $root;
    }

    /** Scans the on-disk fixture again, as `knossos scan` would. */
    private function rescanOnDisk(string $root): void
    {
        $pdo = SqliteConnection::open($root . '/.knossos/knossos.sqlite');
        (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);
    }

    /** A temp directory named so removeTempTree() will accept it. */
    private function temporaryDirectory(): string
    {
        $directory = self::scratchPath('knossos-stale');
        mkdir($directory, 0o777, true);

        return $directory;
    }

    #[Group('cli')]
    public function testCommandIsRoutedAndChecksItsOwnOptions(): void
    {
        $command = new BriefCommand();

        assertSame(true, $command->supports('turn-brief'));
        assertSame(true, $command->supports('dashboard'));
        assertSame(true, $command->supports('component-detail'));
        assertSame(true, $command->supports('file-detail'));
        assertSame(true, $command->supports('rescan'));
        assertSame(true, $command->supports('session-changes'));
        assertSame(true, $command->supports('boundary-couplings'));
        assertSame(false, $command->supports('session-brief'));
        assertSame(false, $command->supports('scan'));
        foreach (['turn-brief', 'rescan', 'dashboard', 'component-detail', 'file-detail', 'session-changes', 'boundary-couplings'] as $name) {
            assertSame([CliOptionParser::ANY], $command->allowedOptions($name));
        }
    }

    /** Through the router, as the binary runs it: an unknown option is an error status, never a non-zero exit. */
    #[Group('cli')]
    public function testAnUnknownOptionIsAnErrorStatusNotAFailure(): void
    {
        $root = $this->scannedFixtureOnDisk();
        $router = new CliCommandRouter(self::repositoryRoot(), new CliOptionParser(), new CliHelpRenderer(), 'test');
        try {
            $known = [
                'turn-brief' => ['files', 'policies', 'no-policies'],
                'dashboard' => ['fan-in-threshold'],
                'component-detail' => [],
                'file-detail' => [],
            ];
            foreach ($known as $command => $own) {
                $positionals = match ($command) {
                    'component-detail' => [$root, 'Greeter'],
                    'file-detail' => [$root . '/src/Core/Greeter.php'],
                    default => [$root],
                };
                ob_start();
                $status = $router->route($command, $positionals, ['bogus' => ['1'], 'json' => ['true']]);
                assertSame(['status' => 'error'], json_decode((string) ob_get_clean(), true), $command);
                assertSame(0, $status, $command);
                // Another command's option is as unknown as a typo.
                $foreign = array_values(array_diff(['files', 'fan-in-threshold'], $own))[0];
                assertSame(['status' => 'error'], $this->runJson($command, $positionals, [$foreign => ['1']])[1], $command);
            }
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('cli')]
    public function testAStrayArgumentIsAnErrorStatus(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            assertSame(['status' => 'error'], $this->runJson('turn-brief', [$root, 'extra'], [])[1]);
            assertSame(['status' => 'error'], $this->runJson('dashboard', [$root, 'extra'], [])[1]);
            assertSame(['status' => 'error'], $this->runJson('component-detail', [$root, 'Greeter', 'extra'], [])[1]);
            assertSame(['status' => 'error'], $this->runJson('file-detail', [$root . '/src/Core/Greeter.php', 'extra'], [])[1]);
            assertSame('ok', $this->runJson('dashboard', [$root], [])[1]['status']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** With no threshold given, a file needs 20 dependent files to enter the fan-in map. */
    #[Group('cli')]
    public function testTheFanInThresholdDefaultsToTwenty(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            $greeter = static fn(array $out): ?int => array_column($out['fan_in'], 'dependent_files', 'path')[self::TARGET] ?? null;
            $existing = (int) $greeter($this->runJson('dashboard', [$root], ['fan-in-threshold' => ['1']])[1]);
            assertSame(true, $existing > 0 && $existing < 20);
            foreach (range(1, 20 - $existing) as $n) {
                file_put_contents($root . '/src/Edge/Extra' . $n . '.php', sprintf(
                    "<?php\n\ndeclare(strict_types=1);\n\nnamespace App;\n\nfinal class Extra%d\n{\n    public function run(): string\n    {\n        return (new \\App\\Greeter())->greet('x');\n    }\n}\n",
                    $n,
                ));
            }
            $this->rescanOnDisk($root);
            assertSame(20, $greeter($this->runJson('dashboard', [$root], [])[1]));
            unlink($root . '/src/Edge/Extra1.php');
            $this->rescanOnDisk($root);
            assertSame(null, $greeter($this->runJson('dashboard', [$root], [])[1]));
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('cli')]
    public function testTurnBriefPrintsTheEnvelopeAsJson(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            [$status, $out] = $this->runJson('turn-brief', [$root], []);
            assertSame(0, $status);
            assertSame('ok', $out['status']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('cli')]
    public function testTurnBriefNeverCreatesADatabase(): void
    {
        $directory = $this->temporaryDirectory();
        try {
            // The dotted form can only come back normalised if the path is resolved.
            [$status, $out] = $this->runJson('turn-brief', [$directory . '/.'], []);
            assertSame(0, $status);
            assertSame('unscanned', $out['status']);
            assertSame(realpath($directory), $out['path']);
            assertFalse(is_dir($directory . '/.knossos'));
        } finally {
            $this->removeTempTree($directory);
        }
    }

    #[Group('cli')]
    public function testDashboardNeverCreatesADatabase(): void
    {
        $directory = $this->temporaryDirectory();
        try {
            [$status, $out] = $this->runJson('dashboard', [$directory], []);
            assertSame(0, $status);
            assertSame('unscanned', $out['status']);
            assertFalse(is_dir($directory . '/.knossos'));
        } finally {
            $this->removeTempTree($directory);
        }
    }

    #[Group('cli')]
    public function testRescanPrintsItsStatusEnvelopeAsJson(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            file_put_contents($root . '/' . self::TARGET, file_get_contents($root . '/' . self::TARGET) . "\n// touched\n");
            [$status, $out] = $this->runJson('rescan', [$root], []);
            assertSame(0, $status);
            assertSame('ok', $out['status']);
            assertSame(realpath($root), $out['project_root']);
            assertSame(true, is_string($out['snapshot_id']));
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A folder to scan, a data directory with no database in it, and the context that points at that database.
     *
     * @return array{0: string, 1: string, 2: string, 3: CliCommandContext}
     */
    private function freshInstall(): array
    {
        $root = $this->temporaryDirectory();
        file_put_contents($root . '/a.php', "<?php\n\ndeclare(strict_types=1);\n\nfinal class Fresh {}\n");
        $data = $this->temporaryDirectory();
        $database = $data . '/knossos.sqlite';
        putenv('KNOSSOS_DATA_DIR=' . $data);
        putenv('KNOSSOS_ALLOWED_ROOTS=' . realpath($root));
        $context = new CliCommandContext(new CliOptionParser(), new CliInputLoader(), new RuntimeFactory(self::repositoryRoot()), $database);

        return [$root, $data, $database, $context];
    }

    #[Group('cli')]
    public function testRescanOfAnExactAllowedRootCreatesTheDatabaseOnAFreshInstall(): void
    {
        [$root, $data, $database, $context] = $this->freshInstall();
        try {
            assertFalse(is_file($database));
            [$status, $out] = $this->runJson('rescan', [$root], [], $context);
            assertSame(0, $status);
            assertSame('ok', $out['status']);
            assertSame(realpath($root), $out['project_root']);
            assertSame(true, is_file($database));
        } finally {
            $this->removeTempTree($root);
            $this->removeTempTree($data);
        }
    }

    /** A database that is no database fails every command; the scan commands say why, and keep it. */
    #[Group('cli')]
    public function testACorruptDatabaseIsAnErrorWithItsReasonAndALogLine(): void
    {
        [$root, $data, $database, $context] = $this->freshInstall();
        try {
            file_put_contents($database, str_repeat('not a database ', 400));
            [$status, $out] = $this->runJson('rescan', [$root], [], $context);

            assertSame(0, $status);
            assertSame('error', $out['status']);
            assertSame(true, is_string($out['reason']) && $out['reason'] !== '');
            $kept = (new \Knossos\Scan\ScanFailureLog(dirname($database) . '/scan-failures.jsonl'))->recent(5);
            assertSame(1, count($kept));
            assertSame('pane', $kept[0]['started_by']);
            assertSame($out['reason'], $kept[0]['message']);
        } finally {
            $this->removeTempTree($root);
            $this->removeTempTree($data);
        }
    }

    #[Group('cli')]
    public function testRescanOfAPathInsideAnAllowedRootStillCreatesNoDatabase(): void
    {
        [$root, $data, $database, $context] = $this->freshInstall();
        mkdir($root . '/sub');
        try {
            [, $out] = $this->runJson('rescan', [$root . '/sub'], [], $context);
            assertSame('unscanned', $out['status']);
            assertFalse(is_file($database));
        } finally {
            $this->removeTempTree($root);
            $this->removeTempTree($data);
        }
    }

    #[Group('cli')]
    public function testAReadOnlyBriefNeverCreatesTheDatabaseEvenForAnExactAllowedRoot(): void
    {
        [$root, $data, $database, $context] = $this->freshInstall();
        try {
            foreach (['dashboard', 'churn', 'branch-diff'] as $command) {
                [, $out] = $this->runJson($command, [$root], [], $context);
                assertSame('unscanned', $out['status'], $command);
            }
            assertFalse(is_file($database));
        } finally {
            $this->removeTempTree($root);
            $this->removeTempTree($data);
        }
    }

    #[Group('cli')]
    public function testRescanNeverCreatesADatabase(): void
    {
        $directory = $this->temporaryDirectory();
        try {
            [$status, $out] = $this->runJson('rescan', [$directory], []);
            assertSame(0, $status);
            assertSame('unscanned', $out['status']);
            assertFalse(is_dir($directory . '/.knossos'));
        } finally {
            $this->removeTempTree($directory);
        }
    }

    /** Only the options the pane passes: a turn brief's are refused, still with exit 0. */
    #[Group('cli')]
    public function testRescanRefusesTheTurnBriefOptions(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            [$status, $out] = $this->runJson('rescan', [$root], ['files' => ['a.php']]);
            assertSame(0, $status);
            assertSame(['status' => 'error'], $out);
            [$status, $out] = $this->runJson('rescan', [$root, 'extra'], []);
            assertSame(0, $status);
            assertSame(['status' => 'error'], $out);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('cli')]
    public function testRepeatedFilesOptionsAreAllPassedThrough(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            // Nothing is edited: only the option can put these two in the list.
            [$status, $out] = $this->runJson('turn-brief', [$root], ['files' => [self::TARGET, 'a, b.php']]);
            assertSame(0, $status);
            assertSame('ok', $out['status']);
            assertContains(self::TARGET, $out['changed_files']);
            assertContains('a, b.php', $out['changed_files']);
            assertSame(2, count($out['changed_files']));
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('cli')]
    public function testNoPoliciesFlagSkipsPolicyEvaluation(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            [, $out] = $this->runJson('turn-brief', [$root], ['no-policies' => ['true']]);
            assertSame('ok', $out['status']);
            assertSame('disabled', $out['policy']['status']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('cli')]
    public function testAMissingPoliciesFileIsAnErrorStatusNotAFailure(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            [$status, $out] = $this->runJson('turn-brief', [$root], ['policies' => [$root . '/absent.json']]);
            assertSame(0, $status);
            assertSame(['status' => 'error'], $out);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('cli')]
    public function testDashboardPrintsTheEnvelopeAsJson(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            [$status, $out] = $this->runJson('dashboard', [$root], ['fan-in-threshold' => ['1']]);
            assertSame(0, $status);
            assertSame('ok', $out['status']);
            assertIsList($out['fan_in']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** The pane asks for every boundary; past the matrix's own cap the option is an error, not a silent cut. */
    #[Group('cli')]
    public function testDashboardTakesHowManyBoundariesTheMatrixHolds(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            [, $one] = $this->runJson('dashboard', [$root], ['boundaries' => ['1']]);
            assertSame(['Core'], $one['boundary_matrix']['boundaries']);
            assertSame(true, $one['presentation']['boundary_matrix.boundaries']['more']);
            assertSame(['status' => 'error'], $this->runJson('dashboard', [$root], ['boundaries' => ['101']])[1]);
            assertSame(['status' => 'error'], $this->runJson('dashboard', [$root], ['boundaries' => ['0']])[1]);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('cli')]
    public function testDashboardRejectsANonNumericThreshold(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            [$status, $out] = $this->runJson('dashboard', [$root], ['fan-in-threshold' => ['abc']]);
            assertSame(0, $status);
            assertSame(['status' => 'error'], $out);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('cli')]
    public function testDashboardThresholdBoundsAreEnforced(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            assertSame(['status' => 'error'], $this->runJson('dashboard', [$root], ['fan-in-threshold' => ['0']])[1]);
            assertSame(['status' => 'error'], $this->runJson('dashboard', [$root], ['fan-in-threshold' => ['100001']])[1]);
            assertSame('ok', $this->runJson('dashboard', [$root], ['fan-in-threshold' => ['100000']])[1]['status']);
            assertSame('ok', $this->runJson('dashboard', [$root], ['fan-in-threshold' => ['1']])[1]['status']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('cli')]
    public function testAFailureWithoutJsonPrintsNothing(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            ob_start();
            $status = (new BriefCommand())->run('dashboard', [$root], ['fan-in-threshold' => ['abc']], $this->context());
            assertSame('', (string) ob_get_clean());
            assertSame(0, $status);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('cli')]
    public function testHelpListsBothCommands(): void
    {
        $stream = fopen('php://memory', 'w+');
        (new CliHelpRenderer($stream))->render();
        rewind($stream);
        $help = (string) stream_get_contents($stream);

        assertStringContainsString('knossos turn-brief [path]', $help);
        assertStringContainsString('knossos dashboard [path]', $help);
        assertStringContainsString('knossos component-detail [path] <name>', $help);
        assertStringContainsString('knossos rescan [path]', $help);
        assertStringContainsString('knossos file-detail <file>', $help);
        assertStringContainsString('knossos boundary-couplings [path] --from=BOUNDARY --to=BOUNDARY', $help);
    }

    /** `session-changes` takes `--since` or `--working-tree`, exactly one: a mistake is an error status, as for any brief command. */
    #[Group('cli')]
    public function testSessionChangesTakesExactlyOneOfSinceAndWorkingTree(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            foreach ([[], ['since' => ['s1'], 'working-tree' => ['true']]] as $options) {
                [$status, $out] = $this->runJson('session-changes', [$root], $options);
                assertSame([0, 'error'], [$status, $out['status']]);
            }
            [$status, $out] = $this->runJson('session-changes', [$root], ['working-tree' => ['true']]);
            assertSame([0, 'no-git', 'HEAD'], [$status, $out['status'], $out['since']]);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** One heat map cell spelled out: both boundaries are required, nothing else is taken, and the answer is JSON. */
    #[Group('cli')]
    public function testBoundaryCouplingsPrintsTheEnvelopeAsJson(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            [$status, $out] = $this->runJson('boundary-couplings', [$root], ['from' => ['Edge'], 'to' => ['Core']]);
            assertSame([0, 'ok', 'Edge', 'Core'], [$status, $out['status'], $out['from'], $out['to']]);
            assertIsList($out['couplings']);
            foreach ([['from' => ['Edge']], ['to' => ['Core']], ['from' => ['Edge'], 'to' => ['Core'], 'since' => ['x']]] as $options) {
                [$status, $out] = $this->runJson('boundary-couplings', [$root], $options);
                assertSame([0, 'error'], [$status, $out['status']]);
            }
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('cli')]
    public function testGraphSearchFileContextAndBranchDiffPrintTheirEnvelopesAsJson(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            [$status, $out] = $this->runJson('graph-search', [$root], ['query' => ['greeter']]);
            assertSame([0, 'ok', 'greeter'], [$status, $out['status'], $out['query']]);
            assertSame('Greeter', $out['results'][0]['name']);
            [$status, $out] = $this->runJson('file-context', [$root . '/src/Core/Greeter.php'], []);
            assertSame([0, 'ok', 'src/Core/Greeter.php'], [$status, $out['status'], $out['file']['path']]);
            // The fixture is no repository: nothing to compare a branch with.
            [$status, $out] = $this->runJson('branch-diff', [$root], []);
            assertSame([0, 'no-git'], [$status, $out['status']]);
            foreach ([['graph-search', [$root], ['since' => ['x']]], ['file-context', [], []], ['file-context', [$root . '/a.php', 'b'], []], ['branch-diff', [$root], ['query' => ['x']]]] as [$command, $positionals, $options]) {
                assertSame([0, ['status' => 'error']], $this->runJson($command, $positionals, $options));
            }
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** Through the router, as the binary runs them: a directory never scanned is unscanned, and no database is created. */
    #[Group('cli')]
    public function testGraphSearchFileContextAndBranchDiffNeverCreateADatabase(): void
    {
        $directory = $this->temporaryDirectory();
        file_put_contents($directory . '/a.php', "<?php\n");
        $router = new CliCommandRouter(self::repositoryRoot(), new CliOptionParser(), new CliHelpRenderer(), 'test');
        try {
            foreach ([['dashboard', [$directory], []], ['graph-search', [$directory], ['query' => ['a']]], ['file-context', [$directory . '/a.php'], []], ['branch-diff', [$directory], []]] as [$command, $positionals, $options]) {
                ob_start();
                $status = $router->route($command, $positionals, $options + ['json' => ['true']]);
                $out = json_decode((string) ob_get_clean(), true);
                assertSame([0, 'unscanned', 2, 'inconclusive', ['missing_graph']], [$status, $out['status'], $out['pane_format'], $out['answer']['state'], $out['answer']['reasons']], $command);
            }
            assertFalse(is_dir($directory . '/.knossos'));
        } finally {
            $this->removeTempTree($directory);
        }
    }

    #[Group('cli')]
    public function testThePanesWiderReadsAndItsNotePrintTheirEnvelopesAsJson(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            [$status, $out] = $this->runJson('churn', [$root], []);
            assertSame([0, 'unreadable', 'absent', null], [$status, $out['status'], $out['history']['state'], $out['commits']]);
            [$status, $out] = $this->runJson('blast-radius', [$root], ['component' => ['App\\Greeter::greet']]);
            assertSame([0, 'ok', 3], [$status, $out['status'], count($out['rings'])]);
            [$status, $out] = $this->runJson('path-between', [$root], ['from' => ['App\\Caller::run'], 'to' => ['App\\Greeter::greet']]);
            assertSame([0, 'ok'], [$status, $out['status']]);
            [$status, $out] = $this->runJson('annotate', [$root], ['component' => ['App\\Greeter'], 'value' => ['a note']]);
            assertSame([0, 'ok', false], [$status, $out['status'], $out['executed']]);
            [$status, $out] = $this->runJson('notes', [$root], ['filter' => ['all'], 'text' => ['x']]);
            assertSame([0, 'ok', ['total' => 0, 'missing' => 0, 'stale' => 0, 'flagged' => 0]], [$status, $out['status'], $out['counts']]);
            [$status, $out] = $this->runJson('note-check', [$root], ['component' => ['App\\Greeter'], 'value' => ['look again']]);
            assertSame([0, 'ok', false], [$status, $out['status'], $out['executed']]);
            [$status, $out] = $this->runJson('note-adopt', [$root], ['component' => ['App\\Greeter']]);
            assertSame([0, 'refused'], [$status, $out['status']]);
            [$status, $out] = $this->runJson('note-move', [$root], ['component' => ['App\\Gone'], 'to' => ['App\\Greeter']]);
            assertSame([0, 'refused'], [$status, $out['status']]);
            // A missing end, an option another command takes, a stray argument: an error status, never a failure.
            foreach ([['blast-radius', [$root], []], ['path-between', [$root], ['from' => ['a']]], ['churn', [$root], ['query' => ['x']]], ['annotate', [$root], ['value' => ['x']]], ['churn', [$root, 'b'], []], ['note-move', [$root], ['component' => ['a']]], ['notes', [$root], ['component' => ['a']]]] as [$command, $positionals, $options]) {
                assertSame([0, ['status' => 'error']], $this->runJson($command, $positionals, $options), $command);
            }
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** Through the router: a directory never scanned is unscanned, and no database is created, not even by a confirmed note. */
    #[Group('cli')]
    public function testThePanesWiderReadsAndItsNoteNeverCreateADatabase(): void
    {
        $directory = $this->temporaryDirectory();
        $router = new CliCommandRouter(self::repositoryRoot(), new CliOptionParser(), new CliHelpRenderer(), 'test');
        try {
            foreach ([['churn', []], ['blast-radius', ['component' => ['A']]], ['path-between', ['from' => ['A'], 'to' => ['B']]], ['annotate', ['component' => ['A'], 'value' => ['x'], 'execute' => ['true']]], ['notes', []], ['note-check', ['component' => ['A'], 'execute' => ['true']]], ['note-adopt', ['component' => ['A'], 'execute' => ['true']]], ['note-move', ['component' => ['A'], 'to' => ['B'], 'execute' => ['true']]]] as [$command, $options]) {
                ob_start();
                $status = $router->route($command, [$directory], $options + ['json' => ['true']]);
                $out = json_decode((string) ob_get_clean(), true);
                assertSame([0, 'unscanned', in_array($command, ['churn', 'blast-radius', 'path-between', 'notes'], true)], [$status, $out['status'], isset($out['pane_format'])], $command);
            }
            assertFalse(is_dir($directory . '/.knossos'));
        } finally {
            $this->removeTempTree($directory);
        }
    }

    #[Group('cli')]
    public function testFileDetailPrintsTheEnvelopeAsJson(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            [$status, $out] = $this->runJson('file-detail', [$root . '/src/Core/Greeter.php'], []);
            assertSame([0, 'ok'], [$status, $out['status']]);
            assertSame('src/Core/Greeter.php', $out['file']['path']);
            // The test imports the class as well as constructing and calling it, so it is the more connected.
            assertSame(['tests/GreeterTest.php', 'src/Edge/Caller.php'], array_column($out['file']['dependents']['items'], 'path'));
            [, $missing] = $this->runJson('file-detail', [$root . '/src/Nope.php'], []);
            assertSame('not-found', $missing['status']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** Through the router, as the binary runs it: the database comes from the file's own path, and a missing one is never created. */
    #[Group('cli')]
    public function testFileDetailNeverCreatesADatabase(): void
    {
        $directory = $this->temporaryDirectory();
        file_put_contents($directory . '/a.php', '<?php
');
        $router = new CliCommandRouter(self::repositoryRoot(), new CliOptionParser(), new CliHelpRenderer(), 'test');
        try {
            ob_start();
            $status = $router->route('file-detail', [$directory . '/a.php'], ['json' => ['true']]);
            $out = json_decode((string) ob_get_clean(), true);
            assertSame(0, $status);
            assertSame('unscanned', $out['status']);
            assertFalse(is_dir($directory . '/.knossos'));
        } finally {
            $this->removeTempTree($directory);
        }
    }

    #[Group('cli')]
    public function testFileDetailWithoutAPathIsAnErrorStatus(): void
    {
        assertSame([0, ['status' => 'error']], $this->runJson('file-detail', [], []));
    }

    #[Group('cli')]
    public function testComponentDetailPrintsTheEnvelopeAsJson(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            [$status, $out] = $this->runJson('component-detail', [$root . '/src', 'Greeter'], []);
            assertSame(0, $status);
            assertSame('ok', $out['status']);
            assertSame('App\Greeter', $out['component']['name']);
            [, $missing] = $this->runJson('component-detail', [$root, 'Nope'], []);
            assertSame('not-found', $missing['status']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('cli')]
    public function testComponentDetailWithOneArgumentReadsTheWorkingDirectory(): void
    {
        $root = $this->scannedFixtureOnDisk();
        $previous = (string) getcwd();
        try {
            chdir($root);
            [$status, $out] = $this->runJson('component-detail', ['Greeter'], []);
            assertSame(0, $status);
            assertSame('ok', $out['status']);
        } finally {
            chdir($previous);
            $this->removeTempTree($root);
        }
    }

    #[Group('cli')]
    public function testComponentDetailNeverCreatesADatabase(): void
    {
        $directory = $this->temporaryDirectory();
        try {
            [$status, $out] = $this->runJson('component-detail', [$directory, 'Greeter'], []);
            assertSame(0, $status);
            assertSame('unscanned', $out['status']);
            assertFalse(is_dir($directory . '/.knossos'));
        } finally {
            $this->removeTempTree($directory);
        }
    }

    #[Group('cli')]
    public function testComponentDetailWithoutANameIsAnErrorStatus(): void
    {
        $root = $this->scannedFixtureOnDisk();
        try {
            assertSame(['status' => 'error'], $this->runJson('component-detail', [], [])[1]);
            assertSame(['status' => 'error'], $this->runJson('component-detail', [$root, '  '], [])[1]);
        } finally {
            $this->removeTempTree($root);
        }
    }
}
