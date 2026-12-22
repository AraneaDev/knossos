<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Git;

use Knossos\Git\CouplingIndex;
use Knossos\Git\GitOutputLimitExceeded;
use Knossos\Git\GitProcessRunner;
use Knossos\Git\GitTimeout;
use Knossos\Git\HistoryGeneration;
use Knossos\Git\HistoryIndex;
use Knossos\Query\RequestBudget;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

#[Group('git')]
final class HistoryIndexTest extends KnossosTestCase
{
    private string $repo;
    private string $data;
    private int $now;
    private int $sourceFiles = 0;
    private HistoryIndex $index;

    protected function setUp(): void
    {
        if (self::locateGit() === null) {
            self::markTestSkipped('Git unavailable.');
        }
        $this->repo = self::scratchPath('history-worktree');
        $this->data = self::scratchPath('history-data');
        mkdir($this->repo);
        mkdir($this->data);
        $this->git('init', '-q', '-b', 'main');
        $this->commit('a');
        $this->now = time();
        $this->index = $this->index();
    }

    public function testIncrementalEqualsCleanRebuild(): void
    {
        $base = $this->compare()->head;
        $second = $this->commit('b');
        $runner = $this->runner();
        $this->compare($this->index($runner));
        self::assertContains($base . '..' . $second, $runner->commandsWith('log')[0]);
        $this->git('switch', '-qc', 'feature', $base);
        $this->commit('c');
        $this->compare();
        $this->git('rebase', 'main');
        $this->compare();
        $this->git('reset', '--hard', $second);
        $this->compare();
        $this->git('switch', 'main');
        $head = $this->commit('d');
        file_put_contents($this->repo . '/.git/shallow', $second . "\n");
        self::assertSame(['shallow'], $this->compare()->reasons);
        file_put_contents($this->repo . '/.git/shallow', $base . "\n");
        self::assertSame($head, $this->compare()->head);
        unlink($this->repo . '/.git/shallow');
        self::assertSame([], $this->compare()->reasons);
        file_put_contents($this->repo . '/.gitattributes', "a generated\n");
        self::assertCount(2, iterator_to_array($this->compare()->records()));
        $this->now += 366 * 86400;
        self::assertSame([], iterator_to_array($this->compare()->records()));
    }

    public function testIndexChecksChangedCopySourcesAndPreservesOnlyUnambiguousMoves(): void
    {
        foreach (['unchanged', 'edited', 'move', 'split'] as $name) {
            file_put_contents($this->repo . '/' . $name, str_repeat("$name content line\n", 30));
        }
        $this->git('add', '.');
        $this->git('commit', '-qm', 'sources');
        $runner = $this->runner();
        $index = $this->index($runner);
        self::assertSame('current', $this->refresh($index)->state);

        copy($this->repo . '/unchanged', $this->repo . '/exact');
        copy($this->repo . '/unchanged', $this->repo . '/modified');
        copy($this->repo . '/edited', $this->repo . '/duplicate');
        rename($this->repo . '/move', $this->repo . '/moved');
        rename($this->repo . '/split', $this->repo . '/left');
        copy($this->repo . '/left', $this->repo . '/right');
        foreach (['modified', 'edited', 'moved', 'right'] as $name) {
            file_put_contents($this->repo . '/' . $name, "extra line\n", FILE_APPEND);
        }
        $this->git('add', '.');
        $this->git('commit', '-qm', 'copies and moves');
        $generation = $this->compare($index);
        $rows = array_filter(iterator_to_array($generation->records()), static fn(array $row): bool => $row['commit_id'] === $generation->head);
        $kinds = array_column($rows, 'kind', 'path');
        self::assertSame('R', $kinds['moved']);
        self::assertSame(['moved' => 'move'], array_filter(array_column($rows, 'from_path', 'path')));
        self::assertSame('D', $kinds['split']);
        self::assertSame('C', $kinds['duplicate']);
        self::assertSame('A', $kinds['exact']);
        self::assertSame('A', $kinds['modified']);
        self::assertContains('--max-count=64', $runner->commandsWith('log')[1]);
        self::assertCount(2, $runner->commandsWith('log'));
        foreach ($runner->commandsWith('log') as $command) {
            self::assertContains('--find-copies', $command);
            self::assertNotContains('--find-copies-harder', $command);
        }
    }

