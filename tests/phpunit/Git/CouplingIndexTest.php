<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Git;

use Knossos\Git\CouplingIndex;
use Knossos\Git\GitOutputLimitExceeded;
use Knossos\Git\GitProcessRunner;
use Knossos\Git\HistoryGeneration;
use Knossos\Git\HistoryIndex;
use Knossos\Query\RequestBudget;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('git')]
final class CouplingIndexTest extends KnossosTestCase
{
    private string $repo;
    private HistoryIndex $index;
    private int $revision = 0;

    protected function setUp(): void
    {
        if (self::locateGit() === null) {
            self::markTestSkipped('Git unavailable.');
        }
        $this->repo = self::scratchPath('coupling');
        mkdir($this->repo);
        $this->git('init', '-q', '-b', 'main');
        // Publish multi-commit fixtures with the large-project chunk before testing pair eligibility.
        $this->index = new HistoryIndex(self::scratchPath('history'), [$this->repo], sourceFiles: 300);
    }

    /** The file is named after the project id, which was once its whole hash. */
    public function testAFileNamedAfterTheFormerIdIsTakenOver(): void
    {
        $this->edit('A');
        $former = StableId::seed('root:' . realpath($this->repo));
        $this->index->refresh($former, $this->repo, self::budget());
        self::assertFileExists($this->index->path($former));

        $id = StableId::short($former);
        self::assertSame('current', $this->index->refresh($id, $this->repo, self::budget())->state);
        self::assertFileExists($this->index->path($id));
        self::assertFileDoesNotExist($this->index->path($former));
    }

    public function testPairEligibleDenominators(): void
    {
        $this->edit('A', 'B', 'C');
        $this->edit('A', 'B', 'C');
        $this->edit('A', 'B');
        $this->edit('A');
        $this->edit('A');
        $this->edit('A');
        $this->edit('B');
        $this->edit('B');
        $view = $this->view();
        self::assertSame(['B' => 5, 'A' => 6, 'C' => 2], $view->activity(0)['counts']);
        $answer = $this->related($view);
        self::assertSame([], $answer['reasons']);
        self::assertSame(8, $answer['commits_examined']);
        self::assertSame([[
            'path' => 'B', 'seed_commits' => 6, 'related_commits' => 5,
            'shared_commits' => 3, 'union_commits' => 8, 'score' => 3 / 8,
        ]], $answer['related']);
        $reverse = $this->related($view, 'B')['related'][0];
        self::assertSame('A', $reverse['path']);
        self::assertSame(5, $reverse['seed_commits']);
        self::assertSame(6, $reverse['related_commits']);
        self::assertSame(3 / 8, $reverse['score']);
    }

    public function testBulkAfterFilteringAndFormattingPerPathPreserveChurn(): void
    {
        $this->edit('A', 'B');
        $this->edit('A', 'B');
        file_put_contents($this->repo . '/.gitattributes', "generated generated\n");
        $extra = array_map(strval(...), range(1, 48));
        $this->edit('A', 'B', 'generated', ...$extra);
        $this->edit('A', 'B', 'other', ...$extra);
        file_put_contents($this->repo . '/A', " A  4 \n");
        $this->edit('B');
        $view = $this->view();
        self::assertSame(5, $view->activity(0)['counts']['A']);
        self::assertSame(5, $view->activity(0)['counts']['B']);
        $answer = $this->related($view);
        self::assertSame(['bulk_commits' => 1, 'formatting_edits' => 1, 'unclassified_edits' => 0], $answer['exclusions']);
        self::assertSame(3, $answer['seed_commits']);
        self::assertSame(4, $answer['related'][0]['related_commits']);
        self::assertSame(0.75, $answer['related'][0]['score']);
    }

    public function testFormattingOnlyCommitAtEitherEndOfComparison(): void
    {
        $this->edit('A', 'B');
        $this->edit('A', 'B');
        foreach (['A', 'B'] as $path) {
            file_put_contents($this->repo . '/' . $path, "  $path  2 \n");
        }
        $this->git('commit', '-qam', 'format');
        $answer = $this->related($this->view());
        self::assertSame(2, $answer['seed_commits']);
        self::assertSame(2, $answer['exclusions']['formatting_edits']);
        self::assertSame([], $answer['related']);
        foreach (['A', 'B'] as $path) {
            file_put_contents($this->repo . '/' . $path, "$path 2\n");
        }
        $this->git('commit', '-qam', 'format again');
        $this->edit('A', 'B');
        $answer = $this->related($this->view());
        self::assertSame(4, $answer['exclusions']['formatting_edits']);
        self::assertSame(3, $answer['related'][0]['shared_commits']);
        self::assertSame([], $answer['reasons']);
    }

    public function testRenameAndWindowAcrossAnExpiredTransition(): void
    {
        $this->edit('A', 'old');
        $this->edit('A', 'old');
        $this->edit('A', 'old');
        $this->view();
        $this->git('mv', 'old', 'B');
        $this->runFixtureCommand(['env', 'GIT_COMMITTER_DATE=2020-01-01T00:00:00Z', 'git', '-C', $this->repo,
            '-c', 'user.name=Tester', '-c', 'user.email=test@example.test', '-c', 'commit.gpgsign=false', 'commit', '-qm', 'rename']);
        $this->edit('old');
        $view = $this->view();
        $answer = $this->related($view, 'A', 366);
        self::assertContains('window_limit', $answer['reasons']);
        self::assertSame(365, $answer['covered_days']);
        self::assertSame(['B'], array_column($answer['related'], 'path'));
        self::assertSame(1.0, $answer['related'][0]['score']);
        self::assertSame(1, $this->related($view, 'old')['seed_commits']);
    }

