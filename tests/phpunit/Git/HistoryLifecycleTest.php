<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Git;

use Knossos\Git\HistoryIndex;
use Knossos\Maintenance\DatabaseMaintenanceService;
use Knossos\Query\ContinuationService;
use Knossos\Query\PanePages;
use Knossos\Query\RankedRows;
use Knossos\Query\RequestBudget;
use Knossos\Result\Answer;
use Knossos\Result\Presentation;
use Knossos\Result\ResultEnvelope;
use Knossos\Roots\AllowedRoots;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\Conventions\FolderCompanionsBuilder;
use Knossos\Scan\HistorySpawner;
use Knossos\Scan\ProjectScanService;
use Knossos\Store\FolderFactsStore;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Watch\WatchHooks;
use Knossos\Watch\WatchService;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

#[Group('git')]
final class HistoryLifecycleTest extends KnossosTestCase
{
    private string $base;
    private string $repo;
    private string $db;
    private PDO $graph;
    private HistoryIndex $index;
    private ProjectScanService $scanner;

    protected function setUp(): void
    {
        if (self::locateGit() === null) {
            self::markTestSkipped('Git unavailable.');
        }
        $this->base = self::scratchPath('history-lifecycle');
        $this->repo = $this->base . '/app';
        mkdir($this->repo, 0700, true);
        file_put_contents($this->repo . '/a.php', '<?php class Example {}');
        $this->db = $this->base . '/graph.sqlite';
        $this->graph = (new RuntimeFactory(self::repositoryRoot()))->database($this->db);
        $this->index = RuntimeFactory::historyIndex($this->graph, [$this->base]);
        $this->scanner = new ProjectScanService($this->graph, self::repositoryRoot(), [$this->base]);
    }

    public function testStructuralScanSurvivesHistoryFailure(): void
    {
        $scan = $this->scanner->scan($this->repo);
        $id = $scan->projectId;
        self::assertNotEmpty($scan->snapshotId);
        self::assertSame('unavailable', $this->command($id)['status']);
        $this->initRepo();
        $path = $this->index->path($id);
        $lock = fopen($path . '.lock', 'c');
        self::assertTrue(flock($lock, LOCK_EX));
        try {
            self::assertSame('busy', $this->command($id)['status']);
            self::assertNotEmpty($this->scanner->scan($this->repo)->snapshotId);
            self::assertThrowsWith(fn() => (new DatabaseMaintenanceService($this->graph, $this->db))->removeProject($id, true), RuntimeException::class);
        } finally {
            fclose($lock);
        }
        self::assertSame('current', $this->command($this->repo)['status']);
        (new PDO('sqlite:' . $path))->exec("UPDATE generations SET oldest=1 WHERE slot='published'");
        self::assertNull($this->index->current($id, $this->repo));
        self::assertSame('current', $this->command($id)['status']);
        file_put_contents($this->repo . '/knossos.json', '{"version":1,"history":{"enabled":false}}');
        self::assertSame('disabled', $this->command($id)['status']);
        self::assertNotEmpty($this->scanner->scan($this->repo)->snapshotId);
    }

    public function testDisabledHistorySkipsCompanionLogOnFullAndUnchangedScan(): void
    {
        $this->initRepo();
        file_put_contents($this->repo . '/knossos.json', '{"version":1,"history":{"enabled":false}}');
        $runner = new RecordingGitRunner();
        $companions = new FolderCompanionsBuilder(new FolderFactsStore($this->graph), $runner);
        $scanner = new ProjectScanService($this->graph, self::repositoryRoot(), [$this->base], companions: $companions);
        $scanner->scan($this->repo);
        $this->git('commit', '--allow-empty', '-qm', 'next');
        $scanner->scan($this->repo);
        self::assertSame([], $runner->operations);
        unlink($this->repo . '/knossos.json');
        $scanner->scan($this->repo);
        self::assertSame(['folder companions'], $runner->operations);
    }

    public function testNoWorkerForUnauthorizedOrImportedProjects(): void
    {
        $id = $this->scanner->scan($this->repo)->projectId;
        self::assertSame('unavailable', $this->command($id, false)['status']);
        self::assertSame('not_started', $this->command($id, foreground: false)['status']);
        $this->graph->exec("UPDATE projects SET root_realpath='bundle://test'");
        self::assertSame('unavailable', $this->command($id)['status']);
        self::assertFileDoesNotExist($this->index->path($id));
    }