    public function testUnchangedTemplateWinsOverSimilarDeletedFile(): void
    {
        $text = str_repeat("common template line\n", 30);
        file_put_contents($this->repo . '/template', $text);
        file_put_contents($this->repo . '/old', $text . "customization\n");
        $this->git('add', '.');
        $this->git('commit', '-qm', 'sources');
        $this->refresh();
        unlink($this->repo . '/old');
        copy($this->repo . '/template', $this->repo . '/new');
        $this->git('add', '.');
        $this->git('commit', '-qm', 'replace with a copy');

        $limited = $this->runner(static function (array $command): void {
            if (in_array('--find-copies-harder', $command, true)) {
                throw new GitTimeout('rename comparison timed out');
            }
        });
        self::assertSame('capped', $this->refresh($this->index($limited))->state);
        self::assertNull($this->index->current('p', $this->repo));
        $runner = $this->runner();
        $view = $this->compare($this->index($runner));
        self::assertSame(1, $view->activity(0)['counts']['new']);
        $rows = array_filter(iterator_to_array($view->records()), static fn(array $row): bool => $row['commit_id'] === $view->head);
        self::assertSame('D', array_column($rows, 'kind', 'path')['old']);
        self::assertSame([], array_filter(array_column($rows, 'from_path')));
        self::assertCount(1, $runner->commandsWith('--find-copies-harder'));
        self::assertContains($view->head, $runner->commandsWith('--find-copies-harder')[0]);
    }

    public function testLateComparisonTimeoutCheckpointsBeforeFormattingOnlyPage(): void
    {
        file_put_contents($this->repo . '/a', 'secret-source   a');
        $this->git('commit', '-qam', 'format');
        $this->commit('b');
        $runner = $this->runner(static function (array $command): void {
            if (in_array('log', $command, true) && !in_array('--max-count=1', $command, true)) {
                throw new GitOutputLimitExceeded('single records only');
            }
            if (in_array('--numstat', $command, true)) {
                throw new GitTimeout('comparison timed out');
            }
        });
        $index = $this->index($runner);
        $stage = $this->refresh($index);
        self::assertSame('building', $stage->state);
        self::assertSame(1, $stage->offset);
        self::assertNull($index->current('p', $this->repo));

        $view = $this->compare();
        $result = (new CouplingIndex())->related($view, 'a', 30, self::budget());
        self::assertSame(1, $result['seed_commits']);
        self::assertSame(1, $result['exclusions']['formatting_edits']);
        self::assertSame([], $result['reasons']);

        // If even a fresh chunk times out, admit the edit with a limitation.
        $this->commit('c');
        file_put_contents($this->repo . '/a', 'secret-source a');
        $this->git('commit', '-qam', 'format again');
        $view = $this->refresh($index);
        self::assertSame('current', $view->state);
        $result = (new CouplingIndex())->related($view, 'a', 30, self::budget());
        self::assertSame(2, $result['seed_commits']);
        self::assertSame(1, $result['exclusions']['unclassified_edits']);
        self::assertSame(['unclassified'], $result['reasons']);
    }

    public function testInterruptedPublicationAndRacingWriter(): void
    {
        // Nested Git reads must reach the injected interruption even under coverage.
        // Use the same large-project tier for the publisher, contender and rebuild.
        $this->sourceFiles = 300;
        $this->index = $this->index();
        $first = $this->refresh();
        self::assertSame('current', $first->state);
        self::assertSame($this->git('rev-parse', 'HEAD'), $first->head);
        self::assertNotNull($first->id);
        $this->commit('next');
        $read = $interrupted = false;
        $runner = $this->runner(function (array $command) use (&$read, &$interrupted): void {
            if (in_array('log', $command, true)) {
                $read = true;
                self::assertSame('busy', $this->refresh()->state);
                self::assertNull($this->index->current('p', $this->repo));
            } elseif ($read && in_array('rev-parse', $command, true)) {
                $interrupted = true;
                throw new RuntimeException('interrupted');
            }
        });
        self::assertSame('unavailable', $this->refresh($this->index($runner))->state);
        self::assertTrue($read);
        self::assertTrue($interrupted);
        $this->git('reset', '--hard', $first->head);
        self::assertSame($first->id, $this->index->current('p', $this->repo)?->id);
        self::assertCount(1, iterator_to_array($first->records()));
        $this->commit('replacement');
        $this->compare();
        $this->expectException(RuntimeException::class);
        iterator_to_array($first->records());
    }

