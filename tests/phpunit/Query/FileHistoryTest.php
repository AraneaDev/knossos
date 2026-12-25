<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use InvalidArgumentException;
use Knossos\Git\HistoryIndex;
use Knossos\Maintenance\DatabaseMaintenanceService;
use Knossos\Mcp\ResultEnricher;
use Knossos\Mcp\ToolService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\RequestBudget;
use Knossos\Result\ResultEnvelope;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/** Historical associations are independent of every structural conclusion. */
#[Group('query')]
final class FileHistoryTest extends KnossosTestCase
{
    private string $root;
    private string $id;
    private string $baseline;
    private HistoryIndex $index;
    private ArchitectureQueryService $queries;
    private ToolService $tools;

    protected function setUp(): void
    {
        if (self::locateGit() === null) {
            self::markTestSkipped('Git unavailable.');
        }
        $this->root = self::scratchPath('history') . '/app';
        mkdir($this->root . '/core', 0700, true);
        mkdir($this->root . '/edge');
        file_put_contents($this->root . '/knossos.json', '{"version":1,"history":{"days":4},"boundaries":[{"name":"Core","path_prefix":"core/"},{"name":"Edge","path_prefix":"edge/"}],"policies":[{"id":"alone","from_boundary":"Core","deny_targets":["Edge"]}]}');
        $this->git('init', '-q');
        $db = dirname($this->root) . '/graph.sqlite';
        $graph = (new RuntimeFactory(self::repositoryRoot()))->database($db);
        $scanner = new ProjectScanService($graph, self::repositoryRoot(), [$this->root]);
        for ($i = 1; $i <= 3; ++$i) {
            file_put_contents($this->root . '/core/A.php', "<?php class First { const N = $i; }");
            file_put_contents($this->root . '/edge/B.php', "<?php class Second { const N = $i; }");
            file_put_contents($this->root . '/edge/C.txt', (string) $i);
            $this->git('add', 'core', 'edge');
            $this->git('commit', '-qm', 'private message');
            if ($i === 1) {
                $this->baseline = $scanner->scan($this->root)->snapshotId;
            }
        }
        $this->id = $scanner->scan($this->root)->projectId;
        $this->index = RuntimeFactory::historyIndex($graph, [$this->root]);
        $this->queries = ArchitectureQueryService::forDatabase($graph, historyIndex: $this->index);
        $this->tools = new ToolService($scanner, $this->queries, new DatabaseMaintenanceService($graph, $db), new ResultEnricher($this->queries->services()->stalenessProbe));
    }

    private function git(string ...$args): void
    {
        $this->runFixtureCommand(['git', '-C', $this->root, '-c', 'user.name=Private', '-c', 'user.email=private@example.test', '-c', 'commit.gpgsign=false', ...$args]);
    }

    private function publish(): string
    {
        $view = $this->index->refresh($this->id, $this->root, RequestBudget::start(3000, static fn(): int => hrtime(true)));
        self::assertSame('current', $view->state);
        self::assertNotNull($view->id);
        return $view->id;
    }

    /** @param array<string,mixed> $args */
    private function history(array $args = []): ResultEnvelope
    {
        return $this->tools->call('file_history', $args + ['project_id' => $this->id, 'path' => './core/A.php', 'refresh_if_stale' => false]);
    }

    /** @return list<mixed> */
    private function structural(): array
    {
        $q = $this->queries->services();
        $flow = $q->flowQueries->explainFlow($this->id, 'First', 'Second');
        self::assertSame('complete', $flow->answer?->state);
        return [
            $flow->data['paths'],
            $q->cycleQueries->dependencyCycles($this->id)->data['cycles'],
            array_column($q->untestedQueries->untested($this->id)->data['files'], 'path'),
            $q->policyQueries->checkArchitecture($this->id, null)->data['violations'],
            $q->gateQueries->qualityGate($this->id, $this->baseline, ['new_cycles' => 0])->data['passed'],
        ];
    }

