<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scan;

use Closure;
use Knossos\Configuration\ProjectConfiguration;
use Knossos\Scan\MetricsWarmSpawner;
use Knossos\Scan\ProjectScanService;
use Knossos\Scan\ScanOptions;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertCount;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * Every scan that publishes a snapshot starts a detached warmer for its
 * project, unless warming is off; a scan that published nothing starts none,
 * and nothing about starting one can fail the scan. No test here starts a
 * real warmer: each hands the spawner a stand-in for the process start.
 */
final class MetricsWarmSpawnerTest extends KnossosTestCase
{
    private string|false $environment = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->environment = getenv(MetricsWarmSpawner::DISABLE_ENV);
    }

    protected function tearDown(): void
    {
        putenv($this->environment === false ? MetricsWarmSpawner::DISABLE_ENV : MetricsWarmSpawner::DISABLE_ENV . '=' . $this->environment);
        parent::tearDown();
    }

    /**
     * A spawner whose process start records the command line instead of running it.
     *
     * @param list<list<string>> $started
     */
    private static function recording(string $database, array &$started, ?Closure $start = null): MetricsWarmSpawner
    {
        return new MetricsWarmSpawner(self::repositoryRoot(), $database, static function (array $command) use (&$started, $start): bool {
            $started[] = $command;

            return $start === null ? true : $start($command);
        });
    }

    #[Group('scan')]
    public function testAnUpgradeOpensTheDatabaseDetachedAndOnlyWhenThereIsOne(): void
    {
        $started = [];
        putenv(MetricsWarmSpawner::DISABLE_ENV . '=0');
        $database = self::scratchPath('upgrade') . '.sqlite';
        self::assertFalse(self::recording($database, $started)->upgrade());
        touch($database);
        self::assertTrue(self::recording($database, $started)->upgrade());

        self::assertCount(1, $started);
        self::assertSame(['list-projects', '--limit=1', '--db=' . $database], array_slice($started[0], -3));
        self::assertContains('-f', $started[0]);
    }

    #[Group('scan')]
    public function testWarmingIsOffByTheEnvironmentOrTheProjectsLimit(): void
    {
        putenv(MetricsWarmSpawner::DISABLE_ENV . '=1');
        assertSame(true, MetricsWarmSpawner::disabled());
        putenv(MetricsWarmSpawner::DISABLE_ENV . '=0');
        assertSame(false, MetricsWarmSpawner::disabled());
        putenv(MetricsWarmSpawner::DISABLE_ENV . '=');
        assertSame(false, MetricsWarmSpawner::disabled());
        putenv(MetricsWarmSpawner::DISABLE_ENV);
        assertSame(false, MetricsWarmSpawner::disabled(new ProjectConfiguration()));
        assertSame(true, MetricsWarmSpawner::disabled(new ProjectConfiguration(warmMetrics: false)));
        assertSame(false, MetricsWarmSpawner::disabled(new ProjectConfiguration(warmMetrics: true)));
    }

    /** The warmer runs as this installation's `warm-metrics`, detached, niced, for the database the scan wrote. */
    #[Group('scan')]
    public function testItStartsTheInstallationsWarmerDetachedForTheDatabase(): void
    {
        $database = self::scratchFile('knossos-warm-db');
        $started = [];

        assertSame(true, self::recording($database, $started)->spawn('project-1'));

        assertCount(1, $started);
        $command = $started[0];
        assertSame(['-f'], array_values(array_intersect($command, ['-f'])));
        assertSame(true, str_ends_with($command[4], 'setsid'));
        assertSame([PHP_BINARY, self::repositoryRoot() . '/bin/knossos', 'warm-metrics', 'project-1', '--foreground', '--db=' . $database], array_slice($command, -6));
        assertSame(true, in_array('-n', $command, true));
        unlink($database);
    }

    #[Group('scan')]
    public function testNoWarmerStartsForADatabaseThatIsNoFile(): void
    {
        $started = [];

        assertSame(false, self::recording(self::scratchPath('knossos-warm-missing') . '/knossos.sqlite', $started)->spawn('project-1'));
        assertSame([], $started);
    }

    /** The process start waits only for its own command, which `setsid -f` ends once it has forked. */
    #[Group('scan')]
    public function testDetachRunsTheCommandWithItsOutputDiscarded(): void
    {
        $marker = self::scratchPath('knossos-warm-marker');

        assertSame(true, MetricsWarmSpawner::detach(['/bin/sh', '-c', 'echo started > "$1"; echo noise', 'sh', $marker]));
        assertSame("started\n", file_get_contents($marker));
        assertSame(false, MetricsWarmSpawner::detach(['/bin/sh', '-c', 'exit 3']));
        unlink($marker);
    }

    /**
     * A scan that publishes starts one warmer for its project; a rescan that
     * found nothing changed starts none, nor does any scan with warming off.
     */
    #[Group('scan')]
    public function testOnlyAScanThatPublishesStartsAWarmer(): void
    {
        putenv(MetricsWarmSpawner::DISABLE_ENV);
        $root = self::scratchPath('knossos-stale-warm');
        $this->copyTree(self::repositoryRoot() . '/tests/Fixtures/turn-brief', $root);
        $database = self::scratchFile('knossos-warm-db');
        $started = [];
        $pdo = $this->freshTestDatabase();
        $service = new ProjectScanService($pdo, self::repositoryRoot(), [$root], warmer: self::recording($database, $started));
        try {
            $first = $service->scan($root);
            assertCount(1, $started);
            assertSame($first->projectId, array_slice($started[0], -3, 1)[0]);

            assertSame('no_change', $service->scan($root)->data['fast_path']);
            assertCount(1, $started);

            putenv(MetricsWarmSpawner::DISABLE_ENV . '=1');
            $service->scan($root, new ScanOptions(snapshotRetention: 7));
            assertCount(1, $started);

            putenv(MetricsWarmSpawner::DISABLE_ENV);
            file_put_contents($root . '/knossos.json', '{"version": 1, "limits": {"warm_metrics": false}}');
            $off = $service->scan($root);
            assertSame(null, $off->data['fast_path'] ?? null);
            assertCount(1, $started);
        } finally {
            $this->removeTempTree($root);
            unlink($database);
        }
    }

    /** Whatever goes wrong starting a warmer, the scan it followed has succeeded and says so. */
    #[Group('scan')]
    public function testAWarmerThatCannotStartNeverFailsTheScan(): void
    {
        putenv(MetricsWarmSpawner::DISABLE_ENV);
        $root = self::scratchPath('knossos-stale-warm');
        $this->copyTree(self::repositoryRoot() . '/tests/Fixtures/turn-brief', $root);
        $database = self::scratchFile('knossos-warm-db');
        $started = [];
        $failing = self::recording($database, $started, static fn(): bool => throw new RuntimeException('no process table'));
        try {
            $result = (new ProjectScanService($this->freshTestDatabase(), self::repositoryRoot(), [$root], warmer: $failing))->scan($root);

            assertCount(1, $started);
            assertSame(true, $result->snapshotId !== '');
        } finally {
            $this->removeTempTree($root);
            unlink($database);
        }
    }

    /** The switch turns off all background work, the upgrade after an update too. */
    #[Group('scan')]
    public function testAnUpgradeIsOffByTheEnvironment(): void
    {
        $started = [];
        $database = self::scratchPath('upgrade') . '.sqlite';
        touch($database);
        putenv(MetricsWarmSpawner::DISABLE_ENV . '=1');

        assertSame(false, self::recording($database, $started)->upgrade());
        assertSame([], $started);
    }

    /** @return iterable<string, array{string|null}> */
    public static function detachers(): iterable
    {
        yield 'with setsid' => ['/usr/bin/setsid'];
        yield 'as on macOS, without it' => [null];
    }

    /**
     * What a hook's time limit does: the caller's whole process group is
     * killed while the job still has work to do, and the job finishes.
     */
    #[Group('scan')]
    #[DataProvider('detachers')]
    public function testADetachedJobOutlivesItsCallersProcessGroup(?string $setsid): void
    {
        if ($setsid !== null && !is_executable($setsid)) {
            self::markTestSkipped('This system has no setsid.');
        }
        $marker = self::scratchPath('knossos-detached');
        $job = ['/bin/sh', '-c', 'echo started > "$1"; sleep 1; echo finished > "$1"', 'job', $marker];
        $command = MetricsWarmSpawner::detached($job, '/bin/sh', $setsid, null);
        // The caller leads a group of its own, so that the signal below cannot reach the test run.
        $caller = [PHP_BINARY, '-r', 'posix_setpgid(0, 0); echo getmypid(), "\n"; passthru($argv[1]); echo "returned\n"; sleep(30);', '--', implode(' ', array_map(escapeshellarg(...), $command)) . ' >/dev/null'];
        $process = proc_open($caller, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($process);

        try {
            $group = (int) fgets($pipes[1]);
            assertSame("returned\n", fgets($pipes[1]), 'The caller goes on while the job runs.');
            self::waitFor($marker, "started\n");
            self::assertSame($group, posix_getpgid($group));
            self::assertNotSame(posix_getpgrp(), $group);
            posix_kill(-$group, SIGTERM);

            self::waitFor($marker, "finished\n");
        } finally {
            fclose($pipes[1]);
            proc_terminate($process, SIGKILL);
            proc_close($process);
            @unlink($marker);
        }
    }

    /** Waits up to five seconds for `$file` to hold `$text`. */
    private static function waitFor(string $file, string $text): void
    {
        for ($try = 0; $try < 250 && @file_get_contents($file) !== $text; ++$try) {
            usleep(20_000);
        }
        assertSame($text, @file_get_contents($file));
    }
}