    public function testRechecksFiltersBeforePublicationAndPersistsOnlyProjection(): void
    {
        $runner = $this->runner(function (array $command): void {
            if (in_array('check-attr', $command, true)) {
                file_put_contents($this->repo . '/.gitignore', "a\n");
            }
        });
        self::assertSame('stale', $this->refresh($this->index($runner))->state);
        self::assertNull($this->index->current('p', $this->repo));
        self::assertSame([], iterator_to_array($this->refresh()->records()));
        unlink($this->repo . '/.gitignore');
        $this->refresh();
        $path = $this->index->path('p');
        self::assertLessThanOrEqual(8388608, filesize($path));
        foreach (['secret-message', 'secret-source', 'private@example.test', 'Raw Author'] as $secret) {
            self::assertStringNotContainsString($secret, (string) file_get_contents($path));
        }
    }

    public function testResumesOnlyMatchingStageAndStopsOnIndivisibleCommit(): void
    {
        $this->commit('b');
        $runner = $this->runner(static function (array $command): void {
            if (in_array('log', $command, true)) {
                if (!in_array('--max-count=1', $command, true)) {
                    throw new GitOutputLimitExceeded('small page');
                }
                if (!in_array('--skip=0', $command, true)) {
                    throw new GitTimeout('interrupt');
                }
            }
        });
        $stage = $this->refresh($this->index($runner));
        self::assertSame('building', $stage->state);
        self::assertSame(1, $stage->offset);
        self::assertNull($this->index->current('p', $this->repo));
        $runner = $this->runner();
        $this->now += 2;
        self::assertCount(2, iterator_to_array($this->compare($this->index($runner))->records()));
        self::assertContains('--skip=1', $runner->commandsWith('log')[0]);
        $this->commit('c');
        $runner = $this->runner(static function (array $command): void {
            if (in_array('log', $command, true)) {
                throw new GitOutputLimitExceeded('indivisible');
            }
        });
        self::assertSame('capped', $this->refresh($this->index($runner))->state);
        self::assertSame('capped', $this->index->status('p', $this->repo)->state);
        self::assertNull($this->index->current('p', $this->repo));
        $this->compare();
    }

    public function testInterruptedBatchRechecksFiltersBeforeCheckpoint(): void
    {
        $this->commit('b');
        $runner = $this->runner(function (array $command): void {
            if (in_array('check-attr', $command, true)) {
                file_put_contents($this->repo . '/.gitattributes', "b generated\n");
            }
            if (in_array('log', $command, true)) {
                if (!in_array('--max-count=1', $command, true)) {
                    throw new GitOutputLimitExceeded('small page');
                }
                if (!in_array('--skip=0', $command, true)) {
                    throw new GitTimeout('interrupt');
                }
            }
        });
        $result = $this->refresh($this->index($runner));
        unlink($this->repo . '/.gitattributes');
        self::assertCount(2, iterator_to_array($this->compare()->records()));
        self::assertSame('stale', $result->state);
    }

    public function testVerificationTimeoutCannotSaveUnverifiedProgress(): void
    {
        $read = false;
        $runner = $this->runner(function (array $command) use (&$read): void {
            if (in_array('check-attr', $command, true)) {
                file_put_contents($this->repo . '/.gitattributes', "a generated\n");
                $read = true;
            } elseif ($read && in_array('rev-parse', $command, true)) {
                throw new GitTimeout('verification');
            }
        });
        $result = $this->refresh($this->index($runner));
        unlink($this->repo . '/.gitattributes');
        self::assertCount(1, iterator_to_array($this->compare()->records()));
        self::assertSame('capped', $result->state);
    }

