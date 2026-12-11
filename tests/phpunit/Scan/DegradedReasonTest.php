<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scan;

use Knossos\Scan\DegradedReason;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The one plain sentence the pane shows for a language the scan dropped:
 * which scanner, and why, without the worker's stderr or the remedy text.
 */
#[Group('scan')]
final class DegradedReasonTest extends KnossosTestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function failures(): iterable
    {
        yield 'timed out' => ['WORKER_TIMEOUT', 'typescript scanner failed: Scanner worker request timed out. Worker stderr: <--- Last few GCs --->', 'typescript scanner failed: the worker request timed out'];
        yield 'did not start' => ['WORKER_START_FAILED', 'rust scanner failed: Unable to start scanner worker.', 'rust scanner failed: the worker did not start'];
        yield 'exited' => ['WORKER_EXITED', 'php scanner failed: Scanner worker exited with code 3.', 'php scanner failed: the worker exited before it answered'];
        yield 'anything else, first part' => ['WORKER_FAILED', 'python scanner failed: Every one of the 4 files was left out. Worker stderr: boom', 'python scanner failed: Every one of the 4 files was left out'];
    }

    #[DataProvider('failures')]
    public function testItSaysWhichScannerFailedAndWhyInPlainWords(string $code, string $message, string $reason): void
    {
        assertSame($reason, DegradedReason::of(['owner' => 'knossos.x', 'code' => $code, 'message' => $message]));
    }

    public function testAMessageWithoutTheUsualOpeningNamesTheOwner(): void
    {
        assertSame('knossos.x scanner failed: the worker request timed out', DegradedReason::of(['owner' => 'knossos.x', 'code' => 'WORKER_TIMEOUT', 'message' => 'odd']));
        assertSame('knossos.x scanner failed: odd', DegradedReason::of(['owner' => 'knossos.x', 'code' => 'WORKER_FAILED', 'message' => 'odd']));
    }

    public function testALongReasonIsCut(): void
    {
        $reason = DegradedReason::of(['owner' => 'knossos.x', 'code' => 'WORKER_FAILED', 'message' => 'php scanner failed: ' . str_repeat('x', 1000)]);

        assertSame(true, strlen($reason) <= 300);
    }
}
