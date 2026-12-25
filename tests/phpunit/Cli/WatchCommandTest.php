<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Cli;

use Knossos\Cli\CliCommandContext;
use Knossos\Cli\CliInputLoader;
use Knossos\Cli\CliOptionParser;
use Knossos\Cli\Command\WatchCommand;
use Knossos\Result\ResultEnvelope;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertContains;
use function PHPUnit\Framework\assertFalse;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/** `watch --shared`: the mod's live watcher answers every refusal as an event, exits 0 and never creates a database. */
final class WatchCommandTest extends KnossosTestCase
{
    #[Group('cli')]
    public function testTheSharedWatcherIsAnOptionOfWatch(): void
    {
        assertContains('shared', (new WatchCommand())->allowedOptions('watch'));
    }

    #[Group('cli')]
    public function testASharedWatcherWithNoDatabaseIsRefusedAndCreatesNone(): void
    {
        $directory = self::scratchPath('knossos-stale');
        mkdir($directory);
        try {
            $context = new CliCommandContext(new CliOptionParser(), new CliInputLoader(), new RuntimeFactory(self::repositoryRoot()), ':memory:');
            ob_start();
            $status = (new WatchCommand())->run('watch', [$directory], ['shared' => ['true'], 'db' => [$directory . '/knossos.sqlite']], $context);
            $lines = array_values(array_filter(explode("\n", (string) ob_get_clean())));
            assertSame(0, $status);
            assertSame([['event' => 'refused', 'status' => 'unscanned']], array_map(static fn(string $l): mixed => json_decode($l, true), $lines));
            assertFalse(file_exists($directory . '/knossos.sqlite'));
        } finally {
            $this->removeTempTree($directory);
        }
    }

    #[Group('cli')]
    public function testInvalidLimitsThrowLocallyAndStopSharedWatchWithEvents(): void
    {
        $root = self::scratchDirectory();
        $database = self::scratchPath('watch') . '.sqlite';
        $context = new CliCommandContext(new CliOptionParser(), new CliInputLoader(), new RuntimeFactory(self::repositoryRoot()), $database);
        $watch = new WatchCommand();
        $error = self::captureThrown(
            static fn() => $watch->run('watch', [$root], ['max-queue' => ['0']], $context),
            \InvalidArgumentException::class,
        );
        self::assertSame('--max-queue must be between 1 and 10000.', $error->getMessage());
        self::assertFileExists($database);
        ob_start();
        try {
            $exit = $watch->run('watch', [$root], ['shared' => [''], 'db' => [$database], 'debounce-ms' => ['-1']], $context);
            $events = explode("\n", trim((string) ob_get_contents()));
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit);
        self::assertSame([
            ['event' => 'error', 'message' => '--debounce-ms must be between 0 and 60000.', 'retryable' => false],
            ['event' => 'stopped', 'reason' => 'error'],
        ], array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $events));
    }

    /**
     * A watch that stopped on a failure no retry could fix exited 0, or (when
     * the initial scan failed) 2 before it emitted anything: the exit code now
     * follows the stop reason the result carries.
     */
    #[Group('cli')]
    public function testAWatchThatStoppedOnAnErrorExitsWithTheErrorCode(): void
    {
        $result = static fn(string $reason): ResultEnvelope => new ResultEnvelope('p', 's', 'Watch stopped.', ['stopped_reason' => $reason]);

        assertSame(2, WatchCommand::exitCode($result('error')));
        foreach (['cancelled', 'poll_limit', 'orphaned'] as $reason) {
            assertSame(0, WatchCommand::exitCode($result($reason)));
        }
        assertSame(0, WatchCommand::exitCode(new ResultEnvelope('p', 's', 'Watch stopped.', [])));
    }
}