    public function testGraphWaitIsBoundedAndOriginalTimeoutRestored(): void
    {
        $path = $this->data . '/graph.sqlite';
        $graph = (new RuntimeFactory(dirname(__DIR__, 3)))->database($path, 800);
        $graph->exec('PRAGMA journal_mode=DELETE');
        $index = RuntimeFactory::historyIndex($graph, [$this->repo]);
        $writer = new PDO('sqlite:' . $path);
        $writer->exec('BEGIN EXCLUSIVE');
        $start = hrtime(true);
        $result = $index->refresh('p', $this->repo, RequestBudget::start(30, static fn(): int => hrtime(true)));
        self::assertLessThan(250_000_000, hrtime(true) - $start);
        self::assertSame('busy', $result->state);
        self::assertSame(800, $graph->query('PRAGMA busy_timeout')->fetchColumn());
        $writer->exec('ROLLBACK');
    }

    public function testTierDowngradeReclaimsOversizedSidecar(): void
    {
        $large = new HistoryIndex($this->data, [$this->repo], 300);
        self::assertSame('current', $this->refresh($large)->state);
        $path = $large->path('p');
        $db = new PDO('sqlite:' . $path);
        $db->exec('CREATE TABLE ballast(data BLOB); INSERT INTO ballast VALUES (zeroblob(10000000)); DROP TABLE ballast');
        unset($db);
        clearstatcache(true);
        self::assertGreaterThan(8388608, filesize($path));
        $reader = new PDO('sqlite:' . $path);
        $reader->beginTransaction();
        $reader->query('SELECT * FROM generations')->fetchAll();
        self::assertSame('busy', $this->refresh()->state);
        self::assertGreaterThan(8388608, filesize($path));
        $reader->rollBack();
        unset($reader);
        $this->compare();
        clearstatcache(true);
        self::assertLessThanOrEqual(8388608, filesize($path));
    }

    public function testMergeFromEitherParentPreservesRenameOrder(): void
    {
        file_put_contents($this->repo . '/a', "first\nsecond\nthird\nfourth\n");
        $this->git('commit', '-qam', 'common');
        $this->git('switch', '-qc', 'topic');
        $this->git('mv', 'a', 'b');
        $this->git('commit', '-qm', 'rename');
        $this->git('switch', 'main');
        file_put_contents($this->repo . '/a', "first\nsecond\nthird\nvalue\n");
        $this->git('commit', '-qam', 'edit');
        $this->git('branch', 'edit');
        $this->git('merge', '-q', '--no-edit', 'topic');
        $merged = $this->git('rev-parse', 'HEAD');
        $this->git('switch', 'topic');
        $this->git('merge', '-q', '--no-edit', 'edit');
        $reverse = $this->git('rev-parse', 'HEAD');
        foreach ([$merged, $reverse] as $tip) {
            foreach (['^1', '^2'] as $suffix) {
                $this->git('switch', '--detach', $tip . $suffix);
                $this->refresh();
                $this->git('switch', '--detach', $tip);
                self::assertSame(['b' => 4], $this->compare()->activity(0)['counts']);
            }
        }
    }

    public function testActivityFollowsRenamesAndBreaksAtRecreation(): void
    {
        $this->refresh();
        $this->git('mv', 'a', 'b');
        $this->git('commit', '-qm', 'rename');
        $this->commit('a');
        $this->git('rm', 'a');
        $this->git('commit', '-qm', 'delete');
        $this->commit('a');
        $result = $this->compare()->activity(0);
        self::assertSame(5, $result['commits']);
        self::assertSame(['a' => 1, 'b' => 2], $result['counts']);
    }

    public function testLargeShallowSnapshotDoesNotConsumeTheDiffBudget(): void
    {
        file_put_contents($this->repo . '/.git/shallow', $this->git('rev-parse', 'HEAD') . "\n");
        $runner = $this->runner(static function (array $command): void {
            if (in_array('--raw', $command, true)) {
                throw new GitOutputLimitExceeded('synthetic root exceeds page limit');
            }
        });
        $view = $this->refresh($this->index($runner));
        self::assertSame('current', $view->state);
        self::assertSame(['shallow'], $view->reasons);
        self::assertSame(1, $view->offset);
        self::assertSame([], $view->activity(0)['counts']);
    }

