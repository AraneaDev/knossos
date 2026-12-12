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
    private int $completed = 0;

    /** The highest count said so far; null until {@see begin()}. */
    private ?int $shown = null;

    /**
     * The requests under way, by the worker each was sent to: its files, how
     * many of them the worker has answered, and how many its own progress
     * reports put behind it.
     *
     * @var array<int, array{files: int, received: int, reported: int}>
     */
    private array $requests = [];

    /**
     * @param ?ScanProgress $progress where the counts go; null says nothing
     * @param int $total every file of the language in this pass
     */
    public function __construct(
        private readonly ?ScanProgress $progress,
        private readonly string $language,
        private readonly int $total,
    ) {}

    /** Says the language's first count: the `$cached` files the cache answers are done before any request. */
    public function begin(int $cached): void
    {
        $this->completed = $this->shown = $cached;
        $this->progress?->parsed($this->language, $cached, $this->total);
    }

    /**
     * Passes one request's answers through, counting each as it arrives, and
     * the request's `$requested` files once the worker answered all of them.
     *
     * @template T
     * @param iterable<T> $answers
     * @param int $worker which of the language's workers answers, when it has several
     * @return Generator<int, T>
     */
    public function through(iterable $answers, int $requested, int $worker = 0): Generator
    {
        $this->requests[$worker] = ['files' => $requested, 'received' => 0, 'reported' => 0];
        foreach ($answers as $answer) {
            ++$this->requests[$worker]['received'];
            $this->showRequests();
            yield $answer;
        }
        $this->completed += $requested;
        unset($this->requests[$worker]);
        $this->showRequests();
    }

    /**
     * Takes a worker's report on the request under way: of its files, how
     * many it has type-checked and how many it has collected the facts of.
     * A worker that holds every answer until the whole request is done (the
     * TypeScript worker does) moves the count only this way. Checking and
     * collecting count half each; a file counts once its answer arrives.
     */
    public function reported(int $checked, int $collected, int $worker = 0): void
    {
        if (isset($this->requests[$worker])) {
            $this->requests[$worker]['reported'] = intdiv(max(0, $checked) + max(0, $collected), 2);
            $this->showRequests();
        }
    }

    /**
     * Says every file is done, unless that was said: the left-out ones too,
     * which no answer counted, and all of a language that failed, which the
     * scan has given up on. Nothing for a language that never began, such as
     * one whose worker did not start.
     */
    public function finish(): void
    {
        $this->show($this->total);
    }

    /** Says the requests under way as far as their answers or the workers' reports put them, whichever is further. */
    private function showRequests(): void
    {
        $this->show($this->completed + array_sum(array_map(static fn(array $r): int => min(max($r['received'], $r['reported']), $r['files']), $this->requests)));
    }

    /** Says `$done` when it is more than was said before, never past the total; nothing before {@see begin()}. */
    private function show(int $done): void
    {
        $done = min($done, $this->total);
        if ($this->shown !== null && $done > $this->shown) {
            $this->shown = $done;
            $this->progress?->parsed($this->language, $done, $this->total);
        }
    }
}
