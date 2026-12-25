<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Git;

use Knossos\Configuration\ProjectConfiguration;
use Knossos\Git\GitOutputLimitExceeded;
use Knossos\Git\GitProcessRunner;
use Knossos\Git\GitTimeout;
use Knossos\Git\HistoryIndex;
use Knossos\Git\HistoryReader;
use Knossos\Query\RequestBudget;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('git')]
final class HistoryReaderTest extends KnossosTestCase
{
    private string $repo;
    private string $root;

    protected function setUp(): void
    {
        if (self::locateGit() === null) {
            self::markTestSkipped('Git unavailable.');
        }
        $this->repo = self::scratchPath('history-reader');
        $this->root = $this->repo . '/nested';
        mkdir($this->root, 0700, true);
        $this->git('init', '-q', '-b', 'main');
    }


    public function testOnlyReachableProjectChanges(): void
    {
        $odd = "Ü\tx\ny.php";
        file_put_contents($this->repo . '/outside.php', 'outside');
        file_put_contents($this->root . '/.gitattributes', "*.g.php linguist-generated\nkeep.g.php -linguist-generated\n");
        file_put_contents($this->root . '/.gitignore', "ignored.php\n");
        foreach ([$odd, 'ignored.php', 'skip.php', 'gen.g.php', 'keep.g.php', 'split.php'] as $name) {
            file_put_contents($this->root . '/' . $name, 'source marker ' . $name);
        }
        $first = $this->commit();
        $this->git('switch', '-qc', 'feature');
        rename($this->root . '/' . $odd, $this->root . '/renamed.php');
        $rename = $this->commit();
        $this->git('switch', '-q', 'main');
        rename($this->root . '/split.php', $this->root . '/a.php');
        copy($this->root . '/a.php', $this->root . '/b.php');
        $split = $this->commit();
        $this->git('merge', '--no-ff', '-m', 'merge', 'feature');
        unlink($this->root . '/renamed.php');
        $delete = $this->commit();
        file_put_contents($this->root . '/renamed.php', 'new life');
        $head = $this->commit();
        file_put_contents($this->root . '/later.php', 'after captured head');
        $this->commit();

        $this->git('config', 'log.showRoot', 'false');
        $config = new ProjectConfiguration(ignores: ['skip.php']);
        $reader = new HistoryReader($config);
        $rows = iterator_to_array($reader->read($this->root, $head, null, 0, self::budget()));
        self::assertSame([], $reader->reasons());
        self::assertCount(5, $rows);
        $byId = array_column($rows, 'changes', 'commitId');
        self::assertSame(['.gitattributes', '.gitignore', 'keep.g.php', 'split.php', $odd], array_column($byId[$first], 'path'));
        self::assertSame([['path' => 'renamed.php', 'kind' => 'R', 'from' => $odd]], $byId[$rename]);
        self::assertSame('D', $byId[$delete][0]['kind']);
        self::assertSame('A', $byId[$head][0]['kind']);
        self::assertEqualsCanonicalizing(['a.php', 'b.php', 'split.php'], array_column($byId[$split], 'path'));
        self::assertSame([null, null, null], array_column($byId[$split], 'from'));
        self::assertSame('D', array_column($byId[$split], 'kind', 'path')['split.php']);
        self::assertCount(1, array_unique(array_column($rows, 'authorKey')));
        self::assertSame((int) $this->git('show', '-s', '--format=%ct', $head), $rows[0]->timestamp);
        foreach (['private@example.test', 'Raw Author', 'message marker', 'source marker'] as $secret) {
            self::assertStringNotContainsString($secret, json_encode($rows, JSON_THROW_ON_ERROR));
        }
        $other = iterator_to_array((new HistoryReader())->read($this->repo, $head, null, 0, self::budget()));
        self::assertNotSame($rows[0]->authorKey, $other[0]->authorKey);
        $partial = iterator_to_array((new HistoryReader($config))->read($this->root, $head, $delete, 0, self::budget()));
        self::assertEquals([$rows[0]], $partial);
        $resume = new HistoryReader($config, offset: 2);
        self::assertEquals(array_slice($rows, 2), iterator_to_array($resume->read($this->root, $head, null, 0, self::budget())));
        self::assertSame(5, $resume->offset());
    }

