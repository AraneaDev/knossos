<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use InvalidArgumentException;
use Knossos\Cancellation\CancellationToken;
use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
use PDO;

/** One admission clock and work allowance shared by the request's child queries. */
final class RequestBudget
{
    private ?CancellationToken $cancellation = null;
    private bool $claimed = false;
    private readonly int $end;
    private readonly int $workEnd;

    /** @var array<string, int> */
    private array $left = ['nodes' => QueryBounds::MAX_NODES, 'edges' => QueryBounds::MAX_EDGES, 'paths' => QueryBounds::MAX_NODES];

    private function __construct(public readonly int $timeoutMs, private readonly Closure $nowNs, int $admittedNs)
    {
        $this->end = $admittedNs + $timeoutMs * 1_000_000;
        $this->workEnd = $this->end - min(25_000_000, $timeoutMs * 50_000);
    }

    /** Start now, or at the admission timestamp when preflight had to resolve a default. */
    public static function start(int $timeoutMs, Closure $nowNs, ?int $admittedNs = null): self
    {
        return new self($timeoutMs, $nowNs, $admittedNs ?? $nowNs());
    }

    /** Whole milliseconds still available, including the formatting reserve. */
    public function remainingMs(): int
    {
        return max(0, intdiv($this->end - ($this->nowNs)(), 1_000_000));
    }

    /** Absolute child deadline. Never reset a parent's clock. */
    public function deadline(int $timeoutMs): int
    {
        return min($this->workEnd, ($this->nowNs)() + $timeoutMs * 1_000_000);
    }

    /**
     * Whether only the formatting reserve remains.
     * @phpstan-impure
     */
    public function spent(): bool
    {
        return ($this->nowNs)() >= $this->workEnd;
    }

    /** Whole milliseconds available for a blocking operation. */
    public function waitMs(): int
    {
        return max(0, intdiv($this->workEnd - ($this->nowNs)(), 1_000_000));
    }

    /** Keep the connection's own tighter limit and restore it even on cancellation. */
    public function run(PDO $pdo, Closure $work, string $projectId = ''): ResultEnvelope
    {
        $previous = (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn();
        try {
            $this->clampWait($pdo, $previous);
            return $work();
        } catch (\PDOException $error) {
            return $this->contention($error, $projectId);
        } finally {
            $pdo->exec('PRAGMA busy_timeout = ' . $previous);
        }
    }

    /** Convert a bounded lock wait to an inconclusive answer. Preserve unrelated SQL errors. */
    public function contention(\PDOException $error, string $projectId = ''): ResultEnvelope
    {
        if (!in_array($error->errorInfo[1] ?? null, [5, 6], true)) {
            throw $error;
        }
        return $this->exhausted($projectId);
    }

    /** Shorten the SQLite lock wait after preflight or a refresh. */
    public function clampWait(PDO $pdo, ?int $previous = null): void
    {
        $previous ??= (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn();
        $pdo->exec('PRAGMA busy_timeout = ' . min($previous, $this->waitMs()));
    }

    /** Remaining units for a bounded walk. */
    public function allowance(string $counter): int
    {
        return $this->left[$counter] ?? throw new InvalidArgumentException('Unknown work counter.');
    }

    /** Debit completed work without allowing a child to overdraw its parent. */
    public function charge(string $counter, int $amount): bool
    {
        if ($amount < 0 || $amount > $this->allowance($counter)) {
            return false;
        }
        $this->left[$counter] -= $amount;
        return true;
    }

    /** The first work allowance that prevents another impact read. */
    public function workLimit(): ?string
    {
        foreach (['nodes' => 'node_limit', 'edges' => 'edge_limit', 'paths' => 'path_limit'] as $counter => $reason) {
            if ($this->allowance($counter) === 0) {
                return $reason;
            }
        }
        return null;
    }

    /**
     * Check the clock and counters before each auxiliary graph read.
     * @phpstan-impure
     */
    public function stopReason(): ?string
    {
        return $this->spent() ? 'time_limit' : $this->workLimit();
    }

    /** Supply a per-chunk checkpoint without coupling storage to query services. */
    public function checkpoint(): Closure
    {
        return $this->stopReason(...);
    }

    /** Only an unread direct chunk can use the last tenth of work time, capped at 25 ms. */
    public function directWindow(int $now, int $deadline): bool
    {
        $remaining = min($this->workEnd, $deadline) - $now;
        return $remaining >= 1_000_000 && $remaining <= min(25_000_000, $this->timeoutMs * 100_000);
    }

    /** Poll the transport again before starting recovery. */
    public function watchCancellation(CancellationToken $token): void
    {
        $this->cancellation = $token;
    }

    /** Sibling walks must keep their saved evidence once a direct fallback runs. */
    public function fallbackClaimed(): bool
    {
        return $this->claimed;
    }

    /** Allow one cheaper retry only while work and a full millisecond remain. */
    public function claimFallback(): bool
    {
        $this->cancellation?->throwIfCancelled();
        if ($this->claimed || $this->waitMs() === 0 || min($this->left) === 0) {
            return false;
        }
        $this->claimed = true;
        return true;
    }

    /** No query started, so neither the snapshot nor its freshness is known. */
    public function exhausted(string $projectId): ResultEnvelope
    {
        return new ResultEnvelope(
            $projectId,
            '',
            'The request deadline expired before the search could run.',
            [],
            truncated: true,
            staleness: ['state' => 'unverified', 'guidance' => 'The request deadline expired.'],
            answer: Answer::inconclusive('time_limit'),
            bounds: ['timeout_ms' => $this->timeoutMs],
        );
    }
}
