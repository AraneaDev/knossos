<?php

declare(strict_types=1);

namespace Knossos\Scan;

use Closure;
use Knossos\Cancellation\CancellationToken;

/**
 * The progress events `knossos scan --progress` and `knossos rescan --progress`
 * write to stderr while a scan runs: one JSON object per line, written whole,
 *
 *     {"event":"progress","stage":"parse","language":"python","done":812,"total":2042,"elapsed_ms":95210}
 *
 * with `stage` one of `discover`, `plan`, `parse`, `reconcile`, `commit`,
 * `heartbeat` and `done`. A reader that hears nothing for longer than the
 * heartbeat interval may take the scan for stuck.
 *
 * PHP has no threads, so a heartbeat cannot run beside the scan. It rides on
 * the loops that already wait instead: {@see watching()} wraps the scan's
 * cancellation token, which the worker channel polls every 100 ms while it
 * waits for an answer, and {@see tick()} is what the commit's statements call.
 * Each says a heartbeat once the interval has passed with nothing else said.
 */
final class ScanProgress
{
    /**
     * How long the scan may go without a line before a heartbeat says it is
     * alive. A reader waits five seconds; the rest of them are for the
     * stretches no loop polls, such as the commit statement itself.
     */
    public const HEARTBEAT_MS = 1000;

    /** The shortest gap between two parse counts of one language; its first and last are never held back. */
    public const PARSE_MS = 250;

    private readonly Closure $clock;
    private readonly int $started;
    private int $lastLine;
    private int $lastParse;
    private ?string $language = null;
    private ?int $done = null;
    private ?int $total = null;

    /**
     * @param Closure(string): void $write takes one event, without its newline
     * @param int $heartbeatMs see {@see self::HEARTBEAT_MS}
     * @param int $parseMs see {@see self::PARSE_MS}
     * @param (Closure(): int)|null $clock nanoseconds on a monotonic clock; hrtime() unless a test stands in
     */
    public function __construct(
        private readonly Closure $write,
        private readonly int $heartbeatMs = self::HEARTBEAT_MS,
        private readonly int $parseMs = self::PARSE_MS,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn(): int => hrtime(true);
        $this->started = $this->lastLine = $this->lastParse = ($this->clock)();
    }

    /**
     * Progress written to `$stream`, each event one line flushed as it is written.
     *
     * @param resource $stream
     */
    public static function toStream($stream): self
    {
        return new self(static function (string $line) use ($stream): void {
            fwrite($stream, $line . "\n");
            fflush($stream);
        });
    }

    /** Says the scan entered `$stage`, with the language and counts it is about, if any. */
    public function stage(string $stage, ?string $language = null, ?int $done = null, ?int $total = null): void
    {
        [$this->language, $this->done, $this->total] = [$language, $done, $total];
        $this->emit($stage);
    }

    /**
     * Says how many of a language's files are parsed. Held back while the
     * language's last count is younger than the parse interval, unless it is
     * the language's first or its last; a heartbeat still carries it.
     */
    public function parsed(string $language, int $done, int $total): void
    {
        $now = ($this->clock)();
        $due = $language !== $this->language || $done >= $total || $now - $this->lastParse >= $this->parseMs * 1_000_000;
        [$this->language, $this->done, $this->total] = [$language, $done, $total];
        if ($due) {
            $this->lastParse = $now;
            $this->emit('parse');
        }
    }

    /** Says the scan is alive when nothing was said for the heartbeat interval; otherwise nothing. */
    public function tick(): void
    {
        if (($this->clock)() - $this->lastLine >= $this->heartbeatMs * 1_000_000) {
            $this->emit('heartbeat');
        }
    }

    /**
     * A token that ticks on every poll and is cancelled when `$token` is.
     * Every loop that checks for cancellation while it waits then keeps the
     * heartbeat going without knowing about it.
     */
    public function watching(?CancellationToken $token): CancellationToken
    {
        return new CancellationToken(function () use ($token): bool {
            $this->tick();

            return $token?->isCancelled() ?? false;
        });
    }

    /** Writes one event for `$stage` with the language and counts last known. */
    private function emit(string $stage): void
    {
        $this->lastLine = ($this->clock)();
        ($this->write)(json_encode([
            'event' => 'progress',
            'stage' => $stage,
            'language' => $this->language,
            'done' => $this->done,
            'total' => $this->total,
            'elapsed_ms' => intdiv($this->lastLine - $this->started, 1_000_000),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
