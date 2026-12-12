<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Mcp;

use Knossos\Mcp\ChildProcessScanner;
use Knossos\Mcp\McpServerAssembly;
use Knossos\Mcp\ToolErrorMapper;
use Knossos\Roots\AllowedRoots;
use Knossos\Roots\RootException;
use Knossos\Scan\ScanOptions;
use Knossos\Scan\ScanProcessException;
use Knossos\Store\SqliteConnection;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

/**
 * The server's scans run outside the server: same result, same error codes,
 * none of the memory.
 */
final class ChildProcessScannerTest extends KnossosTestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = self::scratchPath('knossos-stale');
        $this->copyTree(self::repositoryRoot() . '/tests/Fixtures/turn-brief', $this->root);
        mkdir($this->root . '/.data');
    }

    protected function tearDown(): void
    {
        $this->removeTempTree($this->root);
        parent::tearDown();
    }

    /** An installation whose `bin/knossos` runs `$body` instead. */
    private function installation(string $body): string
    {
        $installation = $this->root . '/installation';
        mkdir($installation . '/bin', 0o777, true);
        file_put_contents($installation . '/bin/knossos', "<?php\n" . $body);

        return $installation;
    }

    private function failure(string $body): Throwable
    {
        try {
            (new ChildProcessScanner($this->installation($body), $this->root . '/.data/k.sqlite', new AllowedRoots([$this->root])))->scan($this->root);
        } catch (Throwable $error) {
            return $error;
        }
        self::fail('The scan did not fail.');
    }

    #[Group('mcp')]
    public function testScanProjectPublishesWhatTheServerThenReads(): void
    {
        $database = $this->root . '/.data/k.sqlite';
        $pdo = SqliteConnection::open($database);
        (new \Knossos\Store\MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();
        $tools = (new McpServerAssembly($pdo, self::repositoryRoot(), $database, new AllowedRoots([$this->root])))->tools;

        $result = $tools->call('scan_project', ['path' => $this->root, 'name' => 'child: scan', 'boundaries' => [['name' => 'a:b', 'path_prefix' => 'src']]]);

        self::assertGreaterThan(0, $result->data['files']);
        self::assertSame('child: scan', $pdo->query('SELECT name FROM projects')->fetchColumn());
        $boundaries = $tools->call('list_boundaries', ['project_id' => $result->projectId]);
        self::assertStringContainsString('a:b', (string) json_encode($boundaries->data));
    }

    #[Group('mcp')]
    public function testOptionsReachTheScanProcess(): void
    {
        $seen = $this->root . '/argv.json';
        $installation = $this->installation('file_put_contents(' . var_export($seen, true) . ', json_encode($argv)); exit(1);');
        try {
            (new ChildProcessScanner($installation, $this->root . '/k.sqlite', new AllowedRoots([$this->root])))
                ->scan($this->root, new ScanOptions(maxFiles: 7, explicitBoundaries: [], mode: 'full', startedBy: 'refresh'));
        } catch (ScanProcessException) {
        }
        $argv = json_decode((string) file_get_contents($seen), true);
        foreach (['--started-by=refresh', '--no-enrichers', '--max-files=7', '--mode=full', '--boundaries-json=[]'] as $argument) {
            self::assertTrue(in_array($argument, $argv, true), $argument);
        }
    }

    #[Group('mcp')]
    public function testARootOutsideTheAllowedOnesStartsNoScan(): void
    {
        $started = $this->root . '/started';
        $installation = $this->installation('touch(' . var_export($started, true) . ');');
        $scanner = new ChildProcessScanner($installation, $this->root . '/k.sqlite', new AllowedRoots([$this->root . '/src']));
        self::expectException(RootException::class);
        try {
            $scanner->scan($this->root);
        } finally {
            self::assertSame(false, file_exists($started));
        }
    }

    #[Group('mcp')]
    public function testAFailureKeepsItsCodeAndItsMessage(): void
    {
        $error = $this->failure('fwrite(STDERR, "PHP Warning: noise\nKNOSSOS_SCAN_BUSY: A scan is already running.\n"); exit(2);');
        self::assertSame('KNOSSOS_SCAN_BUSY', ToolErrorMapper::code($error));
        self::assertSame('A scan is already running.', ToolErrorMapper::publicMessage($error));
    }

    #[Group('mcp')]
    public function testAnUnknownFailureWithholdsItsDetail(): void
    {
        $error = $this->failure('exit(9);');
        self::assertSame(ToolErrorMapper::GENERIC_CODE, ToolErrorMapper::code($error));
        self::assertSame('The scan process failed (exit 9).', $error->getMessage());
        self::assertFalse(str_contains(\Knossos\Runtime\ErrorCode::publicMessage($error), 'exit 9'));
    }

    #[Group('mcp')]
    public function testAKilledScanSaysSo(): void
    {
        if (!function_exists('posix_kill')) {
            self::markTestSkipped('ext-posix is not loaded.');
        }
        $error = $this->failure('posix_kill(getmypid(), 15); sleep(5);');
        self::assertSame('KNOSSOS_SCAN_KILLED', ToolErrorMapper::code($error));
        self::assertStringContainsString('signal 15', ToolErrorMapper::publicMessage($error));
    }
}
