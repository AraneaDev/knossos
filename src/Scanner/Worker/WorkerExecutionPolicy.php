<?php

declare(strict_types=1);

namespace Knossos\Scanner\Worker;

use InvalidArgumentException;

/** Defines the finite execution budget used by production scanner workers. */
final readonly class WorkerExecutionPolicy
{
    public const DEFAULT_REQUEST_TIMEOUT_MS = 30_000;
    public const MIN_REQUEST_TIMEOUT_MS = 1_000;
    public const MAX_REQUEST_TIMEOUT_MS = 120_000;

    /**
     * Longest one scan request may run, however far it gets.
     *
     * The {@see MAX_REQUEST_TIMEOUT_MS} cap counts from the worker's last step
     * forward, not from the start of the request: type-checking one large
     * TypeScript program took over six minutes on a loaded host, file after
     * file, and a fixed two minutes cut it off every time and left the
     * language out of the graph. A worker that keeps reporting progress and
     * never finishes still has to end, so this is that end: thirty minutes,
     * far past any request seen to finish, and short enough that a stuck scan
     * does not hold the project's write lease for an afternoon.
     */
    public const REQUEST_CEILING_MS = 1_800_000;

    /**
     * Most files sent in one scan request.
     *
     * Every request gets its own byte budget and deadline, so a batch is what
     * keeps both proportional to a unit of work rather than to the project.
     * This cap guards the deadline: PHP parses at ~4.2 ms/file, so 400 files is
     * ~1.7 s against the 30 s default. It is a ceiling, not a target — the
     * source-byte budget below usually binds first, and a language whose cost
     * is dominated by whole-program work rather than by file count raises it
     * (see LanguageDescriptor::defaults()).
     */
    public const SCAN_BATCH_FILES = 400;

    /**
     * Most source bytes sent in one scan request, before any adaptation.
     *
     * This is the second guard on `max_output_bytes`, and it is deliberately
     * OPTIMISTIC rather than worst-case, because no static estimate of protocol
     * output survives every codebase. Measured expansion (output bytes / source
     * bytes) over real hand-written code:
     *
     * - KaTeX `src/*.ts`, 38 files / 392 KB — 1.68x
     * - KaTeX + this repository's own worker sources, 366 files / 2.7 MB — 1.81x
     * - this repository's PHP `src/`, 154 files / 1.0 MB — 2.24x
     * - this repository's Python worker and tests, 5 files / 71 KB — 1.88x
     *
     * and over generated corpora of very small files:
     *
     * - benchmark corpus Python, 1,001 files averaging 132 B — 15.69x
     * - benchmark corpus PHP, 1,000 files averaging 175 B — 9.13x
     * - a dense generated TypeScript corpus, 400 files / 1.9 MB — 15.30x
     *
     * The first group is what real projects look like; the second is what a
     * generator produces. The spread is not language-specific — it is dominated
     * by a fixed ~1.8 KB of protocol output per file, which swamps the source
     * term when files are tiny, and by declared-symbol density, which the dense
     * corpus maximises. That is why batches are bounded on BOTH axes: the file
     * cap covers the many-tiny-files regime and this budget covers the
     * large-source regime.
     *
     * Neither axis can be sized for the worst case without making the common
     * case slow, so overflow is handled rather than prevented: see
     * MAX_SCAN_BATCH_HALVINGS.
     */
    public const SCAN_BATCH_SOURCE_BYTES = 4_000_000;

    /**
     * How many times a language's source-byte budget may be halved and the
     * batch retried after `WORKER_OUTPUT_LIMIT`.
     *
     * The budget above is optimistic on purpose, so it will occasionally be
     * wrong — a codebase dense enough in declared symbols emits far more per
     * source byte than any measurement predicted. Rather than sizing every scan
     * for that case, the runner halves the language's budget and re-splits the
     * offending batch, which corrects against the only authority that matters:
     * the cap actually being hit. Four halvings take TypeScript's 3 MB to
     * 187 KB, below even the worst measured density, after which the failure
     * falls through to the per-language degrade path unchanged.
     */
    public const MAX_SCAN_BATCH_HALVINGS = 4;

    /**
     * How many languages' workers a scan runs at once.
     *
     * Two, not one per core: the workers are each other's competition for
     * memory rather than for CPU. The TypeScript worker is allowed a 2 GB heap
     * and a large Python program holds as much again, so two of them at once
     * is already the peak a laptop with a host memory guard can carry, and on
     * the projects where the wait matters (a TypeScript front end beside a
     * Python back end) two is the whole stage. One runs them one after another.
     */
    public const DEFAULT_LANGUAGE_CONCURRENCY = 2;
    public const MAX_LANGUAGE_CONCURRENCY = 8;

    public function __construct(
        public int $requestTimeoutMs = self::DEFAULT_REQUEST_TIMEOUT_MS,
        public ?int $workerMemoryMb = null,
        public int $languageConcurrency = self::DEFAULT_LANGUAGE_CONCURRENCY,
    ) {
        if ($requestTimeoutMs < self::MIN_REQUEST_TIMEOUT_MS || $requestTimeoutMs > self::MAX_REQUEST_TIMEOUT_MS) {
            throw new InvalidArgumentException(sprintf(
                'worker_timeout_ms must be between %d and %d.',
                self::MIN_REQUEST_TIMEOUT_MS,
                self::MAX_REQUEST_TIMEOUT_MS,
            ));
        }
        if ($workerMemoryMb !== null && $workerMemoryMb < 64) {
            throw new InvalidArgumentException('worker_memory_mb must be at least 64.');
        }
        if ($languageConcurrency < 1 || $languageConcurrency > self::MAX_LANGUAGE_CONCURRENCY) {
            throw new InvalidArgumentException(sprintf('language_concurrency must be between 1 and %d.', self::MAX_LANGUAGE_CONCURRENCY));
        }
    }
    /** The resource caps applied to a worker process. */

    public function limits(?string $language = null): WorkerLimits
    {
        // Dense Rust implementations can produce a single 3.1 MB contribution
        // from 246 KB of source. Splitting a batch cannot divide one file.
        if ($language === 'rust') {
            return new WorkerLimits(requestTimeoutMs: $this->requestTimeoutMs, maxLineBytes: 4_000_000);
        }

        return new WorkerLimits(requestTimeoutMs: $this->requestTimeoutMs);
    }

    /**
     * The policy as reported in the scan result, so a timeout is explicable after the fact.
     *
     * Deliberately carries no batch bounds: those are per language and, for the
     * source-byte budget, per scan, so a single pair of numbers here would
     * misreport whichever language actually differed. The scan result reports
     * them per language under `scan_batches` instead.
     *
     * @return array<string, int>
     */
    public function metadata(): array
    {
        $limits = $this->limits();

        return [
            'request_timeout_ms' => $limits->requestTimeoutMs,
            'maximum_request_timeout_ms' => self::MAX_REQUEST_TIMEOUT_MS,
            'max_line_bytes' => $limits->maxLineBytes,
            'rust_max_line_bytes' => $this->limits('rust')->maxLineBytes,
            'max_output_bytes' => $limits->maxOutputBytes,
            'max_stderr_bytes' => $limits->maxStderrBytes,
            'max_scan_batch_halvings' => self::MAX_SCAN_BATCH_HALVINGS,
        ];
    }
}
