<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;

/**
 * Where a dashboard read is, as `knossos dashboard --progress` writes it to
 * stderr: one JSON object per line, as each step begins,
 *
 *     {"event":"progress","stage":"read","step":"fan-in","language":null,"done":2,"total":5,"elapsed_ms":15210}
 *
 * the shape of a scan's progress ({@see \Knossos\Scan\ScanProgress}) with the
 * step named beside it, so one reader takes both.
 */
final class ReadProgress
{
    /** The steps of a dashboard read, in order. The first takes about half of a cold one. */
    public const STEPS = ['health', 'fan-in', 'boundaries', 'findings', 'trend'];

    private readonly int $started;

    /** @param Closure(string): void $write takes one event, without its newline */
    public function __construct(private readonly Closure $write)
    {
        $this->started = hrtime(true);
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

    /**
     * Says the read began `$step`.
     *
     * @param value-of<self::STEPS> $step
     */
    public function begin(string $step): void
    {
        ($this->write)(json_encode([
            'event' => 'progress',
            'stage' => 'read',
            'step' => $step,
            'language' => null,
            'done' => (int) array_search($step, self::STEPS, true) + 1,
            'total' => count(self::STEPS),
            'elapsed_ms' => intdiv(hrtime(true) - $this->started, 1_000_000),
        ], JSON_THROW_ON_ERROR));
    }
}
