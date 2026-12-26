<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Watch;

use Knossos\Cancellation\CancellationToken;
use Knossos\Roots\AllowedRoots;
use Knossos\Scan\ProjectScanService;
use Knossos\Scan\ScanLedger;
use Knossos\Scan\ScanOptions;
use Knossos\Store\MigrationRunner;
use Knossos\Store\SqliteConnection;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Watch\SharedWatch;
use Knossos\Watch\WatchLock;
use PDO;

use function PHPUnit\Framework\assertContains;
use function PHPUnit\Framework\assertGreaterThan;
use function PHPUnit\Framework\assertNotNull;
use function PHPUnit\Framework\assertNull;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertStringContainsString;

use PHPUnit\Framework\Attributes\Group;

/**
 * The live watcher the Claude Code mod starts: only an existing project in
 * an allowed root, one leader per project, followers that never scan, and a
 * watcher that stops once whoever started it is gone.
 */
final class SharedWatchTest extends KnossosTestCase
{
    private string|false $allowedRoots = false;

    private string|false $rootsFile = false;

    /** @var list<string> */
    private array $trees = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->allowedRoots = getenv('KNOSSOS_ALLOWED_ROOTS');
        $this->rootsFile = getenv('KNOSSOS_ROOTS_FILE');
        putenv('KNOSSOS_ALLOWED_ROOTS=' . sys_get_temp_dir());
        putenv('KNOSSOS_ROOTS_FILE');
    }

    protected function tearDown(): void
    {
        foreach ($this->trees as $tree) {
            $this->removeTempTree($tree);
        }
        putenv(is_string($this->allowedRoots) ? 'KNOSSOS_ALLOWED_ROOTS=' . $this->allowedRoots : 'KNOSSOS_ALLOWED_ROOTS');
        putenv(is_string($this->rootsFile) ? 'KNOSSOS_ROOTS_FILE=' . $this->rootsFile : 'KNOSSOS_ROOTS_FILE');
        parent::tearDown();
    }

    /**
     * A scanned copy of the turn-brief fixture and a data directory holding its graph.
     *
     * @return array{0: PDO, 1: string, 2: string, 3: string} [pdo, database path, project root, project id]
     */
    private function project(): array
    {
        $data = self::scratchPath('knossos-stale');
        $root = self::scratchPath('knossos-stale');
        mkdir($data, 0o700);
        $this->trees[] = $data;
        $this->trees[] = $root;
        $this->copyTree(self::repositoryRoot() . '/tests/Fixtures/turn-brief', $root);
        $database = $data . '/knossos.sqlite';
        $pdo = SqliteConnection::open($database);
        (new MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();
        $scan = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);
        return [$pdo, $database, (string) realpath($root), $scan->projectId];
    }

    /**
     * Runs the watcher for `$polls` polls of 1 ms and returns its events.
     *
     * @param (\Closure(array<string, mixed>): void)|null $react called with each event as it comes
     * @return list<array<string, mixed>>
     */
    private function watch(PDO $pdo, string $database, string $path, int $polls, ?\Closure $alive = null, ?\Closure $react = null): array
    {
        $events = [];
        $emit = static function (array $event) use (&$events, $react): void {
            $events[] = $event;
            if ($react !== null) {
                $react($event);
            }
        };
        (new SharedWatch($pdo, $database, self::repositoryRoot()))->run($path, 1, 0, new CancellationToken(), $emit, $alive, $polls);
        return $events;
    }

    /** @param list<array<string, mixed>> $events @return list<string> */
    private static function names(array $events): array
    {
        return array_map(static fn(array $e): string => (string) $e['event'], $events);
    }

    #[Group('watch')]
    public function testAnUpToDateProjectIsWatchedWithoutAScanAndTheLockIsLetGo(): void
    {
        [$pdo, $database, $root, $projectId] = $this->project();
        $events = $this->watch($pdo, $database, $root, 2);
        assertSame('ready', $events[0]['event']);
        assertSame(false, $events[0]['scanned']);
        assertSame((new ScanLedger($pdo))->activeSnapshot($projectId), $events[0]['snapshot_id']);
        assertSame('stopped', $events[array_key_last($events)]['event']);
        // Let go: the next session leads at once.
        $lock = WatchLock::acquire(dirname($database) . '/watch', $projectId);
        assertNotNull($lock);
        $lock->release();
    }

    /**
     * The leader is the one process that stays open on the database for hours,
     * mostly reading. It empties the write-ahead log when it settles, so a log
     * a scan grew is not left at that size until the next write.
     */
    #[Group('watch')]
    public function testTheLeaderEmptiesTheWriteAheadLogOnceIdle(): void
    {
        [$pdo, $database, $root] = $this->project();
        clearstatcache();
        assertGreaterThan(0, filesize($database . '-wal'), 'the scan should have left a log behind');

        $this->watch($pdo, $database, $root, 2);

        clearstatcache();
        assertSame(0, filesize($database . '-wal'));
    }

    /**
     * A watcher in a container cannot name itself to the session that started
     * it: its own process id means another process on the host. It reports the
     * id it is given, the docker client's, so the session stops the right one.
     */
    #[Group('watch')]
    public function testTheEventsCarryTheProcessIdTheWatcherWasGiven(): void
    {
        [$pdo, $database, $root] = $this->project();
        $events = [];
        (new SharedWatch($pdo, $database, self::repositoryRoot()))->run($root, 1, 0, new CancellationToken(), static function (array $event) use (&$events): void {
            $events[] = $event;
        }, null, 2, 4242);

        assertSame('ready', $events[0]['event']);
        assertSame(4242, $events[0]['pid']);
    }

    #[Group('watch')]
    public function testARootOutsideTheAllowedRootsIsRefusedWithoutWatching(): void
    {
        [$pdo, $database, $root] = $this->project();
        putenv('KNOSSOS_ALLOWED_ROOTS=' . $root . '/src');
        $events = $this->watch($pdo, $database, $root, 1);
        assertSame(['refused'], self::names($events));
        assertSame('not-allowed', $events[0]['status']);
    }

    #[Group('watch')]
    public function testAnUnscannedDirectoryIsRefused(): void
    {
        [$pdo, $database] = $this->project();
        $other = self::scratchPath('knossos-stale');
        mkdir($other);
        $this->trees[] = $other;
        $events = $this->watch($pdo, $database, $other, 1);
        assertSame(['refused'], self::names($events));
        assertSame('unscanned', $events[0]['status']);
    }

    #[Group('watch')]
    public function testASecondSessionFollowsNeverScansAndLeadsOnceTheLeadIsFree(): void
    {
        [$pdo, $database, $root, $projectId] = $this->project();
        $held = WatchLock::acquire(dirname($database) . '/watch', $projectId);
        assertNotNull($held);
        $held->write(['project_id' => $projectId, 'snapshot_id' => null, 'phase' => 'idle']);
        $events = $this->watch($pdo, $database, $root, 6, null, function (array $event) use ($held, $pdo, $root): void {
            if ($event['event'] !== 'following') {
                return;
            }
            // Another writer scans while this session follows; then the leader goes.
            file_put_contents($root . '/src/Core/Greeter.php', "\n// touched\n", FILE_APPEND);
            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(mode: 'incremental'));
            $held->release();
        });
        $names = self::names($events);
        assertSame('following', $names[0]);
        assertSame(getmypid(), $events[0]['owner_pid']);
        assertContains('snapshot', $names);
        assertContains('leading', $names);
        assertSame(false, in_array('scan_started', array_slice($names, 0, (int) array_search('leading', $names, true)), true));
    }

    #[Group('watch')]
    public function testAChangeAnotherWriterAlreadyScannedIsAbsorbedWithoutAScan(): void
    {
        [$pdo, $database, $root] = $this->project();
        $touched = false;
        $events = $this->watch($pdo, $database, $root, 4, null, function (array $event) use (&$touched, $pdo, $root): void {
            if ($event['event'] !== 'ready' || $touched) {
                return;
            }
            $touched = true;
            file_put_contents($root . '/src/Core/Greeter.php', "\n// touched\n", FILE_APPEND);
            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(mode: 'incremental'));
        });
        $names = self::names($events);
        assertContains('absorbed', $names);
        assertSame(false, in_array('scan_started', $names, true));
    }

    #[Group('watch')]
    public function testAnEditIsScannedAndRecordedInTheLedger(): void
    {
        [$pdo, $database, $root, $projectId] = $this->project();
        $since = (new ScanLedger($pdo))->activeSnapshot($projectId);
        $touched = false;
        $events = $this->watch($pdo, $database, $root, 4, null, function (array $event) use (&$touched, $root): void {
            if ($event['event'] === 'ready' && !$touched) {
                $touched = true;
                file_put_contents($root . '/src/Core/Greeter.php', "\n// touched\n", FILE_APPEND);
            }
        });
        assertContains('scan_completed', self::names($events));
        $absorbed = (new ScanLedger($pdo))->since($projectId, (string) $since);
        assertNotNull($absorbed);
        assertSame(['src/Core/Greeter.php'], array_keys($absorbed['before']));
    }

    #[Group('watch')]
    public function testTheWatcherStopsOnceWhoeverStartedItIsGone(): void
    {
        [$pdo, $database, $root] = $this->project();
        $events = $this->watch($pdo, $database, $root, 50, static fn(): bool => false);
        assertSame(['ready', 'stopped'], self::names($events));
        assertSame('orphaned', $events[1]['reason']);
    }

    #[Group('watch')]
    public function testALockHeldElsewhereIsRefusedAndItsHolderNamed(): void
    {
        $dir = self::scratchPath('knossos-stale');
        $this->trees[] = $dir;
        $first = WatchLock::acquire($dir, 'project-a');
        assertNotNull($first);
        $first->write(['phase' => 'idle']);
        $refused = WatchLock::acquire($dir, 'project-a');
        assertNull($refused);
        assertSame(getmypid(), WatchLock::owner($dir, 'project-a')['pid'] ?? null);
        $other = WatchLock::acquire($dir, 'project-b');
        assertNotNull($other);
        $other->release();
        $first->release();
        assertNull(WatchLock::owner($dir, 'project-a'));
        $again = WatchLock::acquire($dir, 'project-a');
        assertNotNull($again);
        $again->release();
    }

    /**
     * The lock is opened close-on-exec: a process the watcher starts (its scan,
     * and the metrics warmer that scan starts) never holds it after the watcher
     * lets go, whatever descriptor number it got.
     */
    #[Group('watch')]
    public function testNoProcessTheHolderStartsInheritsTheLock(): void
    {
        $dir = self::scratchPath('knossos-stale');
        $this->trees[] = $dir;
        $lock = WatchLock::acquire($dir, 'project-a');
        assertNotNull($lock);
        $process = proc_open(['/bin/sh', '-c', 'ls -l /proc/$$/fd'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $children = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);
        $lock->release();

        assertStringContainsString('/dev/null', $children, 'The listing did not run, so this test checked nothing.');
        assertSame(false, str_contains($children, '.lock'));
    }

    /**
     * The state is written through a temporary file with a random name, so a
     * file planted at a predictable one (here: a link to a full device at
     * the old `<state>.<pid>.tmp` name) is neither written through nor
     * removed, and the state still lands.
     */
    #[Group('watch')]
    public function testAStateWriteIgnoresAFilePlantedAtAPredictableTemporaryName(): void
    {
        if (!is_writable('/dev/full')) {
            self::markTestSkipped('needs /dev/full');
        }
        $dir = self::scratchPath('knossos-stale');
        $this->trees[] = $dir;
        $lock = WatchLock::acquire($dir, 'project-a');
        assertNotNull($lock);
        $temporary = $dir . '/' . substr(hash('sha256', 'project-a'), 0, 24) . '.json.' . getmypid() . '.tmp';
        symlink('/dev/full', $temporary);

        $lock->write(['phase' => 'idle']);

        assertSame(true, is_link($temporary));
        assertSame('idle', WatchLock::owner($dir, 'project-a')['phase'] ?? null);
        $lock->release();
    }

    /** Where the lock's state for `$projectId` lives beside `$database`. */
    private static function statePath(string $database, string $projectId): string
    {
        return dirname($database) . '/watch/' . substr(hash('sha256', $projectId), 0, 24) . '.json';
    }

    /** A session after a /clear meets its own earlier watcher (same parent process): that is no other session. */
    #[Group('watch')]
    public function testAFollowerTellsItsOwnProcesssEarlierWatcherFromAnotherSessions(): void
    {
        [$pdo, $database, $root, $projectId] = $this->project();
        $held = WatchLock::acquire(dirname($database) . '/watch', $projectId);
        assertNotNull($held);
        $held->write(['project_id' => $projectId, 'snapshot_id' => null, 'phase' => 'idle']);
        $events = $this->watch($pdo, $database, $root, 1);
        assertSame('following', $events[0]['event']);
        assertSame(true, $events[0]['same_process']);
        assertSame(getmypid(), $events[0]['pid']);
        // Started by another process: another session.
        file_put_contents(self::statePath($database, $projectId), (string) json_encode(['pid' => 7, 'parent_pid' => 1, 'heartbeat' => time()]));
        $events = $this->watch($pdo, $database, $root, 1);
        assertSame(false, $events[0]['same_process']);
        $held->release();
    }

    /** A leader that stops beating is said at once, and so is its return. */
    #[Group('watch')]
    public function testAFollowerSaysWhenTheLeaderStopsAnsweringAndWhenItIsBack(): void
    {
        [$pdo, $database, $root, $projectId] = $this->project();
        $held = WatchLock::acquire(dirname($database) . '/watch', $projectId);
        assertNotNull($held);
        $state = self::statePath($database, $projectId);
        file_put_contents($state, (string) json_encode(['pid' => 7, 'parent_pid' => 1, 'heartbeat' => time()]));
        $polls = 0;
        $events = $this->watch($pdo, $database, $root, 4, null, function (array $event) use (&$polls, $state): void {
            if ($event['event'] !== 'following') {
                return;
            }
            ++$polls;
            file_put_contents($state, (string) json_encode(['pid' => 7, 'parent_pid' => 1, 'heartbeat' => $polls === 1 ? time() - 120 : time()]));
        });
        $following = array_values(array_filter($events, static fn(array $e): bool => $e['event'] === 'following'));
        assertSame([false, true, false], array_map(static fn(array $e): bool => $e['stale'], $following));
        $held->release();
    }

    /** Each scan the leader starts is said once, when the follower first sees it, so the session behind it knows when it began. */
    #[Group('watch')]
    public function testAFollowerSaysWhenTheLeaderStartsAScan(): void
    {
        [$pdo, $database, $root, $projectId] = $this->project();
        $held = WatchLock::acquire(dirname($database) . '/watch', $projectId);
        assertNotNull($held);
        $state = self::statePath($database, $projectId);
        $phases = ['scanning', 'scanning', 'idle', 'scanning', 'idle'];
        file_put_contents($state, (string) json_encode(['pid' => 7, 'parent_pid' => 1, 'heartbeat' => time(), 'phase' => 'idle']));
        $polls = 0;
        $alive = static function () use (&$polls, $phases, $state): bool {
            file_put_contents($state, (string) json_encode(['pid' => 7, 'parent_pid' => 1, 'heartbeat' => time(), 'phase' => $phases[$polls] ?? 'idle']));
            ++$polls;
            return true;
        };
        $events = $this->watch($pdo, $database, $root, count($phases), $alive);
        assertSame(['following', 'leader_scanning', 'leader_scanning', 'stopped'], self::names($events));
        $held->release();
    }

    /**
     * The leader's scan limit was fixed at 300 s. It is now asked for before
     * each scan (the project's `limits.watch_scan_timeout_ms` by default, see
     * the next test), and a scan past it is reported as a timeout.
     */
    #[Group('watch')]
    public function testTheLeaderAsksForItsScanLimitBeforeEachScan(): void
    {
        [$pdo, $database, $root] = $this->project();
        $asked = [];
        $limit = static function (string $root) use (&$asked): int {
            $asked[] = $root;

            return 200;
        };
        $cancellation = new CancellationToken();
        $events = [];
        $emit = static function (array $event) use (&$events, $cancellation, $root): void {
            $events[] = $event;
            if ($event['event'] === 'ready') {
                // An edit while the watcher runs: a scan is due, and the scan the slow installation runs outlives its limit.
                file_put_contents($root . '/src/Core/Greeter.php', "\n// touched\n", FILE_APPEND);
            }
            if (count(array_filter($events, static fn(array $e): bool => $e['event'] === 'error')) === 2) {
                $cancellation->cancel();
            }
        };
        (new SharedWatch($pdo, $database, self::repositoryRoot() . '/tests/Fixtures/slow-scan', $limit))->run($root, 1, 0, $cancellation, $emit, null, 20_000);

        $errors = array_values(array_filter($events, static fn(array $e): bool => $e['event'] === 'error'));
        assertSame([['scan_timeout', true], ['scan_timeout', true]], array_map(static fn(array $e): array => [$e['code'], $e['retryable']], $errors));
        assertStringContainsString('ran past its', (string) $errors[0]['message']);
        assertSame([$root, $root], $asked);
    }

    /** The limit a project sets, else the default: also when the configuration cannot be read, since the scan reports that itself. */
    #[Group('watch')]
    public function testTheScanLimitFallsBackToTheDefault(): void
    {
        $root = self::scratchPath('knossos-stale');
        mkdir($root, 0o700);
        $this->trees[] = $root;
        $allowed = AllowedRoots::of([$root]);
        assertSame(SharedWatch::DEFAULT_SCAN_TIMEOUT_MS, SharedWatch::scanTimeoutMs($root, $allowed));
        file_put_contents($root . '/knossos.json', '{"version":1,"limits":{"watch_scan_timeout_ms":20000}}');
        assertSame(20_000, SharedWatch::scanTimeoutMs($root, $allowed));
        file_put_contents($root . '/knossos.json', '{"version":1,"limits":{"watch_scan_timeout_ms":1}}');
        assertSame(SharedWatch::DEFAULT_SCAN_TIMEOUT_MS, SharedWatch::scanTimeoutMs($root, $allowed));
        assertSame(300_000, SharedWatch::DEFAULT_SCAN_TIMEOUT_MS);
    }

    /**
     * A scan another process runs (the model's `scan_project`, `knossos scan`
     * from a shell) holds the project's write lease: the leader says so when
     * it first sees it, with who holds it, and again when it is let go.
     */
    #[Group('watch')]
    public function testTheLeaderSaysWhenAnotherProcessScans(): void
    {
        [$pdo, $database, $root, $projectId] = $this->project();
        $events = $this->watch($pdo, $database, $root, 5, self::leaseDuringPolls($pdo, $projectId, [1, 2]));
        $external = array_values(array_filter($events, static fn(array $e): bool => str_starts_with((string) $e['event'], 'external_scan')));
        assertSame(['external_scan', 'external_scan_ended'], self::names($external));
        assertSame(getmypid(), $external[0]['holder_pid']);
        assertSame(true, is_int($external[0]['held_seconds']));
    }

    /** A follower sees another process's lease the same way the leader does. */
    #[Group('watch')]
    public function testAFollowerSaysWhenAnotherProcessScans(): void
    {
        [$pdo, $database, $root, $projectId] = $this->project();
        $held = WatchLock::acquire(dirname($database) . '/watch', $projectId);
        assertNotNull($held);
        file_put_contents(self::statePath($database, $projectId), (string) json_encode(['pid' => 7, 'parent_pid' => 1, 'heartbeat' => time(), 'phase' => 'idle']));
        $events = $this->watch($pdo, $database, $root, 5, self::leaseDuringPolls($pdo, $projectId, [1, 2]));
        assertSame(['following', 'external_scan', 'external_scan_ended', 'stopped'], self::names($events));
        $held->release();
    }

    /**
     * An `$alive` hook that holds the project's write lease, as this process
     * on this host, during the given polls (counted from 0) and not otherwise.
     *
     * @param list<int> $polls
     */
    private static function leaseDuringPolls(PDO $pdo, string $projectId, array $polls): \Closure
    {
        $poll = 0;
        return static function () use (&$poll, $polls, $pdo, $projectId): bool {
            $pdo->prepare('DELETE FROM scan_locks WHERE project_id = ?')->execute([$projectId]);
            if (in_array($poll, $polls, true)) {
                $pdo->prepare('INSERT INTO scan_locks(project_id, owner_token, acquired_at) VALUES (?, ?, ?)')
                    ->execute([$projectId, getmypid() . '@' . gethostname() . ':' . str_repeat('e', 32), time()]);
            }
            ++$poll;
            return true;
        };
    }

    /**
     * An update moves `current` while a watcher of the version before it goes
     * on running: it stops and says why, whether it leads or follows, and
     * leaves the lock to the version installed now.
     */
    public function testAWatcherStopsOnceItsVersionIsReplaced(): void
    {
        [$pdo, $database, $root, $project] = $this->project();
        $install = self::scratchPath('knossos-stale');
        $this->trees[] = $install;
        foreach (['1.0.0', '1.1.0'] as $version) {
            mkdir($install . '/versions/' . $version, 0o700, true);
        }
        symlink('versions/1.0.0', $install . '/current');
        $directory = dirname($database) . '/watch';
        foreach (['leading', 'following'] as $role) {
            $leader = $role === 'following' ? WatchLock::acquire($directory, $project) : null;
            $this->pointAt($install, '1.0.0');
            $events = [];
            $emit = function (array $event) use (&$events, $install, $role): void {
                $events[] = $event;
                if ($event['event'] === ($role === 'leading' ? 'ready' : 'following')) {
                    $this->pointAt($install, '1.1.0');
                }
            };

            (new SharedWatch($pdo, $database, $install . '/versions/1.0.0'))->run($root, 1, 0, new CancellationToken(), $emit, static fn(): bool => true, 200);

            assertSame(['stopped', 'updated'], [end($events)['event'], end($events)['reason']], $role);
            $leader?->release();
        }
        $lock = WatchLock::acquire($directory, $project);
        assertNotNull($lock);
        $lock->release();

        // Started by its own path while another version is installed: that was asked for, so it goes on.
        $events = [];
        (new SharedWatch($pdo, $database, $install . '/versions/1.0.0'))->run($root, 1, 0, new CancellationToken(), static function (array $event) use (&$events): void {
            $events[] = $event;
        }, null, 5);
        assertSame(['stopped', 'poll_limit'], [end($events)['event'], end($events)['reason']]);
    }

    private function pointAt(string $install, string $version): void
    {
        unlink($install . '/current');
        symlink('versions/' . $version, $install . '/current');
    }
}