    public function testFingerprintTracksWorktreeFiltersAndShallowCoverage(): void
    {
        file_put_contents($this->root . '/x.php', 'source');
        $head = $this->commit();
        $reader = new HistoryReader();
        $original = $reader->fingerprint($this->root, self::budget());
        self::assertSame($original, $reader->fingerprint($this->root, self::budget()));
        file_put_contents($this->root . '/.gitignore', "y.php\n");
        $ignored = $reader->fingerprint($this->root, self::budget());
        self::assertNotSame($original, $ignored);
        file_put_contents($this->repo . '/.gitattributes', "*.php generated=true\n");
        $generated = $reader->fingerprint($this->root, self::budget());
        self::assertNotSame($ignored, $generated);
        file_put_contents($this->repo . '/.gitattributes', "*.php linguist-generated\n");
        self::assertNotSame($generated, $reader->fingerprint($this->root, self::budget()));
        file_put_contents($this->repo . '/.git/shallow', $head . "\n");
        self::assertSame([], iterator_to_array($reader->read($this->root, $head, null, 0, self::budget())));
        self::assertSame(['shallow'], $reader->reasons());
    }

    public function testNoWorkWhenDisabledInvalidOrExpired(): void
    {
        $runner = new RecordingGitRunner();
        $config = new ProjectConfiguration(historyEnabled: false);
        $reader = new HistoryReader($config, runner: $runner);
        self::assertSame($config->historyFingerprint(), $reader->fingerprint($this->root, self::budget()));
        $sha = str_repeat('a', 40);
        self::assertSame([], iterator_to_array($reader->read($this->root, $sha, null, 0, self::budget())));
        self::assertSame(['disabled'], $reader->reasons());
        self::assertSame(['a.php' => true], $reader->excluded($this->root, ['a.php'], self::budget()));
        $reader = new HistoryReader(runner: $runner);
        self::assertSame([], iterator_to_array($reader->read($this->root, $sha, '--all', 0, self::budget())));
        self::assertSame(['unreadable'], $reader->reasons());
        self::assertSame([], iterator_to_array($reader->read($this->root, $sha, null, 0, RequestBudget::start(1, static fn(): int => 2_000_000, 0))));
        self::assertSame(['capped'], $reader->reasons());
        self::assertSame([], $runner->commands);
    }

    public function testLimitsAndFailuresNeverLookLikeCompleteEmptyHistory(): void
    {
        $runner = new RecordingGitRunner(static fn(): never => throw new GitOutputLimitExceeded('too much'));
        $reader = new HistoryReader(runner: $runner);
        $sha = str_repeat('a', 40);
        self::assertSame([], iterator_to_array($reader->read($this->root, $sha, null, 0, self::budget())));
        self::assertSame(['capped'], $reader->reasons());
        self::assertLessThanOrEqual(500, $runner->timeouts[0]);
        $reader = new HistoryReader();
        self::assertSame([], iterator_to_array($reader->read($this->root, $sha, null, 0, self::budget())));
        self::assertSame(['unreadable'], $reader->reasons());
    }

    public function testPaginationAndResumeIncludeOlderCommitsOnce(): void
    {
        $ids = [];
        for ($i = 0; $i < 130; ++$i) {
            file_put_contents($this->root . '/123', (string) $i);
            $ids[] = $this->commit();
        }
        $head = $ids[129];
        $reader = new HistoryReader(sourceFiles: 300);
        $rows = iterator_to_array($reader->read($this->root, $head, null, 0, self::budget()));
        self::assertSame([], $reader->reasons());
        self::assertSame(array_reverse($ids), array_column($rows, 'commitId'));
        self::assertSame(130, $reader->offset());
        self::assertSame('123', $rows[0]->changes[0]['path']);
        self::assertSame([], iterator_to_array($reader->read($this->root, $head, null, time() + 86400, self::budget())));
        self::assertSame([], $reader->reasons());
    }

    public function testRenameCrossingFilterBoundaryAndCopyBreakContinuity(): void
    {
        file_put_contents($this->root . '/original', 'distinct text');
        $base = $this->commit();
        copy($this->root . '/original', $this->root . '/copy');
        $copy = $this->commit();
        rename($this->root . '/copy', $this->root . '/hidden');
        $out = $this->commit();
        rename($this->root . '/hidden', $this->root . '/visible');
        $head = $this->commit();
        $reader = new HistoryReader(new ProjectConfiguration(ignores: ['hidden']));
        $rows = iterator_to_array($reader->read($this->root, $head, $base, 0, self::budget()));
        self::assertSame([], $reader->reasons());
        $changes = array_column($rows, 'changes', 'commitId');
        self::assertSame([['path' => 'copy', 'kind' => 'C', 'from' => null]], $changes[$copy]);
        self::assertSame([['path' => 'copy', 'kind' => 'D', 'from' => null]], $changes[$out]);
        self::assertSame([['path' => 'visible', 'kind' => 'A', 'from' => null]], $changes[$head]);
    }