    public function testScoreThenSharedThenLiteralPath(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->edit('A', '2', '10', 'B', 'C');
        }
        $this->edit('A', 'B', 'C');
        $this->edit('A', 'C');
        $this->edit('A');
        $this->edit('B');
        $this->edit('B');
        $pairs = $this->related($this->view())['related'];
        self::assertSame(['C', 'B', '10', '2'], array_column($pairs, 'path'));
        self::assertSame([5 / 6, 0.5, 0.5, 0.5], array_column($pairs, 'score'));
    }

    public function testSpentAndMidReadBudgetsDiscardAllPairs(): void
    {
        $this->edit('A', 'B');
        $this->edit('A', 'B');
        $this->edit('A', 'B');
        $view = $this->view();
        $ticks = 0;
        $clock = static function () use (&$ticks): int {
            return ++$ticks > 8 ? 4_000_000_000 : 0;
        };
        $cut = (new CouplingIndex())->related($view, 'A', 30, RequestBudget::start(3000, $clock));
        self::assertContains('time_limit', $cut['reasons']);
        self::assertNull($cut['commits_examined']);
        self::assertSame([], $cut['related']);
        $spent = self::budget();
        $spent->charge('paths', $spent->allowance('paths'));
        $answer = (new CouplingIndex())->related($view, 'A', 30, $spent);
        self::assertContains('path_limit', $answer['reasons']);
        self::assertNull($answer['seed_commits']);
        self::assertSame([], $answer['related']);
    }

    public function testShallowBoundaryDoesNotSupplyThirdSharedCommit(): void
    {
        $this->edit('A', 'B');
        $this->edit('A', 'B');
        $this->edit('A', 'B');
        $this->view();
        [, $boundary] = $this->runFixtureCommandOutput(['git', '-C', $this->repo, 'rev-parse', 'HEAD~2']);
        file_put_contents($this->repo . '/.git/shallow', $boundary);
        $answer = $this->related($this->view());
        self::assertSame(['shallow'], $answer['reasons']);
        self::assertSame(2, $answer['seed_commits']);
        self::assertSame([], $answer['related']);
        unlink($this->repo . '/.git/shallow');
        self::assertSame(3, $this->related($this->view())['related'][0]['shared_commits']);
    }

    public function testUnclassifiedEditSurvivesRecreationOnlyInWindowCoverage(): void
    {
        $this->edit('A', 'B');
        file_put_contents($this->repo . '/B', "old\0binary");
        $this->edit('A');
        $this->git('rm', 'B');
        $this->git('commit', '-qm', 'delete');
        $this->edit('A', 'B');
        $this->edit('A', 'B');
        $answer = $this->related($this->view(), 'B');
        self::assertSame(2, $answer['seed_commits']);
        self::assertSame([], $answer['related']);
        self::assertSame(1, $answer['exclusions']['unclassified_edits']);
        self::assertContains('unclassified', $answer['reasons']);
    }

    public function testUnclassifiedComparisonAndInterruptedReadsAreVisible(): void
    {
        $this->edit('A', 'B');
        $this->edit('A', 'B');
        $this->edit('A', 'B');
        $runner = new RecordingGitRunner(static function (array $command): string {
            if (in_array('--numstat', $command, true)) {
                throw new GitOutputLimitExceeded('comparison capped');
            }
            return (new GitProcessRunner(262144))->run($command, 500, 'history');
        });
        $this->index = new HistoryIndex(self::scratchPath('limited'), [$this->repo], runner: $runner);
        $view = $this->view();
        $answer = $this->related($view);
        self::assertSame(4, $answer['exclusions']['unclassified_edits']);
        self::assertContains('unclassified', $answer['reasons']);
        self::assertSame(3, $answer['related'][0]['shared_commits']);
        $cut = (new CouplingIndex())->related($view, 'A', 30, RequestBudget::start(0, static fn(): int => 0));
        self::assertFalse($cut['available']);
        self::assertContains('time_limit', $cut['reasons']);
        self::assertNull($cut['seed_commits']);
        self::assertSame([], $cut['related']);
        $this->edit('A');
        self::assertFalse($this->related($view)['available']);
        self::assertSame([], $this->related(new HistoryGeneration('building', ['capped']))['related']);
    }

    /** @return array<string,mixed> */
    private function related(HistoryGeneration $view, string $path = 'A', int $days = 30): array
    {
        return (new CouplingIndex())->related($view, $path, $days, self::budget());
    }

    private function view(): HistoryGeneration
    {
        $view = $this->index->refresh('p', $this->repo, self::budget());
        self::assertSame('current', $view->state);
        return $view;
    }

    private static function budget(): RequestBudget
    {
        return RequestBudget::start(3000, static fn(): int => hrtime(true));
    }

    private function edit(string ...$paths): void
    {
        ++$this->revision;
        foreach ($paths as $path) {
            file_put_contents($this->repo . '/' . $path, $path . ' ' . $this->revision . "\n");
        }
        $this->git('add', '--', ...$paths);
        $this->git('commit', '-qam', 'change');
    }

    private function git(string ...$args): void
    {
        [$exit, , $error] = $this->runFixtureCommandOutput([
            'git', '-C', $this->repo, '-c', 'user.name=Tester', '-c', 'user.email=test@example.test', '-c', 'commit.gpgsign=false', ...$args,
        ]);
        self::assertSame(0, $exit, $error);
    }
}
