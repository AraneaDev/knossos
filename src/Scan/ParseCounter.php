<?php

declare(strict_types=1);

namespace Knossos\Scan;

use Generator;

/**
 * One language's parse count for {@see ScanProgress}: how many of its files
 * are answered, out of all it claims.
 *
 * A file the cache answers is done before any request. A file a worker
 * answers counts when its contribution streams in, so the count moves within
 * a batch and not only between batches. The count never runs backwards: a
 * failed batch is sent again, smaller, and its files are counted only once
 * the retry passes where the failed request had got to.
 */
final class ParseCounter
{
    /** Files in batches the worker answered in full, and the cache's. */
    private int $completed;

    /** The highest count said so far. */
    private int $shown;

    /**
     * @param ?ScanProgress $progress where the counts go; null says nothing
     * @param int $total every file of the language in this pass
     * @param int $cached how many of them the cache answers
     */
    public function __construct(
        private readonly ?ScanProgress $progress,
        private readonly string $language,
        private readonly int $total,
        int $cached,
    ) {
        $this->completed = $this->shown = $cached;
        $progress?->parsed($language, $cached, $total);
    }

    /**
     * Passes one request's answers through, counting each as it arrives, and
     * the request's `$requested` files once the worker answered all of them.
     *
     * @template T
     * @param iterable<T> $answers
     * @return Generator<int, T>
     */
    public function through(iterable $answers, int $requested): Generator
    {
        $received = 0;
        foreach ($answers as $answer) {
            $this->show($this->completed + min(++$received, $requested));
            yield $answer;
        }
        $this->completed += $requested;
        $this->show($this->completed);
    }

    /** Says every file is done, unless that was said: the left-out ones too, which no answer counted. */
    public function finish(): void
    {
        $this->show($this->total);
    }

    /** Says `$done` when it is more than was said before, never past the total. */
    private function show(int $done): void
    {
        $done = min($done, $this->total);
        if ($done > $this->shown) {
            $this->shown = $done;
            $this->progress?->parsed($this->language, $done, $this->total);
        }
    }
}