    public function testRenameVerificationResumesAtTheFirstUncheckedCommit(): void
    {
        file_put_contents($this->root . '/initial', str_repeat("stable line\n", 50));
        $ids = [$this->commit()];
        $previous = 'initial';
        foreach (['first', 'second', 'third'] as $name) {
            rename($this->root . '/' . $previous, $this->root . '/' . $name);
            file_put_contents($this->root . '/' . $name, "$name\n", FILE_APPEND);
            $ids[] = $this->commit();
            $previous = $name;
        }

        $remaining = 40;
        $runner = new RecordingGitRunner(static function (array $command) use (&$remaining): string {
            // Each simulated check takes 25 ms of a 40 ms verification allowance.
            if (in_array('--find-copies-harder', $command, true) && ($remaining -= 25) < 0) {
                throw new GitTimeout('combined cost exceeds the batch');
            }
            return (new GitProcessRunner(262144))->run($command, 500, 'history');
        });
        $index = new HistoryIndex(self::scratchPath('rename-resume'), [$this->root], runner: $runner);
        foreach ([1, 2, 4] as $batch => $offset) {
            $remaining = 40;
            $view = $index->refresh('p', $this->root, self::budget());
            self::assertSame($offset, $view->offset);
            self::assertContains('--skip=' . $batch, $runner->commandsWith('log')[$batch]);
            self::assertContains($ids[3 - $batch], $runner->commandsWith('--find-copies-harder')[2 * $batch]);
            if ($offset < 4) {
                self::assertSame('building', $view->state);
                self::assertNull($index->current('p', $this->root));
            }
        }
        self::assertSame('current', $view->state);
        self::assertSame(['third' => 4], $view->activity(0)['counts']);
        self::assertSame(array_reverse($ids), array_column(iterator_to_array($view->records()), 'commit_id'));
    }

    public function testTimeLimitResumesAfterLastYieldIncludingHiddenCommits(): void
    {
        file_put_contents($this->root . '/old.php', 'first');
        $old = $this->commit();
        file_put_contents($this->root . '/new.php', 'second');
        $new = $this->commit();
        file_put_contents($this->root . '/ignored.php', 'last');
        $head = $this->commit();
        $config = new ProjectConfiguration(ignores: ['ignored.php']);
        $reader = new HistoryReader($config);
        $clock = 0;
        $budget = RequestBudget::start(5000, static function () use (&$clock): int {
            return $clock;
        });
        $seen = [];
        foreach ($reader->read($this->root, $head, null, 0, $budget) as $record) {
            $seen[] = $record->commitId;
            $clock = 5_000_000_000;
        }
        self::assertSame([$new], $seen);
        self::assertSame(['capped'], $reader->reasons());
        self::assertSame(2, $reader->offset());
        $resume = new HistoryReader($config, offset: $reader->offset());
        $rest = iterator_to_array($resume->read($this->root, $head, null, 0, self::budget()));
        self::assertSame([$old], array_column($rest, 'commitId'));
        self::assertSame([], $resume->reasons());
    }

    public function testMalformedLogOrAttributeDataStopsAtTheLastWholePage(): void
    {
        $sha = str_repeat('a', 40);
        foreach (['bad header', '../escaped', 'missing attributes'] as $path) {
            $runner = new RecordingGitRunner(static function (array $command) use ($sha, $path): string {
                if (in_array('rev-parse', $command, true)) {
                    return "false\n";
                }
                if (!in_array('log', $command, true)) {
                    return '';
                }
                if ($path === 'bad header') {
                    return 'incomplete';
                }
                return "\0H\x1f" . $sha . "\x1f123\x1fprivate@example.test\0\n:100644 100644 $sha $sha M\0$path\0";
            });
            $reader = new HistoryReader(runner: $runner);
            self::assertSame([], iterator_to_array($reader->read($this->root, $sha, null, 0, self::budget())));
            self::assertSame(['unreadable'], $reader->reasons());
            self::assertSame(0, $reader->offset());
            $command = $runner->commandsWith('log')[0];
            self::assertContains('--no-ext-diff', $command);
            self::assertContains('--no-textconv', $command);
            self::assertContains('--no-replace-objects', $command);
        }
    }