    public function testExplicitPathAuthorizesOnlyThatWorktree(): void
    {
        $this->initRepo();
        $id = $this->scanner->scan($this->repo)->projectId;
        self::assertSame('unavailable', $this->command($id, false)['status']);
        self::assertSame('current', $this->command($this->repo, false)['status']);
        self::assertSame('unavailable', $this->command($id, false)['status']);
    }

    public function testChildUsesOnlyExactStaticGrantOrLiveFile(): void
    {
        $this->initRepo();
        $id = $this->scanner->scan($this->repo)->projectId;
        $file = $this->base . '/roots.json';
        file_put_contents($file, json_encode([$this->repo], JSON_THROW_ON_ERROR));
        $dynamic = HistorySpawner::environment($this->repo, new AllowedRoots([], $file));
        $static = HistorySpawner::environment($this->repo, new AllowedRoots([$this->base]));
        file_put_contents($file, '[]');
        $this->withoutAmbientAllowedRoots(function () use ($id, $dynamic, $static): void {
            foreach ([$dynamic, $static] as $i => $env) {
                foreach ($env as $key => $value) {
                    putenv($key . '=' . $value);
                }
                try {
                    self::assertSame($i === 0 ? 'unavailable' : 'current', $this->command($id)['status']);
                    if ($i === 1) {
                        $other = $this->base . '/other';
                        $this->git('worktree', 'add', '-q', '--detach', $other);
                        $second = $this->scanner->scan($other)->projectId;
                        self::assertSame('unavailable', $this->command($second)['status']);
                        rename($this->repo, $this->base . '/old');
                        symlink($other, $this->repo);
                        self::assertSame('unavailable', $this->command($id)['status']);
                    }
                } finally {
                    foreach (array_keys($env) as $key) {
                        putenv($key);
                    }
                }
            }
        });
    }

    public function testRetireOnlyExecutedProjectUnderWriterLock(): void
    {
        $this->initRepo();
        $other = $this->base . '/other';
        $this->git('worktree', 'add', '-q', '--detach', $other);
        $id = $this->scanner->scan($this->repo)->projectId;
        $second = $this->scanner->scan($other)->projectId;
        $this->refresh($id, $this->repo);
        $this->refresh($second, $other);
        $moved = $this->base . '/moved';
        rename($this->repo, $moved);
        $service = new DatabaseMaintenanceService($this->graph, $this->db);
        $service->moveProject($id, $moved, false, $this->scanner);
        self::assertFileExists($this->index->path($id));
        $target = $service->moveProject($id, $moved, true, $this->scanner)->projectId;
        self::assertFileDoesNotExist($this->index->path($id));
        $this->refresh($target, $moved);
        $service->removeProject($target);
        self::assertFileExists($this->index->path($target));
        $service->removeProject($target, true);
        self::assertSame('unavailable', $this->index->refresh($target, $moved, RequestBudget::start(2000, static fn(): int => hrtime(true)))->state);
        self::assertFileDoesNotExist($this->index->path($target));
        self::assertFileExists($this->index->path($second));
    }

    public function testIdleWatchAndFailedLaunchLeaveScanAvailable(): void
    {
        $this->initRepo();
        $started = [];
        $spawner = new HistorySpawner(self::repositoryRoot(), $this->db, static function (array $command) use (&$started): never {
            $started[] = $command;
            throw new RuntimeException('worker interrupted');
        });
        $scanner = new ProjectScanService($this->graph, self::repositoryRoot(), [$this->base], history: $spawner);
        $previous = getenv('KNOSSOS_NO_WARM');
        putenv('KNOSSOS_NO_WARM=0');
        try {
            $scan = $scanner->scan($this->repo);
            self::assertCount(1, $started);
            self::assertContains('history-refresh', $started[0]);
            $scanner->scan($this->repo);
            self::assertCount(2, $started);
            $watch = new WatchService($scanner, [$this->base], history: $spawner);
            $watch->run($this->repo, pollMs: 1, maxPolls: 2, hooks: new WatchHooks($scan->projectId, static fn(): bool => true));
            self::assertCount(3, $started);
            file_put_contents($this->repo . '/knossos.json', '{"version":1,"history":{"enabled":false}}');
            $scanner->scan($this->repo);
            self::assertCount(3, $started);
        } finally {
            putenv($previous === false ? 'KNOSSOS_NO_WARM' : 'KNOSSOS_NO_WARM=' . $previous);
        }
    }