    public function testHistoricalOnlyPair(): void
    {
        $before = $this->structural();
        self::assertSame([[], [], ['core/A.php', 'edge/B.php'], [], true], $before);
        $generation = $this->publish();
        $result = $this->history();
        self::assertSame($before, $this->structural());
        self::assertSame('complete', $result->answer?->state);
        self::assertSame($generation, $result->data['history']['generation']);
        self::assertSame(4, $result->data['history']['requested_days']);
        self::assertSame('core/A.php', $result->data['path']);
        self::assertSame(3, $result->data['activity']['commit_count']);
        self::assertSame(1, $result->data['activity']['author_count']);
        self::assertNotNull($result->data['activity']['last_changed_at']);
        self::assertSame(['edge/B.php', 'edge/C.txt'], array_column($result->data['related'], 'path'));
        self::assertSame(['edge/B.php', 3, 3, 3, 3, 1.0], array_values($result->data['related'][0]));
        self::assertStringNotContainsString('private', strtolower(json_encode($result, JSON_THROW_ON_ERROR)));
    }

    public function testCoverageAndGeneration(): void
    {
        self::assertSame('inconclusive', $this->history()->answer?->state);
        $this->publish();
        $result = $this->history(['days' => 3650, 'limit' => 1, 'response_profile' => 'minimal']);
        self::assertSame('partial', $result->answer?->state);
        self::assertSame(4, $result->data['history']['covered_days']);
        self::assertSame(['window_limit'], $result->answer->reasons);
        self::assertSame(2, $result->presentation['related']['found']);
        self::assertSame(1, $result->presentation['related']['shown']);
        $action = array_column($result->nextSteps, null, 'section')['related'];
        self::assertSame('edge/C.txt', $this->tools->call('continue_result', $action['args'])->data['rows'][0]['path']);
        $this->git('commit', '--allow-empty', '-qm', 'changed');
        $this->publish();
        self::assertSame('inconclusive', $this->tools->call('continue_result', $action['args'])->answer?->state);
        file_put_contents($this->root . '/.gitattributes', "core/A.php linguist-generated\n");
        $this->publish();
        $excluded = $this->history();
        self::assertContains('history_excluded', $excluded->answer->reasons ?? []);
        self::assertNull($excluded->data['activity']['commit_count']);
        self::assertNull($excluded->data['history']['seed_commits']);
    }

