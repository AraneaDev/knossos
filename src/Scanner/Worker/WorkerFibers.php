<?php

declare(strict_types=1);

namespace Knossos\Scanner\Worker;

use Closure;
use Fiber;
use Throwable;
use WeakMap;

/**
 * Drives several workers' conversations at once from one PHP process.
 *
 * PHP has no threads, but every worker is a process of its own and the host
 * spends nearly all of a request waiting on that process's pipes. So each
 * task runs in a fiber, and the one place a conversation waits
 * ({@see select()}, which {@see NdjsonRpcChannel} goes through) hands control
 * back here instead of blocking. This loop then waits on the pipes of every
 * waiting task in one `stream_select()` and resumes them all, each of which
 * polls its own pipes again and either carries on or waits once more.
 *
 * Outside a fiber this class drives, {@see select()} is a plain blocking
 * `stream_select()`, so every other caller of a channel is unaffected, and a
 * fiber someone else started is never suspended from here.
 */
final class WorkerFibers
{
    /**
     * How long a task may keep the process while its own pipes stay ready.
     *
     * A worker that writes faster than its facts are decoded never leaves
     * its task waiting, so without a turn of its own the other workers would
     * fill their pipes and stall until it was done.
     */
    private const SLICE_NS = 20_000_000;

    /** @var WeakMap<Fiber<mixed, mixed, mixed, mixed>, int|float>|null the fibers {@see run()} started and may suspend, with when each last got the process */
    private static ?WeakMap $driven = null;