    public function testHistoryWriterAndReaderOpenWithoutDeprecations(): void
    {
        $this->initRepo();
        $id = $this->scanner->scan($this->repo)->projectId;
        $deprecations = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;
            return true;
        }, E_DEPRECATED);
        try {
            $generation = $this->refresh($id, $this->repo);
            self::assertSame($generation, $this->index->current($id, $this->repo)?->id);
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $deprecations);
    }

    public function testHistoryPagesRejectHeadDriftBeforeNewPublication(): void
    {
        $this->initRepo();
        $scan = $this->scanner->scan($this->repo);
        $id = $scan->projectId;
        $generation = $this->refresh($id, $this->repo);
        $pages = new ContinuationService($this->graph);
        $node = $this->graph->query('SELECT id FROM nodes LIMIT 1')->fetchColumn();
        $counts = ['hubs' => Presentation::list(1, 0), 'hotspots' => Presentation::list(0, 0)];
        $health = new ResultEnvelope($id, $scan->snapshotId, 'Rank', ['hubs' => []], answer: Answer::complete(), presentation: $counts, ranked: ['hubs' => [$node]], historyGeneration: $generation);
        $fit = static fn(ResultEnvelope $result): ResultEnvelope => $result;
        $first = $pages->retain('architecture_health', [], $health, $health, $health, $fit, 8192);
        $cursor = $first->nextSteps[0]['args']['cursor'];
        $this->withoutAmbientAllowedRoots(function () use ($pages, $id, $cursor, $node, $counts, $health): void {
            putenv('KNOSSOS_ALLOWED_ROOTS=' . $this->base);
            $pane = new PanePages($this->graph, $this->db);
            $ranks = new RankedRows([$node => [0, 0, 0, 0]]);
            $answer = Answer::complete()->jsonSerialize();
            $dashboard = ['snapshot_id' => $health->snapshotId, 'presentation' => $counts, 'answer' => $answer, 'sections' => ['hubs' => $answer]];
            $handle = $pane->attach($dashboard, $health, [], $ranks)['pages']['hubs'];
            self::assertSame('complete', $pages->resume($id, $cursor)->answer?->state);
            self::assertSame('ok', $pane->resume($this->repo, $handle)['status']);
            $this->git('commit', '--allow-empty', '-qm', 'next');
            self::assertSame('error', $pane->resume($this->repo, $handle)['status']);
            self::assertSame('inconclusive', $pages->resume($id, $cursor)->answer->state);
            $this->refresh($id, $this->repo);
            self::assertNull($pane->attach($dashboard, $health, [], $ranks)['pages']['hubs']);
            self::assertNull($pages->project($id, $health->historyGeneration));
        });
    }

    private function refresh(string $id, string $root): string
    {
        $generation = $this->index->refresh($id, $root, RequestBudget::start(2000, static fn(): int => hrtime(true)));
        self::assertSame('current', $generation->state);
        self::assertNotNull($generation->id);
        return $generation->id;
    }

    /** @return array<string,mixed> */
    private function command(string $target, bool $allowed = true, bool $foreground = true): array
    {
        $result = [];
        $this->withoutAmbientAllowedRoots(function () use ($target, $allowed, $foreground, &$result): void {
            if ($allowed) {
                putenv('KNOSSOS_ALLOWED_ROOTS=' . $this->base);
            }
            [$exit, $stdout, $stderr] = $this->runFixtureCommandOutput([PHP_BINARY, self::repositoryRoot() . '/bin/knossos', 'history-refresh', $target, '--db=' . $this->db, '--json', ...($foreground ? ['--foreground'] : [])]);
            self::assertSame(0, $exit, $stderr);
            self::assertSame('', $stderr);
            $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        });
        return $result;
    }

    private function initRepo(): void
    {
        $this->git('init', '-q', '-b', 'main');
        $this->git('add', 'a.php');
        $this->git('commit', '-qm', 'first');
    }

    private function git(string ...$args): void
    {
        $this->runFixtureCommand(['git', '-C', $this->repo, '-c', 'user.name=Test', '-c', 'user.email=t@example.test', '-c', 'commit.gpgsign=false', ...$args]);
    }
}
