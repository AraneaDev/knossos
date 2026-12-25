<?php

declare(strict_types=1);

namespace Knossos\Cancellation;

use Closure;
use InvalidArgumentException;
use PDO;

/** Monotonic deadline and work allowances for graph traversal, history and result preparation. */
class WorkBudget implements Deadline
{
    public const MAX_EDGES = 500_000;
    public const MAX_NODES = 200_000;

    private readonly int $end;
    protected readonly int $workEnd;

    /** @var array<string, int> */
    private array $left = ['nodes' => self::MAX_NODES, 'edges' => self::MAX_EDGES, 'paths' => self::MAX_NODES];

    final protected function __construct(public readonly int $timeoutMs, private readonly Closure $nowNs, int $admittedNs)
    {
        $this->end = $admittedNs + $timeoutMs * 1_000_000;
        $this->workEnd = $this->end - min(25_000_000, $timeoutMs * 50_000);
    }

    /** Start now, or at the admission timestamp when preflight had to resolve a default. */
    public static function start(int $timeoutMs, Closure $nowNs, ?int $admittedNs = null): static
    {
        return new static($timeoutMs, $nowNs, $admittedNs ?? $nowNs());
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
}
