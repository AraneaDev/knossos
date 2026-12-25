<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Git;

use Knossos\Git\ProcessGitWorkingTreeProvider;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * What the git providers do with an answer at the edge of what they can read:
 * a log past the output limit, and a path PHP would rather call a number.
 */
#[Group('git')]
final class ProcessGitProviderLimitsTest extends KnossosTestCase
{
    /** One commit touching one file, as `git log -z` writes it with the provider's format. */
    private const LOG = "\0KNOSSOS_COMMIT\x1faaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\x1f2026-07-20T10:00:00+00:00\x1f1784541600\x1fa@test.dev\0\nsrc/a.php\0";

    /**
     * A changed file named in digits alone stays a string. Collected as an
     * array key PHP makes "123" an int, and every consumer is typed for a
     * path.
     */
    public function testAChangedPathOfDigitsAloneStaysAString(): void
    {
        $runner = new RecordingGitRunner(static fn(array $command): string => match (true) {
            in_array('rev-parse', $command, true) => "abc\n",
            in_array('diff', $command, true) => "M\000123\0",
            default => "789\0",
        });

        $result = (new ProcessGitWorkingTreeProvider(runner: $runner))->changes(sys_get_temp_dir(), null, 10, 100);

        self::assertSame(['123', '789'], $result['paths']);
    }

    /**
     * The budget is the whole query's: each git command is given what is
     * left of one deadline, not the whole budget again. A clock 100 ms on at
     * each command leaves the four commands 900, 800, 700 and 600 of 1,000.
     */
    public function testTheCommandsShareOneDeadline(): void
    {
        $runner = new RecordingGitRunner(static fn(array $command): string => match (true) {
            in_array('--is-inside-work-tree', $command, true) => "true\n",
            in_array('rev-parse', $command, true) => "abc\n",
            default => '',
        });
        $reads = 0;
        $clock = static function () use (&$reads): int {
            return ($reads++) * 100 * 1_000_000;
        };

        (new ProcessGitWorkingTreeProvider(runner: $runner, clock: $clock))->changes(sys_get_temp_dir(), null, 10, 1000);

        self::assertSame([900, 800, 700, 600], $runner->timeouts);
    }

    public function testNoCommandStartsWhenLessThanOneMillisecondRemains(): void
    {
        $now = 0;
        $clock = static function () use (&$now): int {
            return $now += 600_000;
        };
        $runner = new RecordingGitRunner(static fn(): string => 'true');
        try {
            (new ProcessGitWorkingTreeProvider(runner: $runner, clock: $clock))->changes(sys_get_temp_dir(), null, 10, 1);
        } catch (RuntimeException $error) {
            self::assertStringContainsString('timed out', $error->getMessage());
        }
        self::assertSame([], $runner->timeouts);
    }
}
