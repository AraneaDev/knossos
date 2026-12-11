<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scan;

use Knossos\Scan\ParseCounter;
use Knossos\Scan\ScanProgress;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * One language's parse count: files answered from the cache count as done at
 * once, each answer a worker streams counts one more, and the count never runs
 * backwards when a failed batch is sent again.
 */
#[Group('scan-progress')]
final class ParseCounterTest extends KnossosTestCase
{
    /** @var list<array{int, int}> */
    private array $counts = [];

    public function testCachedFilesAreDoneBeforeAnyRequest(): void
    {
        (new ParseCounter($this->progress(), 'python', 10))->begin(4);

        assertSame([[4, 10]], $this->counts);
    }

    public function testEachStreamedAnswerCountsOneFile(): void
    {
        $counter = new ParseCounter($this->progress(), 'python', 5);
        $counter->begin(0);

        $passed = iterator_to_array($counter->through(['a', 'b', 'c'], 3), false);

        assertSame(['a', 'b', 'c'], $passed);
        assertSame([[0, 5], [1, 5], [2, 5], [3, 5]], $this->counts);
    }

    public function testMoreAnswersThanFilesNeverCountPastTheBatch(): void
    {
        $counter = new ParseCounter($this->progress(), 'typescript', 4);
        $counter->begin(0);

        iterator_to_array($counter->through(['a', 'b', 'c'], 2), false);
        iterator_to_array($counter->through([], 2), false);

        assertSame([0, 1, 2, 4], array_column($this->counts, 0));
    }

    public function testAFailedBatchSentAgainNeverRunsTheCountBackwards(): void
    {
        $counter = new ParseCounter($this->progress(), 'php', 3);
        $counter->begin(0);
        $failing = (static function () {
            yield 'a';
            yield 'b';
            throw new RuntimeException('worker died');
        })();
        try {
            iterator_to_array($counter->through($failing, 3), false);
        } catch (RuntimeException) {
        }

        iterator_to_array($counter->through(['a'], 1), false);

        assertSame([0, 1, 2], array_column($this->counts, 0));
    }

    public function testAWorkersProgressCountsHalfForCheckingAndHalfForCollecting(): void
    {
        $counter = new ParseCounter($this->progress(), 'typescript', 6);
        $counter->begin(2);
        $counter->reported(4, 0);
        $answers = $counter->through((function () use ($counter) {
            $counter->reported(4, 0);
            $counter->reported(4, 4);
            $counter->reported(9, 9);
            yield 'a';
        })(), 4);
        iterator_to_array($answers, false);

        // Before its request, a report has no batch to count in.
        assertSame([2, 4, 6], array_column($this->counts, 0));
    }

    public function testFinishingReportsEveryFileDone(): void
    {
        $counter = new ParseCounter($this->progress(), 'php', 7);
        $counter->begin(1);

        $counter->finish();

        assertSame([[1, 7], [7, 7]], $this->counts);
    }

    public function testFinishingAfterTheCacheAnsweredEverythingSaysItOnce(): void
    {
        $counter = new ParseCounter($this->progress(), 'php', 2);
        $counter->begin(2);
        $counter->finish();

        assertSame([[2, 2]], $this->counts);
    }

    public function testALanguageThatNeverBeganSaysNothingWhenItFinishes(): void
    {
        (new ParseCounter($this->progress(), 'typescript', 4))->finish();

        assertSame([], $this->counts);
    }

    public function testWithoutProgressItOnlyPassesTheAnswersThrough(): void
    {
        $counter = new ParseCounter(null, 'php', 2);
        $counter->begin(0);

        assertSame(['a'], iterator_to_array($counter->through(['a'], 1), false));
        $counter->finish();
        assertSame([], $this->counts);
    }

    /** A progress whose every parse line lands in $this->counts, never throttled. */
    private function progress(): ScanProgress
    {
        return new ScanProgress(
            function (string $line): void {
                $event = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                $this->counts[] = [$event['done'], $event['total']];
            },
            parseMs: 0,
        );
    }
}
