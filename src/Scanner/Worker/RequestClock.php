<?php

declare(strict_types=1);

namespace Knossos\Scanner\Worker;

use Knossos\Scanner\Protocol\Protocol;

/**
 * The deadlines of one worker request, in hrtime nanoseconds.
 *
 * Three of them. The inactivity wait ({@see WorkerLimits::$requestTimeoutMs})
 * restarts on every notification. The cap ({@see WorkerLimits::$maxRequestMs})
 * restarts only when the worker moves forward: a contribution, or a
 * `scan/progress` whose `checked` or `collected` rose. A heartbeat, or a
 * report of the same counts, says the worker is alive, not that it is getting
 * anywhere. The ceiling ({@see WorkerLimits::$requestCeilingMs}) never moves,
 * so a worker that trickles forward forever still ends.
 */
final class RequestClock
{
    private int $cap = 0;
    private int $ceiling = 0;
    private int $renewed = 0;
    private int $checked = 0;
    private int $collected = 0;

    public function __construct(private readonly WorkerLimits $limits) {}

    /** Starts a request at `$now`, returning its first inactivity deadline. */
    public function begin(int $now): int
    {
        $this->ceiling = $now + max($this->limits->requestCeilingMs, $this->limits->maxRequestMs) * 1_000_000;
        $this->cap = min($now + max($this->limits->requestTimeoutMs, $this->limits->maxRequestMs) * 1_000_000, $this->ceiling);
        $this->renewed = $this->checked = $this->collected = 0;

        return $now + $this->limits->requestTimeoutMs * 1_000_000;
    }

    /**
     * Takes a frame the worker sent at `$now`. A notification renews the
     * inactivity wait; one that moves the request forward restarts the cap.
     *
     * @param array<string, mixed> $message
     */
    public function noted(array $message, int $now): void
    {
        if (array_key_exists('id', $message)) {
            return;
        }
        if ($this->movesForward($message)) {
            $this->cap = min($now + $this->limits->maxRequestMs * 1_000_000, $this->ceiling);
        }
        $this->renewed = min($now + $this->limits->requestTimeoutMs * 1_000_000, $this->cap);
    }

    /** Whether the request has run out of time at `$now`. */
    public function pastCap(int $now): bool
    {
        return $now >= $this->cap;
    }

    /** The inactivity deadline the last notification renewed, 0 before one arrives. */
    public function renewed(): int
    {
        return $this->renewed;
    }

    /**
     * Whether `$message` is a step forward: an answer, or counts that rose.
     *
     * @param array<string, mixed> $message
     */
    private function movesForward(array $message): bool
    {
        $method = $message['method'] ?? null;
        if ($method === Protocol::NOTIFICATION_CONTRIBUTION) {
            return true;
        }
        $params = $message['params'] ?? null;
        if ($method !== Protocol::NOTIFICATION_PROGRESS || !is_array($params) || !is_int($params['checked'] ?? null) || !is_int($params['collected'] ?? null)) {
            return false;
        }
        $rose = $params['checked'] > $this->checked || $params['collected'] > $this->collected;
        $this->checked = max($this->checked, $params['checked']);
        $this->collected = max($this->collected, $params['collected']);

        return $rose;
    }
}