    public function testNestedBuildOutputTracksManifestRootsInTheFingerprint(): void
    {
        $app = $this->root . '/packages/app';
        mkdir($app . '/dist', 0700, true);
        file_put_contents($app . '/dist/out.js', 'compiled');
        $head = $this->commit();
        $reader = new HistoryReader();
        $first = $reader->fingerprint($this->root, self::budget());
        $rows = iterator_to_array($reader->read($this->root, $head, null, 0, self::budget()));
        self::assertSame('packages/app/dist/out.js', $rows[0]->changes[0]['path']);

        file_put_contents($app . '/package.json', '{}');
        self::assertSame([], iterator_to_array($reader->read($this->root, $head, null, 0, self::budget())));
        self::assertSame([], $reader->reasons());
        self::assertNotSame($first, $reader->fingerprint($this->root, self::budget()));

        $this->git('add', 'nested/packages/app/package.json');
        unlink($app . '/package.json');
        self::assertSame($first, $reader->fingerprint($this->root, self::budget()));
        self::assertEquals($rows, iterator_to_array($reader->read($this->root, $head, null, 0, self::budget())));
    }

    public function testManifestScopeDoesNotFollowSymlinksOrDependOnAbsoluteWorktreePaths(): void
    {
        $other = $this->repo . '/other';
        mkdir($other);
        $reader = new HistoryReader();
        foreach ([$this->root, $other] as $dir) {
            file_put_contents($dir . '/.gitattributes', "*.g.php generated\n");
        }
        $scope = $reader->fingerprint($this->root, self::budget());
        self::assertSame($scope, $reader->fingerprint($other, self::budget()));
        mkdir($this->root . '/app');
        file_put_contents($this->root . '/app/package.json', '{}');
        $this->git('add', 'nested/app/package.json');
        rename($this->root . '/app', $this->repo . '/outside');
        symlink($this->repo . '/outside', $this->root . '/app');
        self::assertSame($scope, $reader->fingerprint($this->root, self::budget()));
    }

    public function testAttributeCaseSettingInvalidatesReuseAndResume(): void
    {
        file_put_contents($this->root . '/.gitattributes', "*.php generated\n");
        $base = $this->commit();
        foreach (['first', 'second', 'third'] as $contents) {
            file_put_contents($this->root . '/UPPER.PHP', $contents);
            $head = $this->commit();
        }
        $this->git('config', 'core.ignoreCase', 'false');
        $reader = new HistoryReader();
        $resume = new HistoryReader(offset: 1);
        $scope = $reader->fingerprint($this->root, self::budget());
        self::assertSame($scope, $resume->fingerprint($this->root, self::budget()));
        self::assertCount(3, iterator_to_array($reader->read($this->root, $head, $base, 0, self::budget())));
        self::assertCount(2, iterator_to_array($resume->read($this->root, $head, $base, 0, self::budget())));

        $this->git('config', 'core.ignoreCase', 'true');
        self::assertNotSame($scope, $reader->fingerprint($this->root, self::budget()));
        self::assertNotSame($scope, $resume->fingerprint($this->root, self::budget()));
        self::assertSame([], iterator_to_array($reader->read($this->root, $head, $base, 0, self::budget())));
        self::assertSame([], $reader->reasons());
    }

    private static function budget(): RequestBudget
    {
        return RequestBudget::start(5000, static fn(): int => hrtime(true));
    }

    private function commit(): string
    {
        $this->git('add', '-f', '.');
        $this->git('commit', '-qm', 'message marker');
        return $this->git('rev-parse', 'HEAD');
    }

    private function git(string ...$args): string
    {
        [$exit, $stdout, $stderr] = $this->runFixtureCommandOutput([
            'git', '-C', $this->repo, '-c', 'user.name=Raw Author', '-c', 'user.email=private@example.test', '-c', 'commit.gpgsign=false', ...$args,
        ]);
        if ($exit !== 0) {
            self::fail($stderr);
        }
        return trim($stdout);
    }
}
