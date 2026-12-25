<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use Knossos\Cancellation\CancellationToken;
use Knossos\Cancellation\WorkBudget;
use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use PDO;

/** One admission clock and work allowance shared by the request's child queries. */
final class RequestBudget extends WorkBudget
{
    private ?CancellationToken $cancellation = null;
    private bool $claimed = false;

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
        if ($this->claimed || $this->waitMs() === 0 || $this->workLimit() !== null) {
            return false;
        }
        $this->claimed = true;
        return true;
    }

    /** No query started, so neither the snapshot nor its freshness is known. */
    public function exhausted(string $projectId): ResultEnvelope
    {
        return ResultFactory::analysis(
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
