<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Watch;

use Knossos\Cancellation\CancellationToken;
use Knossos\Cancellation\ScanCancelledException;
use Knossos\Scan\ScanProcessException;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Watch\ProcessScanner;
use Knossos\Watch\ScanTimeoutException;

use function PHPUnit\Framework\assertGreaterThan;
use function PHPUnit\Framework\assertLessThan;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertStringContainsString;

use PHPUnit\Framework\Attributes\Group;

/**
 * The watcher's scan processes are bounded: a scan past its time limit, or
 * one whose watcher is shutting down, is stopped together with whatever it
 * started, and the watcher still beats while one runs.
 */
final class ProcessScannerTest extends KnossosTestCase
{
    /** Where the hung scan writes the process id of what it started. */
    private string $pidFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('pcntl_signal')) {
            self::markTestSkipped('ext-pcntl is not loaded; the hung scan cannot ignore the request to stop.');
        }
        $this->pidFile = self::scratchPath('knossos-stale') . '.pid';
    }

    protected function tearDown(): void
    {
        @unlink($this->pidFile);
        parent::tearDown();
    }

    /** The installation whose `bin/knossos scan` never finishes. */
    private static function hung(): string
    {
        return self::repositoryRoot() . '/tests/Fixtures/hung-scan';
    }

    /**
     * Whether the process the hung scan started is still there, after a moment for the kill to land.
     *
     * @phpstan-impure
     */
    private function startedProcessAlive(): bool
    {
        $pid = (int) @file_get_contents($this->pidFile);
        assertGreaterThan(1, $pid);
        usleep(100_000);
        return file_exists('/proc/' . $pid) && !str_contains((string) @file_get_contents('/proc/' . $pid . '/stat'), ') Z ');
    }

    #[Group('watch')]
    public function testTheWatchersScanDoesNotStartEnrichers(): void
    {
        // An installation whose `bin/knossos` only records the argv it was given. ProcessScanner hands the
        // scan nothing but argv, so the stand-in writes it to the one path it is sure to receive: the
        // `--db=` value, which this test sets to $this->pidFile and reads back. The same side channel the
        // hung-scan fixture uses for its child's pid.
        $installation = self::scratchPath('knossos-stale-argv');
        mkdir($installation . '/bin', 0o777, true);
        file_put_contents($installation . '/bin/knossos', "<?php\nforeach (\$argv as \$a) { if (str_starts_with(\$a, '--db=')) { file_put_contents(substr(\$a, 5), json_encode(\$argv)); } }\nexit(1);\n");
        try {
            try {
                (new ProcessScanner($installation, $this->pidFile, 10_000))->scan('/nowhere', 'incremental');
            } catch (\Throwable) {
                // The stand-in fails every scan; only the argv matters here.
            }
            $argv = json_decode((string) file_get_contents($this->pidFile), true);
            assertSame(true, in_array('--no-enrichers', $argv, true), json_encode($argv));
        } finally {
            $this->removeTempTree($installation);
        }
    }

    /** Progress lines are handed on whole, however the pipe cuts them, and never reach the account of a failure. */
    #[Group('watch')]
    public function testAScansProgressIsHandedOnAndKeptOutOfItsError(): void
    {
        $installation = self::scratchPath('knossos-stale-progress');
        mkdir($installation . '/bin', 0o777, true);
        $body = <<<'PHP'
            <?php
            $say = static function (string $text): void { fwrite(STDERR, $text); usleep(60_000); };
            $say('{"event":"progress","stage":"discover"}' . "\n" . '{"event":"prog');
            $say('ress","stage":"parse","done":3}' . "\nPHP Warning: odd\n");
            $say(in_array('--progress', $argv, true) ? 'asked for progress' : 'not asked');
            exit(1);
            PHP;
        file_put_contents($installation . '/bin/knossos', $body);
        $events = [];
        $progress = static function (array $event) use (&$events): void {
            $events[] = $event;
        };
        try {
            (new ProcessScanner($installation, $this->pidFile, 10_000, progress: $progress))->scan('/nowhere');
            self::fail('The failed scan returned.');
        } catch (ScanProcessException $failed) {
            assertStringContainsString('asked for progress', $failed->getMessage());
            assertSame(false, str_contains($failed->getMessage(), 'event'), $failed->getMessage());
        } finally {
            $this->removeTempTree($installation);
        }
        assertSame([['event' => 'progress', 'stage' => 'discover'], ['event' => 'progress', 'stage' => 'parse', 'done' => 3]], $events);
    }

    #[Group('watch')]
    public function testAScanPastItsLimitIsStoppedWithWhatItStarted(): void
    {
        $beats = 0;
        $scanner = new ProcessScanner(self::hung(), $this->pidFile, 1_000, null, static function () use (&$beats): void {
            ++$beats;
        }, 200);
        $started = hrtime(true);
        try {
            $scanner->scan('/nowhere');
            self::fail('The hung scan returned.');
        } catch (ScanTimeoutException $stopped) {
            // Its own class, so the watcher can count timeouts apart from other failures.
            assertStringContainsString('ran past its 1 s limit', $stopped->getMessage());
        }
        // The limit, the grace for a scan that ignores the request to stop, and no more.
        assertLessThan(6_000, intdiv(hrtime(true) - $started, 1_000_000));
        assertGreaterThan(2, $beats);
        assertSame(false, $this->startedProcessAlive());
    }

    #[Group('watch')]
    public function testAScanIsStoppedWhenItsWatcherShutsDownOrIsOrphaned(): void
    {
        $cancellation = new CancellationToken();
        $calls = 0;
        $scanner = new ProcessScanner(self::hung(), $this->pidFile, 60_000, null, static function () use (&$calls, $cancellation): void {
            if (++$calls === 3) {
                $cancellation->cancel();
            }
        }, 100);
        try {
            $scanner->scan('/nowhere', null, $cancellation);
            self::fail('The hung scan returned.');
        } catch (ScanCancelledException) {
        }
        assertSame(false, $this->startedProcessAlive());
        $orphaned = new ProcessScanner(self::hung(), $this->pidFile, 60_000, static fn(): bool => false);
        try {
            $orphaned->scan('/nowhere');
            self::fail('The hung scan returned.');
        } catch (ScanCancelledException) {
        }
        assertSame(false, $this->startedProcessAlive());
    }
}
