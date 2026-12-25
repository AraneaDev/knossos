<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Cli;

use InvalidArgumentException;
use Knossos\Cli\CliCommandContext;
use Knossos\Cli\CliInputLoader;
use Knossos\Cli\CliOptionParser;
use Knossos\Cli\Command\BriefCommand;
use Knossos\Cli\Command\HistoryCommand;
use Knossos\Cli\Command\QueryCommand;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/** Follow a single worktree from structural scan through publication, rendering and retirement. */
#[Group('cli')]
final class HistoryWorkflowTest extends KnossosTestCase
{
    private string $root;
    private string $db;
    private int $warmers = 0;

    /** @var array<string,string> */
    private array $gitEnvironment = [];

    protected function setUp(): void
    {
        $base = self::scratchDirectory();
        $this->root = $base . '/app';
        $this->db = $base . '/graph.sqlite';
        mkdir($this->root . '/tests', 0700, true);

        // A hook can export repository paths that override even git -C.
        foreach (getenv() as $name => $value) {
            if (str_starts_with($name, 'GIT_')) {
                $this->gitEnvironment[$name] = $value;
                self::assertTrue(putenv($name));
            }
        }
        self::assertTrue(putenv('GIT_CONFIG_NOSYSTEM=1'));
        self::assertTrue(putenv('GIT_CONFIG_GLOBAL=/dev/null'));
    }

    protected function tearDown(): void
    {
        putenv('GIT_CONFIG_NOSYSTEM');
        putenv('GIT_CONFIG_GLOBAL');
        foreach ($this->gitEnvironment as $name => $value) {
            putenv("$name=$value");
        }
    }

    private function git(string ...$args): void
    {
        $this->runFixtureCommand(['git', '-C', $this->root, '-c', 'user.name=Private', '-c', 'user.email=a@example.test', '-c', 'commit.gpgsign=false', ...$args]);
    }

    private function scan(): string
    {
        $pdo = (new RuntimeFactory(self::repositoryRoot()))->database($this->db);
        return (new ProjectScanService($pdo, self::repositoryRoot(), [$this->root]))->scan($this->root)->projectId;
    }

    /**
     * @param list<string> $args
     * @param array<string,list<string>> $options
     */
    private function commandOutput(string $command, array $args, array $options = []): string
    {
        $context = new CliCommandContext(new CliOptionParser(), new CliInputLoader(), new RuntimeFactory(self::repositoryRoot()), $this->db);
        $handler = match ($command) {
            'history-refresh' => new HistoryCommand(function (): bool {
                ++$this->warmers;
                return true;
            }),
            'file-detail', 'pane-page', 'branch-diff' => new BriefCommand(),
            default => new QueryCommand(),
        };
        ob_start();
        try {
            $exit = $handler->run($command, $args, $options + ['db' => [$this->db]], $context);
            $text = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit, $text);
        return $text;
    }