    /** Following a ranked path must select exactly the name returned by Git. */
    public function testLiteralPathsRoundTripThroughBothReaders(): void
    {
        $names = ['pair.txt', 'pair.txt ', "pair.txt\n", " pair.txt\t"];
        foreach (range(1, 6) as $round) {
            foreach ($names as $index => $name) {
                if ($round <= 3 + $index) {
                    file_put_contents($this->root . '/' . $name, "change $round");
                }
            }
            $this->git('add', '.');
            $this->git('commit', '-qm', 'change');
        }
        $this->publish();
        $ranked = $this->history(['path' => $names[0]])->data['related'];
        self::assertSame(array_slice($names, 1), array_column($ranked, 'path'));
        foreach ([$names[0], ...array_column($ranked, 'path')] as $index => $name) {
            $mcp = $this->history(['path' => $name]);
            [$exit, $stdout, $stderr] = $this->runFixtureCommandOutput([
                PHP_BINARY, self::repositoryRoot() . '/bin/knossos', 'file-history', $this->root, $this->root . '/' . $name,
                '--db=' . dirname($this->root) . '/graph.sqlite', '--json',
            ]);
            self::assertSame(0, $exit, $stderr);
            $cli = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            $pane = $this->pane('file-detail', '--history-file=' . $name);
            self::assertSame('not-found', $pane['status']);
            self::assertSame('inconclusive', $pane['sections']['file']['state']);
            foreach ([$mcp->data, $cli['data'], $pane['historical']] as $data) {
                self::assertSame($name, $data['path']);
                self::assertSame(3 + $index, $data['activity']['commit_count']);
                self::assertSame(3 + $index, $data['history']['seed_commits']);
                self::assertNotContains($name, array_column($data['related'], 'path'));
            }
        }
        [$exit, $stdout] = $this->runFixtureCommandOutput([
            PHP_BINARY, self::repositoryRoot() . '/bin/knossos', 'file-history', $this->root, 'pair.txt ',
            '--db=' . dirname($this->root) . '/graph.sqlite',
        ]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('"pair.txt "', $stdout);
        self::assertStringContainsString('"pair.txt\n"', $stdout);
    }

    public function testExcludedAndUnsupportedNamesNeverAliasAnEligibleFile(): void
    {
        file_put_contents($this->root . '/core/A.php ', 'generated');
        file_put_contents($this->root . '/.gitattributes', "\"core/A.php \" linguist-generated\n");
        $this->publish();
        file_put_contents($this->root . '/core\\A.php', 'untracked');
        assertThrows(fn() => $this->history(['path' => 'core\\A.php']), InvalidArgumentException::class);
        [$exit, , $error] = $this->runFixtureCommandOutput([
            PHP_BINARY, self::repositoryRoot() . '/bin/knossos', 'file-history', $this->root, "../escape\nforged line",
            '--db=' . dirname($this->root) . '/graph.sqlite',
        ]);
        self::assertSame(2, $exit);
        self::assertStringNotContainsString("\nforged line", $error);
        $excluded = $this->history(['path' => 'core/A.php ']);
        self::assertSame('inconclusive', $excluded->answer?->state);
        self::assertContains('history_excluded', $excluded->answer->reasons);
        self::assertNull($excluded->data['activity']['commit_count']);
        self::assertSame(3, $this->history()->data['activity']['commit_count']);
    }

    public function testPathAndBounds(): void
    {
        $this->publish();
        symlink(dirname($this->root) . '/graph.sqlite', $this->root . '/escape');
        self::assertSame('core/A.php', $this->history(['path' => $this->root . '/core/A.php'])->data['path']);
        foreach ([['days' => null], ['limit' => null], ['days' => 0], ['days' => 3651], ['days' => '1'], ['limit' => 0], ['limit' => 101], ['unknown' => true], ['path' => '../graph.sqlite'], ['path' => '/etc/passwd'], ['path' => "core/A.php\0"], ['path' => 'escape'], ['path' => 'missing']] as $invalid) {
            assertThrows(fn() => $this->history($invalid), InvalidArgumentException::class);
        }
    }

    /** @return array<string,mixed> */
    private function pane(string $command, string ...$args): array
    {
        [$exit, $stdout, $stderr] = $this->runFixtureCommandOutput([
            PHP_BINARY, self::repositoryRoot() . '/bin/knossos', $command, $this->root,
            '--json', '--db=' . dirname($this->root) . '/graph.sqlite', ...$args,
        ]);
        self::assertSame(0, $exit, $stderr);
        return json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
    }

    public function testPaneHistoryStaysOutsideStructuralTotals(): void
    {
        $read = fn(): array => $this->pane('file-detail', '--history-file=core/A.php');
        $before = $read();
        self::assertSame('ok', $before['status']);
        self::assertNull($before['historical']['activity']['commit_count']);
        self::assertSame('inconclusive', $before['sections']['history']['state']);
        $this->publish();
        $after = $read();
        self::assertSame($before['file'], $after['file']);
        self::assertSame(0, $after['file']['dependents']['count']);
        self::assertSame(0, $after['file']['uses']['count']);
        self::assertSame(['edge/B.php', 'edge/C.txt'], array_column($after['historical']['related'], 'path'));
        self::assertSame('error', $this->pane('file-detail', '--history-file=../outside')['status']);
    }

    public function testPageThroughByteCutsAndPreviewLimits(): void
    {
        $paths = [];
        for ($i = 1; $i <= 3; ++$i) {
            file_put_contents($this->root . '/core/A.php', "\n// $i", FILE_APPEND);
            foreach (range(1, 25) as $n) {
                $path = sprintf('edge/pair-%02d.txt', $n);
                $paths[$path] = $path;
                file_put_contents($this->root . '/' . $path, (string) $i);
            }
            $this->git('add', 'core', 'edge');
            $this->git('commit', '-qm', 'more pairs');
        }
        $this->publish();
        $expected = ['edge/B.php', 'edge/C.txt', ...array_values($paths)];
        $detail = $this->pane('file-detail', '--history-file=core/A.php');
        self::assertSame('ok', $detail['status']);
        $seen = array_column($detail['historical']['related'], 'path');
        $cursor = $detail['historical']['next'];
        self::assertCount(5, $seen);
        while ($cursor !== null && count($seen) < 30) {
            $page = $this->pane('pane-page', '--history', '--cursor=' . $cursor);
            self::assertSame('ok', $page['status']);
            self::assertSame(count($seen), $page['offset']);
            array_push($seen, ...array_column($page['rows'], 'path'));
            $cursor = $page['next'];
        }
        self::assertSame($expected, $seen);
        $first = '--cursor=' . $detail['historical']['next'];
        self::assertSame('error', $this->pane('pane-page', $first)['status']);
        $this->git('commit', '--allow-empty', '-qm', 'retire generation');
        self::assertSame('error', $this->pane('pane-page', '--history', $first)['status']);
        $this->publish();
        $full = $this->history(['response_profile' => 'full']);
        self::assertSame(20, $full->presentation['related']['shown']);
        $page = $this->history(['response_profile' => 'detailed', 'max_bytes' => 2000, 'limit' => 100]);
        $seen = [];
        for ($i = 0; $i <= count($expected); ++$i) {
            self::assertLessThanOrEqual(2000, $page->meta['result_bytes']);
            $rows = $page->data['related'] ?? $page->data['rows'];
            foreach ($rows as $row) {
                self::assertSame(6, $row['seed_commits']);
                self::assertSame(0.5, $row['score']);
                $seen[] = $row['path'];
            }
            $action = array_column($page->nextSteps, null, 'section')['related'] ?? null;
            if ($action === null) {
                break;
            }
            $page = $this->tools->call('continue_result', $action['args'] + ['response_profile' => 'minimal']);
        }
        self::assertSame($expected, $seen);
    }

    public function testOnlyCompleteHistorySupportsZero(): void
    {
        file_put_contents($this->root . '/empty.txt', 'untracked');
        $this->publish();
        $complete = $this->history(['path' => 'empty.txt']);
        self::assertSame('complete', $complete->answer?->state);
        self::assertSame(0, $complete->data['activity']['commit_count']);
        $limited = $this->history(['path' => 'empty.txt', 'days' => 5]);
        self::assertSame('inconclusive', $limited->answer?->state);
        self::assertNull($limited->data['activity']['commit_count']);
        self::assertNull($limited->data['history']['seed_commits']);
        $this->git('commit', '--allow-empty', '-qm', 'changed');
        $stale = $this->history();
        self::assertSame('stale', $stale->data['history']['state']);
        self::assertNull($stale->data['history']['generation']);
        self::assertNull($stale->data['activity']['commit_count']);
    }

    public function testTextIncludesPathsAndLimitations(): void
    {
        foreach (range(1, 51) as $n) {
            file_put_contents($this->root . "/edge/bulk$n.txt", 'bulk');
        }
        $this->git('add', 'edge');
        $this->git('commit', '-qm', 'bulk');
        $this->publish();
        [$exit, $stdout, $stderr] = $this->runFixtureCommandOutput([
            PHP_BINARY, self::repositoryRoot() . '/bin/knossos', 'file-history', $this->root, 'core/A.php',
            '--days=5', '--db=' . dirname($this->root) . '/graph.sqlite',
        ]);
        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('edge/B.php', $stdout);
        self::assertStringContainsString('3/3', $stdout);
        self::assertStringContainsString('window_limit', $stdout);
        self::assertStringContainsString('1 author ', $stdout);
        self::assertStringNotContainsString('1 bulk commits', $stdout);
        self::assertStringContainsString('1 bulk commit ', $stdout);
    }

    public function testExplicitRootContinuation(): void
    {
        $this->publish();
        $this->withoutAmbientAllowedRoots(function (): void {
            [$exit, $stdout, $stderr] = $this->runFixtureCommandOutput([
                PHP_BINARY, self::repositoryRoot() . '/bin/knossos', 'file-history', $this->id, 'core/A.php',
                '--db=' . dirname($this->root) . '/graph.sqlite', '--json',
            ]);
            self::assertSame(0, $exit, $stderr);
            $denied = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('inconclusive', $denied['answer']['state']);
            self::assertNull($denied['data']['activity']['commit_count']);
            $target = $this->root . '/.';
            $args = ['file-history', $target, 'core/A.php', '--days=4', '--limit=1'];
            foreach (['related', 'rows'] as $section) {
                [$exit, $stdout, $stderr] = $this->runFixtureCommandOutput([
                    PHP_BINARY, self::repositoryRoot() . '/bin/knossos', ...$args,
                    '--db=' . dirname($this->root) . '/graph.sqlite', '--json', '--response-profile=minimal',
                ]);
                self::assertSame(0, $exit, $stderr . $stdout);
                self::assertLessThanOrEqual(2000, strlen(trim($stdout)));
                $page = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
                self::assertSame($section === 'related' ? 'edge/B.php' : 'edge/C.txt', $page['data'][$section][0]['path']);
                if ($section === 'related') {
                    self::assertContains('related', array_column($page['actions'], 'section'), $stdout);
                    $action = array_column($page['actions'], null, 'section')['related'];
                    self::assertSame($target, $action['args']['project_id']);
                    $args = ['continue-result', ...array_values($action['args'])];
                }
            }
        });
    }
}