    public function testExpiryPreservesLifetimeBoundariesAcrossBatches(): void
    {
        $this->refresh();
        $date = gmdate('c', $this->now - 100 * 86400);
        $this->git('rm', 'a');
        $this->datedCommit($date);
        file_put_contents($this->repo . '/a', 'new');
        $this->git('add', 'a');
        $this->datedCommit($date);
        file_put_contents($this->repo . '/a', 'edit');
        $this->git('commit', '-qam', 'edit');
        $before = $this->compare();
        self::assertSame(['a' => 2], $before->activity(0)['counts']);
        self::assertSame(['a' => 1], $before->activity($this->now - 30 * 86400)['counts']);
        $this->now += 300 * 86400;
        $after = $this->compare();
        self::assertCount(2, iterator_to_array($after->records()));
        self::assertSame(2, $after->activity(0)['commits']);
        self::assertSame(['a' => 1], $after->activity(0)['counts']);
        $db = new PDO('sqlite:' . $this->index->path('p'));
        self::assertSame(2, $db->query('SELECT count(*) FROM commits WHERE commit_id IS NULL AND timestamp IS NULL AND author_key IS NULL')->fetchColumn());
        $this->now += 70 * 86400;
        self::assertSame([], $this->compare()->activity(0)['counts']);
        self::assertSame(0, $db->query('SELECT count(*) FROM memberships')->fetchColumn());
    }

    public function testExpiredRenameLinksOnlyTheCorrectLifetime(): void
    {
        $this->refresh();
        $this->git('mv', 'a', 'b');
        $this->datedCommit('2020-01-01T00:00:00Z');
        $view = $this->compare();
        self::assertSame(['b' => 1], $view->activity(0)['counts']);
        self::assertSame(1, $view->activity(0)['commits']);
    }

    public function testCheckpointIncludesExpiredTransitionsAndSkipsOlderTail(): void
    {
        $this->datedCommit('2020-01-01T00:00:00Z', '--amend');
        $this->commit('b');
        $this->git('mv', 'b', 'c');
        $this->datedCommit('2020-01-01T00:00:00Z');
        $this->commit('d');
        $runner = $this->runner(static function (array $command): void {
            if (in_array('log', $command, true)) {
                if (!in_array('--max-count=1', $command, true)) {
                    throw new GitOutputLimitExceeded('single records only');
                }
                if (in_array('--skip=2', $command, true)) {
                    throw new GitTimeout('interrupt after expired rename');
                }
            }
        });
        $stage = $this->refresh($this->index($runner));
        self::assertSame('building', $stage->state);
        self::assertSame(2, $stage->offset);
        $runner = $this->runner();
        $view = $this->compare($this->index($runner));
        self::assertContains('--skip=2', $runner->commandsWith('log')[0]);
        self::assertSame(3, $view->offset);
        self::assertSame(['d' => 1, 'c' => 1], $view->activity(0)['counts']);
        self::assertSame(['d' => 1], $view->activity(0, maxCommits: 1)['counts']);
        self::assertCount(2, iterator_to_array($view->records()));
    }

    private function datedCommit(string $date, string ...$args): void
    {
        $this->runFixtureCommand(['env', 'GIT_COMMITTER_DATE=' . $date, 'git', '-C', $this->repo,
            '-c', 'user.name=Old', '-c', 'user.email=old@example.test', '-c', 'commit.gpgsign=false', 'commit', '-qm', 'dated', ...$args]);
    }

    public function testExpiryUsesExactSecondsAndRecoversFromClockReversal(): void
    {
        $this->now = (int) $this->git('show', '-s', '--format=%ct') + 365 * 86400;
        $first = $this->compare();
        self::assertCount(1, iterator_to_array($first->records()));
        ++$this->now;
        $runner = $this->runner();
        self::assertSame([], iterator_to_array($this->compare($this->index($runner))->records()));
        self::assertSame([], $runner->commandsWith('log'));
        --$this->now;
        self::assertCount(1, iterator_to_array($this->compare()->records()));
    }