    /**
     * @param array<string,list<string>> $options
     * @return array<string,mixed>
     */
    private function report(string $command, array $options = []): array
    {
        return json_decode($this->commandOutput($command, [$this->root], ['json' => ['']] + $options), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testSchedulingRefusesMissingUntrackedDisabledAndMalformedProjects(): void
    {
        self::assertSame('no_database', $this->report('history-refresh')['status']);
        self::assertFileDoesNotExist($this->db);
        file_put_contents($this->root . '/knossos.json', '{"version":1,"history":{"enabled":false}}');
        $id = $this->scan();
        self::assertSame(['project_id' => $id, 'status' => 'disabled'], $this->report('history-refresh'));
        self::assertSame("History: unavailable.\n", $this->commandOutput('history-refresh', [$this->root . '/tests']));
        file_put_contents($this->root . '/knossos.json', '{');
        self::assertSame(['project_id' => $id, 'status' => 'unavailable'], $this->report('history-refresh'));
        $this->expectException(InvalidArgumentException::class);
        $this->commandOutput('history-refresh', []);
    }

    /** A watcher refreshes the history every few seconds: only what changes an answer is worth a warmer. */
    public function testAWarmerStartsOnlyWhenTheHistoryChangesAnAnswer(): void
    {
        if (self::locateGit() === null) {
            self::markTestSkipped('Git unavailable.');
        }
        self::assertTrue(putenv('KNOSSOS_NO_WARM'));
        try {
            $this->git('init', '-q');
            file_put_contents($this->root . '/Target.php', '<?php class Target {}');
            $this->git('add', '.');
            $this->git('commit', '-qm', 'one');
            $id = $this->scan();
            $refresh = fn(): array => $this->report('history-refresh', ['foreground' => ['']]);
            $first = $refresh();
            self::assertSame(['current', 1], [$first['status'], $this->warmers]);
            $context = new CliCommandContext(new CliOptionParser(), new CliInputLoader(), new RuntimeFactory(self::repositoryRoot()), $this->db);
            self::assertTrue($context->queries('warm-metrics', $this->root)->services()->storedHealth->warm($id));

            $refresh();
            self::assertSame(1, $this->warmers, 'nothing changed');

            $this->git('commit', '--allow-empty', '-qm', 'two');
            self::assertNotSame($first['generation'], $refresh()['generation']);
            self::assertSame(1, $this->warmers, 'a new history with the same changes per file ranks the same');

            file_put_contents($this->root . '/Target.php', '<?php class Target { }');
            $this->git('commit', '-qam', 'three');
            $refresh();
            self::assertSame(2, $this->warmers);
        } finally {
            putenv('KNOSSOS_NO_WARM=1');
        }
    }

    public function testBranchDiffKeepsComparisonAndFileCountsSeparate(): void
    {
        if (self::locateGit() === null) {
            self::markTestSkipped('Git unavailable.');
        }
        $this->git('init', '-q', '-b', 'main');
        file_put_contents($this->root . '/Base.php', '<?php class Base {}');
        $this->git('add', '.');
        $this->git('commit', '-qm', 'base');
        $this->scan();
        $this->git('checkout', '-qb', 'feature');
        file_put_contents($this->root . '/Derived.php', '<?php class Derived extends Base {}');
        $this->git('add', '.');
        $this->git('commit', '-qm', 'derived');
        $this->scan();
        $diff = $this->report('branch-diff');
        self::assertSame('ok', $diff['status']);
        self::assertSame('complete', $diff['sections']['comparison']['state']);
        self::assertSame('complete', $diff['sections']['files']['state']);
        self::assertSame(['found' => 1, 'shown' => 1, 'more' => false], $diff['presentation']['files.items']);
        self::assertSame('Derived.php', $diff['files']['items'][0]['path']);
    }

    public function testRecommendationsAndHistoryPagesFollowOnePublication(): void
    {
        if (self::locateGit() === null) {
            self::markTestSkipped('Git unavailable.');
        }
        $this->git('init', '-q');
        file_put_contents($this->root . '/knossos.json', '{"version":1,"history":{"days":4}}');
        for ($i = 1; $i <= 3; ++$i) {
            file_put_contents($this->root . '/Target.php', "<?php class Target { static function go(): int { return $i; } }");
            file_put_contents($this->root . '/tests/GoTest.php', "<?php class GoTest extends \\PHPUnit\\Framework\\TestCase { public function testGo() { Target::go(); } const N = $i; }");
            foreach (range(1, 6) as $n) {
                file_put_contents($this->root . "/lead$n.txt", (string) $i);
            }
            $this->git('add', '.');
            $this->git('commit', '-qm', 'Private subject');
        }
        file_put_contents($this->root . '/Unused.php', '<?php class Unused {}');
        $id = $this->scan();
        $published = $this->report('history-refresh', ['foreground' => ['']]);
        self::assertSame('current', $published['status']);
        self::assertSame($id, $published['project_id']);
        $history = $this->commandOutput('file-history', [$this->root, 'Target.php'], ['days' => ['5']]);
        self::assertStringContainsString('window_limit', $history);
        self::assertStringContainsString('"Target.php"  1 author  latest', $history);
        self::assertStringContainsString('"lead1.txt"  3/3 shared (1.000)', $history);
        self::assertStringNotContainsString('Private', $history);
        $tests = $this->commandOutput('test-impact', [$this->root, 'Target.php']);
        self::assertStringContainsString('"tests/GoTest.php":1  structural', $tests);
        self::assertStringContainsString('3/3 shared with "Target.php" over 4 days', $tests);
        self::assertStringNotContainsString('lead1.txt', $tests);
        self::assertStringContainsString('Unused.php', $this->commandOutput('untested-code', [$this->root]));
        self::assertStringContainsString('direct_reference', $this->commandOutput('list-usages', [$this->root, 'Target::go']));
        self::assertStringContainsString('Selection: ancestor', $this->commandOutput('list-projects', [], ['path' => [$this->root . '/tests']]));
        $detail = $this->report('file-detail', ['history-file' => ['Target.php']]);
        self::assertSame('complete', $detail['sections']['file']['state']);
        self::assertSame($published['generation'], $detail['historical']['history']['generation']);
        self::assertSame(['found' => 7, 'shown' => 5, 'more' => true], $detail['presentation']['history']);
        $options = ['cursor' => [$detail['historical']['next']]];
        self::assertSame('error', $this->report('pane-page', $options)['status']);
        $options['history'] = [''];
        $page = $this->report('pane-page', $options);
        self::assertSame(5, $page['offset']);
        self::assertNull($page['next']);
        self::assertSame(['lead6.txt', 'tests/GoTest.php'], array_column($page['rows'], 'path'));
        $this->git('commit', '--allow-empty', '-qm', 'advance');
        self::assertSame('continuation_unavailable', $this->report('pane-page', $options)['reason']);
    }
}
