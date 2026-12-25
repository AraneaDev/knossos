<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Git\HistoryIndex;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\ContinuationService;
use Knossos\Query\PaneCommands;
use Knossos\Query\RequestBudget;
use Knossos\Result\Presentation;
use Knossos\Result\ResultEnvelope;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\ProjectScanService;
use Knossos\Store\FolderFactsStore;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/** Exercise both consumers against the same published pointer and graph. */
#[Group('query')]
final class HistoryCoverageTest extends KnossosTestCase
{
    private string $root;
    private string $id;
    private PDO $graph;
    private HistoryIndex $index;

    protected function setUp(): void
    {
        if (self::locateGit() === null) {
            self::markTestSkipped('Git unavailable.');
        }
        $this->root = self::scratchPath('coverage') . '/app';
        mkdir($this->root, 0700, true);
        file_put_contents($this->root . '/A.php', '<?php class Target {}');
        $this->graph = (new RuntimeFactory(self::repositoryRoot()))->database(dirname($this->root) . '/graph.sqlite');
        $this->id = (new ProjectScanService($this->graph, self::repositoryRoot(), [$this->root]))->scan($this->root)->projectId;
        $this->index = RuntimeFactory::historyIndex($this->graph, [$this->root]);
        $this->git('init', '-q');
        $this->git('add', 'A.php');
        $this->git('commit', '-qm', 'first');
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

    /** @return array<string,mixed> */
    private function churn(): array
    {
        return (new PaneCommands($this->graph))->answer('churn', $this->root, static fn(): null => null, static fn(): bool => false);
    }

    private function impact(int $limit = 500, ?HistoryIndex $index = null): ResultEnvelope
    {
        $query = ArchitectureQueryService::forDatabase($this->graph, historyIndex: $index ?? $this->index);
        return $query->services()->changeQueries->changeImpact($this->id, 'Target', 30, $limit, 4, 100, [], 'possible', 2000);
    }

    private function missing(string $state): void
    {
        $pane = $this->churn();
        self::assertSame('inconclusive', $pane['answer']['state']);
        self::assertSame($state, $pane['history']['state']);
        self::assertNull($pane['commits']);
        $impact = $this->impact();
        self::assertSame($state, $impact->data['git']['state']);
        self::assertSame('partial', $impact->answer?->state);
        self::assertNull($impact->historyGeneration);
        self::assertSame('Target', $impact->data['static_impact']['target']['canonical_name']);
        self::assertNull($impact->data['risk_ranking'][0]['change_signals']['commit_count']);
        self::assertSame(5, $impact->data['risk_ranking'][0]['score']);
    }

    public function testBoundaryDiffIsUnknownUntilDeepened(): void
    {
        file_put_contents($this->root . '/B.php', '<?php class Other {}');
        $this->git('add', 'B.php');
        $this->git('commit', '-qm', 'second');
        $origin = $this->root . '-origin';
        rename($this->root, $origin);
        $this->runFixtureCommand(['git', 'clone', '-q', '--depth=1', 'file://' . $origin, $this->root]);
        $this->publish();
        $pane = $this->churn();
        self::assertContains('shallow', $pane['history']['reasons']);
        self::assertSame([], $pane['files']);
        self::assertSame(0, $pane['commits']);
        $signals = $this->impact()->data['risk_ranking'][0]['change_signals'];
        self::assertNull($signals['commit_count']);
        self::assertNull($signals['author_count']);
        self::assertSame(1, $this->index->current($this->id, $this->root)?->offset);

        $this->git('fetch', '-q', '--unshallow', 'origin');
        $this->publish();
        self::assertSame($pane['head'], $this->churn()['head']);
        self::assertSame(2, $this->churn()['commits']);
        self::assertSame(1, $this->impact()->data['risk_ranking'][0]['change_signals']['commit_count']);
    }

    public function testExpiredRecreationSeparatesRanksAndAuthors(): void
    {
        $path = $this->root . '/A.php';
        $source = file_get_contents($path);
        $this->git('rm', 'A.php');
        $this->oldCommit();
        file_put_contents($path, $source . "\n");
        $this->git('add', 'A.php');
        $this->oldCommit();
        file_put_contents($path, $source);
        $this->git('commit', '-qam', 'edit', '--author=Other <other@example.test>');
        $this->publish();
        $pane = $this->churn();
        self::assertSame(2, $pane['commits']);
        self::assertSame(1, $pane['files'][0]['commits']);
        $signals = $this->impact()->data['risk_ranking'][0]['change_signals'];
        self::assertSame(1, $signals['commit_count']);
        self::assertSame(1, $signals['author_count']);
    }

    private function oldCommit(): void
    {
        $this->runFixtureCommand(['env', 'GIT_COMMITTER_DATE=2020-01-01T00:00:00Z', 'git', '-C', $this->root,
            '-c', 'user.name=Private', '-c', 'user.email=private@example.test', '-c', 'commit.gpgsign=false', 'commit', '-qm', 'old']);
    }

    public function testShallowIsNotEmpty(): void
    {
        $this->missing('absent');
        $id = $this->publish();
        $pane = $this->churn();
        self::assertSame('complete', $pane['answer']['state']);
        self::assertSame($id, $pane['history']['generation']);
        self::assertSame(1, $pane['commits']);
        $impact = $this->impact();
        self::assertSame($id, $impact->historyGeneration);
        self::assertSame(1, $impact->data['risk_ranking'][0]['change_signals']['author_count']);
        self::assertStringNotContainsString('private@example.test', serialize($impact));
        self::assertFalse($this->impact(index: RuntimeFactory::historyIndex($this->graph, []))->data['git']['available']);

        // A real, complete 30-day window with one older indexed commit.
        $date = gmdate('c', time() - 31 * 86400);
        $this->runFixtureCommand(['env', 'GIT_COMMITTER_DATE=' . $date, 'git', '-C', $this->root, '-c', 'user.name=Private', '-c', 'user.email=private@example.test', '-c', 'commit.gpgsign=false', 'commit', '--amend', '--no-edit', '--date=' . $date]);
        $this->publish();
        self::assertSame('complete', $this->churn()['answer']['state']);
        self::assertSame(0, $this->churn()['commits']);
        self::assertSame(0, $this->impact()->data['risk_ranking'][0]['change_signals']['commit_count']);
        file_put_contents($this->root . '/.git/shallow', $this->churn()['head'] . "\n");
        $this->publish();
        self::assertSame('inconclusive', $this->churn()['answer']['state']);
        self::assertContains('shallow', $this->churn()['history']['reasons']);
        self::assertNull($this->impact()->data['risk_ranking'][0]['change_signals']['commit_count']);

        // Exercise every nonpublished diagnostic against that same shallow boundary.
        $db = new PDO('sqlite:' . $this->index->path($this->id));
        $db->exec("UPDATE generations SET slot='stage'");
        foreach (['building', 'interrupted', 'capped', 'unavailable'] as $state) {
            $db->prepare('UPDATE generations SET state=?')->execute([$state]);
            $this->missing($state);
        }
        $this->git('commit', '--allow-empty', '-qm', 'new head');
        $this->missing('stale');
        file_put_contents($this->root . '/knossos.json', '{"version":1,"history":{"enabled":false}}');
        $this->missing('disabled');
    }

    public function testProjectIdDoesNotGrantHistoryAccess(): void
    {
        $this->publish();
        $this->withoutAmbientAllowedRoots(function (): void {
            foreach ([['churn'], ['change-impact', 'Target']] as $args) {
                foreach ([$this->id => 'unavailable', $this->root => 'current'] as $target => $state) {
                    [$exit, $stdout, $stderr] = $this->runFixtureCommandOutput([
                        PHP_BINARY, self::repositoryRoot() . '/bin/knossos', $args[0], $target, ...array_slice($args, 1),
                        '--db=' . dirname($this->root) . '/graph.sqlite', '--json',
                    ]);
                    self::assertSame(0, $exit, $stderr);
                    $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
                    self::assertSame($state, ($result['history'] ?? $result['data']['git'])['state']);
                    self::assertStringNotContainsString('private@example.test', $stdout);
                }
            }
        });
    }

    public function testHistoryPageRequiresFreshGrantAndGeneration(): void
    {
        $this->publish();
        $result = $this->impact();
        $preview = $result->with(presentation: ['risk_ranking' => Presentation::list(1, 0)])->withData(['risk_ranking' => []]);
        $pages = new ContinuationService($this->graph);
        $first = $pages->retain('change_impact', [], $result, $preview, $preview, static fn(ResultEnvelope $page): ResultEnvelope => $page, 8192);
        $cursor = $first->nextSteps[0]['args']['cursor'];
        $this->withoutAmbientAllowedRoots(function () use ($cursor): void {
            foreach ([$this->root => 'complete', $this->id => 'inconclusive'] as $target => $state) {
                [$exit, $stdout, $stderr] = $this->runFixtureCommandOutput([
                    PHP_BINARY, self::repositoryRoot() . '/bin/knossos', 'continue-result', $target, $cursor,
                    '--db=' . dirname($this->root) . '/graph.sqlite', '--json',
                ]);
                self::assertSame($state === 'complete' ? 0 : 2, $exit, $stderr);
                self::assertSame($state, json_decode($stdout, true, flags: JSON_THROW_ON_ERROR)['answer']['state']);
            }
        });
        $this->git('commit', '--allow-empty', '-qm', 'next');
        self::assertSame('inconclusive', $pages->resume($this->id, $cursor)->answer?->state);
    }

    public function testGeneratedFileHasUnknownActivity(): void
    {
        file_put_contents($this->root . '/Eligible.php', '<?php class Eligible extends Target {}');
        (new ProjectScanService($this->graph, self::repositoryRoot(), [$this->root]))->scan($this->root);
        file_put_contents($this->root . '/.gitattributes', "A.php linguist-generated\n");
        $this->publish();
        $result = $this->impact();
        $signals = $result->data['risk_ranking'][0]['change_signals'];
        self::assertNull($signals['commit_count']);
        self::assertNull($signals['author_count']);
        self::assertSame('history_excluded', $signals['reason']);
        self::assertSame('Eligible.php', $result->data['risk_ranking'][1]['relative_path']);
        self::assertSame(0, $result->data['risk_ranking'][1]['change_signals']['commit_count']);
        self::assertContains('history_excluded', $result->data['git']['reasons']);
        self::assertSame('partial', $result->answer?->state);
    }

    /** @param list<string> $args @return array<string,mixed> */
    private function cli(array $args, int $bytes): array
    {
        [$exit, $stdout, $stderr] = $this->runFixtureCommandOutput([
            PHP_BINARY, self::repositoryRoot() . '/bin/knossos', ...$args,
            '--db=' . dirname($this->root) . '/graph.sqlite', '--json', '--max-bytes=' . $bytes,
        ]);
        self::assertSame(0, $exit, $stderr . $stdout);
        self::assertLessThanOrEqual($bytes, strlen(trim($stdout)));
        return json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
    }

    public function testReplayHistoryActionsWithOnlyAnExplicitRootGrant(): void
    {
        $source = '<?php ';
        foreach (range(1, 60) as $n) {
            $source .= "class Dependent$n extends Target {}\n";
        }
        file_put_contents($this->root . '/Uses.php', $source);
        (new ProjectScanService($this->graph, self::repositoryRoot(), [$this->root]))->scan($this->root);
        $this->publish();
        $this->withoutAmbientAllowedRoots(function (): void {
            // The grant is this exact CLI target, including its byte cost on every page.
            $target = $this->root . str_repeat('/.', 65);
            $result = $this->cli(['change-impact', $target, 'Target'], 7500);
            for ($i = 0; $i < 3; ++$i) {
                $action = array_column($result['actions'], null, 'section')['risk_ranking'] ?? null;
                self::assertNotNull($action, json_encode($result, JSON_THROW_ON_ERROR));
                self::assertSame($target, $action['args']['project_id']);
                $result = $this->cli([str_replace('_', '-', $action['tool']), ...array_values($action['args'])], 2000);
                self::assertNotEmpty($result['data']['rows']);
            }
        });
    }

    public function testWindowAndCommitCaps(): void
    {
        file_put_contents($this->root . '/A.php', "\n", FILE_APPEND);
        $this->git('commit', '-qam', 'second');
        file_put_contents($this->root . '/knossos.json', '{"version":1,"history":{"days":4}}');
        $this->publish();
        $pane = $this->churn();
        self::assertSame('partial', $pane['answer']['state']);
        self::assertSame(30, $pane['history']['requested_days']);
        self::assertSame(4, $pane['history']['covered_days']);
        self::assertSame(2, $pane['files'][0]['commits']);
        $impact = $this->impact(1);
        self::assertContains('commit_limit', $impact->data['git']['reasons']);
        self::assertSame(1, $impact->data['risk_ranking'][0]['change_signals']['commit_count']);
        self::assertSame(9, $impact->data['risk_ranking'][0]['score']);
    }

    public function testDisabledHidesSavedCompanions(): void
    {
        $store = new FolderFactsStore($this->graph);
        $store->saveCompanions($this->id, 'abc', 'ok', ['' => [['path' => 'A.php', 'commits' => 6, 'of' => 6]]]);
        $query = ArchitectureQueryService::forDatabase($this->graph)->services()->creationBriefQueries;
        self::assertNotEmpty($query->creationBrief($this->id, 'B.php')->data['goes_with']);
        file_put_contents($this->root . '/knossos.json', '{"version":1,"history":{"enabled":false}}');
        self::assertSame([], $query->creationBrief($this->id, 'B.php')->data['goes_with']);
        self::assertNotEmpty($store->companionsOf($this->id, ''));
    }
}