    public function testStorageExhaustionLeavesPreviousGenerationIntact(): void
    {
        $first = $this->refresh();
        $path = $this->index->path('p');
        $db = new PDO('sqlite:' . $path);
        $db->exec('CREATE TABLE ballast(data BLOB)');
        $pageSize = (int) $db->query('PRAGMA page_size')->fetchColumn();
        $pages = intdiv(8388608, $pageSize);
        $db->exec('PRAGMA max_page_count = ' . $pages);
        $fill = $pages - (int) $db->query('PRAGMA page_count')->fetchColumn() - 3;
        $db->exec('INSERT INTO ballast VALUES (zeroblob(' . ($pageSize * $fill) . '))');
        unset($db);
        for ($i = 0; $i < 300; ++$i) {
            file_put_contents($this->repo . '/' . str_repeat('x', 100) . $i, (string) $i);
        }
        $this->git('add', '.');
        $this->git('commit', '-qm', 'large');
        self::assertSame('capped', $this->refresh()->state);
        self::assertNull($this->index->current('p', $this->repo));
        self::assertSame('capped', $this->index->status('p', $this->repo)->state);
        self::assertLessThanOrEqual(8388608, filesize($path));
        $this->git('reset', '--hard', $first->head);
        self::assertSame($first->id, $this->index->current('p', $this->repo)?->id);
    }

    public function testLateDisableCannotPublish(): void
    {
        $read = false;
        $runner = $this->runner(function (array $command) use (&$read): void {
            if (in_array('log', $command, true)) {
                $read = true;
            }
            if ($read && in_array('HEAD^{commit}', $command, true)) {
                file_put_contents($this->repo . '/knossos.json', '{"version":1,"history":{"enabled":false}}');
            }
        });
        self::assertSame('disabled', $this->refresh($this->index($runner))->state);
        unlink($this->repo . '/knossos.json');
        self::assertNull($this->index->current('p', $this->repo));
    }

    public function testDisabledAndDeniedDoNoGitWork(): void
    {
        $runner = new RecordingGitRunner();
        $index = $this->index($runner);
        file_put_contents($this->repo . '/knossos.json', '{"version":1,"history":{"enabled":false}}');
        self::assertSame('disabled', $this->refresh($index)->state);
        self::assertNull($index->current('p', $this->repo));
        self::assertSame('unavailable', $index->refresh('p', $this->data, self::budget())->state);
        self::assertSame([], $runner->commands);
        self::assertFileDoesNotExist($index->path('p'));
    }

    public function testRuntimeUsesRegisteredRootAndSeparateStorage(): void
    {
        $graph = (new RuntimeFactory(dirname(__DIR__, 3)))->database($this->data . '/graph.sqlite');
        $index = RuntimeFactory::historyIndex($graph, [$this->repo]);
        self::assertSame('unavailable', $this->refresh($index)->state);
        $graph->prepare("INSERT INTO projects(id,name,root_realpath,created_at,updated_at) VALUES ('p','p',?,'','')")->execute([$this->repo]);
        self::assertSame('current', $this->refresh($index)->state);
        self::assertFileExists($index->path('p'));
        $graph->exec("DELETE FROM projects WHERE id='p'");
        self::assertNull($index->current('p', $this->repo));
    }

    private function compare(?HistoryIndex $index = null): HistoryGeneration
    {
        self::assertNull($this->index->current('p', $this->repo));
        $actual = $this->refresh($index);
        self::assertSame('current', $actual->state);
        $fresh = $this->refresh(new HistoryIndex(self::scratchPath('rebuild'), [$this->repo], $this->sourceFiles, clock: fn(): int => $this->now));
        self::assertSame('current', $fresh->state);
        self::assertSame(iterator_to_array($fresh->records()), iterator_to_array($actual->records()));
        self::assertSame($actual->id, $this->index->current('p', $this->repo)?->id);
        return $actual;
    }

    private function index(?RecordingGitRunner $runner = null): HistoryIndex
    {
        return new HistoryIndex($this->data, [$this->repo], $this->sourceFiles, clock: fn(): int => $this->now, runner: $runner);
    }

    private function refresh(?HistoryIndex $index = null): HistoryGeneration
    {
        return ($index ?? $this->index)->refresh('p', $this->repo, self::budget());
    }

    private function runner(?callable $before = null): RecordingGitRunner
    {
        return new RecordingGitRunner(static function (array $command) use ($before): string {
            if ($before !== null) {
                $before($command);
            }
            return (new GitProcessRunner(262144))->run($command, 500, 'history');
        });
    }

    private static function budget(): RequestBudget
    {
        return RequestBudget::start(3000, static fn(): int => hrtime(true));
    }

    private function commit(string $file): string
    {
        file_put_contents($this->repo . '/' . $file, 'secret-source ' . $file);
        $this->git('add', $file);
        $this->git('commit', '-qm', 'secret-message');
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