    /**
     * Wait for a worker's pipes like `stream_select()`, yielding to the other
     * tasks while nothing is ready when called from a task {@see run()} drives.
     *
     * @param list<resource>|null $read
     * @param list<resource>|null $write
     * @param int $waitNs how long to wait at most, in nanoseconds
     * @return int|false how many descriptors are ready, 0 when the wait ran out, false on a select failure
     */
    public static function select(?array &$read, ?array &$write, int $waitNs): int|false
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null || !isset(self::$driven[$fiber])) {
            return self::poll($read, $write, $waitNs);
        }
        $until = hrtime(true) + $waitNs;
        while (true) {
            $readable = $read;
            $writable = $write;
            $selected = self::poll($readable, $writable, 0);
            if (is_int($selected) && $selected > 0 && hrtime(true) - self::$driven[$fiber] >= self::SLICE_NS) {
                // Its pipes are still ready after it resumes: this only lets
                // the others take a turn first.
                Fiber::suspend([[], [], 0]);
                continue;
            }
            if ($selected !== 0 || hrtime(true) >= $until) {
                $read = $readable;
                $write = $writable;

                return $selected;
            }
            Fiber::suspend([$read ?? [], $write ?? [], $until]);
        }
    }

    /**
     * Run the tasks, at most `$limit` at a time, started in the order given.
     *
     * Every task runs to its end, also after another has thrown: a task is
     * the one to notice a sibling's failure (through a cancellation the
     * caller shares between them) and to stop, so none is left suspended with
     * a worker half way through a request. No task is started after one has
     * thrown, and the first throwable, in the order they were thrown, is
     * rethrown once every started task has ended.
     *
     * @template TKey of array-key
     * @template TResult
     * @param array<TKey, Closure(): TResult> $tasks
     * @return array<TKey, TResult> each task's return value, in the order of `$tasks`
     */
    public static function run(array $tasks, int $limit): array
    {
        $limit = max(1, $limit);
        /** @var array<TKey, Fiber<mixed, mixed, mixed, mixed>> $running */
        $running = [];
        /** @var array<TKey, array{0: array<mixed>, 1: array<mixed>, 2: int}> $waits */
        $waits = [];
        $results = [];
        $failure = null;
        $pending = $tasks;
        while ($pending !== [] || $running !== []) {
            while ($failure === null && $pending !== [] && count($running) < $limit) {
                $key = array_key_first($pending);
                $fiber = new Fiber($pending[$key]);
                unset($pending[$key]);
                $running[$key] = $fiber;
                $failure = self::step($key, $fiber, $running, $waits, $results, $failure);
            }
            if ($failure !== null) {
                $pending = [];
            }
            if ($running === []) {
                continue;
            }
            self::waitForAny($waits);
            foreach ($running as $key => $fiber) {
                $failure = self::step($key, $fiber, $running, $waits, $results, $failure);
            }
        }
        if ($failure !== null) {
            throw $failure;
        }

        return array_replace(array_intersect_key($tasks, $results), $results);
    }

    /**
     * Start or resume one task and record where it got to: waiting, done, or failed.
     *
     * @template TKey of array-key
     * @param TKey $key
     * @param Fiber<mixed, mixed, mixed, mixed> $fiber
     * @param array<TKey, Fiber<mixed, mixed, mixed, mixed>> $running
     * @param array<TKey, array{0: array<mixed>, 1: array<mixed>, 2: int}> $waits
     * @param array<TKey, mixed> $results
     * @return ?Throwable the first failure of the run so far
     */
    private static function step(int|string $key, Fiber $fiber, array &$running, array &$waits, array &$results, ?Throwable $failure): ?Throwable
    {
        self::$driven ??= new WeakMap();
        self::$driven[$fiber] = hrtime(true);
        try {
            $wait = $fiber->isStarted() ? $fiber->resume() : $fiber->start();
        } catch (Throwable $error) {
            unset($running[$key], $waits[$key]);

            return $failure ?? $error;
        }
        if ($fiber->isTerminated()) {
            unset($running[$key], $waits[$key]);
            $results[$key] = $fiber->getReturn();

            return $failure;
        }
        $waits[$key] = is_array($wait) && is_array($wait[0] ?? null) && is_array($wait[1] ?? null) && is_int($wait[2] ?? null)
            ? [$wait[0], $wait[1], $wait[2]]
            : [[], [], 0];

        return $failure;
    }

    /**
     * Block until a pipe any waiting task waits on is ready, or the first of
     * their waits runs out.
     *
     * A pipe a task's worker no longer has (a worker stopped while its task
     * waited) is not handed to `stream_select()`, which would throw for it:
     * the task is resumed at once to find that out for itself.
     *
     * @param array<array-key, array{0: array<mixed>, 1: array<mixed>, 2: int}> $waits
     */
    private static function waitForAny(array $waits): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber !== null && isset(self::$driven[$fiber]) && hrtime(true) - self::$driven[$fiber] >= self::SLICE_NS) {
            // Its own tasks may never all be waiting: its siblings still get their turn.
            Fiber::suspend([[], [], 0]);
        }
        $read = $write = [];
        $until = PHP_INT_MAX;
        foreach ($waits as [$readable, $writable, $deadline]) {
            foreach ([$readable, $writable] as $side => $streams) {
                foreach ($streams as $stream) {
                    if (!is_resource($stream)) {
                        return;
                    }
                    if ($side === 0) {
                        $read[] = $stream;
                    } else {
                        $write[] = $stream;
                    }
                }
            }
            $until = min($until, $deadline);
        }
        $remaining = $until - hrtime(true);
        if ($remaining <= 0 || ($read === [] && $write === [])) {
            return;
        }
        // Through select(): tasks run from within a task wait in its turn, so its siblings go on meanwhile.
        self::select($read, $write, $remaining);
    }

    /**
     * One `stream_select()`, its warnings suppressed: a failure is told by the result.
     *
     * @param list<resource>|null $read
     * @param list<resource>|null $write
     */
    private static function poll(?array &$read, ?array &$write, int $waitNs): int|false
    {
        // A pipe closed under its waiter (a worker another task stopped) is
        // a failed wait, which stream_select() would skip as if never given.
        foreach ([...($read ?? []), ...($write ?? [])] as $stream) {
            if (!is_resource($stream)) {
                return false;
            }
        }
        // stream_select() refuses to be given nothing to wait on.
        if (($read ?? []) === [] && ($write ?? []) === []) {
            usleep(intdiv($waitNs, 1_000));

            return 0;
        }
        $except = null;

        return @stream_select($read, $write, $except, intdiv($waitNs, 1_000_000_000), intdiv($waitNs % 1_000_000_000, 1_000));
    }
}
