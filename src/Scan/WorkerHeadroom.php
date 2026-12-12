<?php

declare(strict_types=1);

namespace Knossos\Scan;

/**
 * Whether the machine can carry one more worker of a language, from what it
 * says is free now.
 *
 * A second worker only saves time; a machine that runs out of memory loses
 * the scan, and with it whatever else the memory guard picks. So the answer
 * is no wherever the free memory cannot be read (anything but Linux), and it
 * is asked again before every batch an extra worker takes.
 */
final readonly class WorkerHeadroom
{
    /** Most workers one language gets, whatever the machine: past this the host decoding their answers is what waits. */
    public const MAX_WORKERS = 4;

    /**
     * What stays free beside every worker, in mebibytes: the host's own
     * graph, which grows past a gigabyte once the workers are done, and the
     * other language's worker.
     */
    public const RESERVE_MB = 2_048;

    /** @param string $root where `/proc` and `/sys` are read; a directory of its own in tests */
    public function __construct(private string $root = '') {}

    /** How many workers the machine can carry for `$batches` batches, each worker holding up to `$workerMb`: at least one. */
    public function workers(int $workerMb, int $batches): int
    {
        $available = $this->availableMb();
        if ($available === null) {
            return 1;
        }

        // The first worker runs whatever the machine says; a core is left to the host.
        return max(1, min(self::MAX_WORKERS, $batches, $this->cores() - 1, intdiv(max(0, $available - self::RESERVE_MB), max(1, $workerMb))));
    }

    /** Whether what is free still covers the reserve: an extra worker stops when it does not. */
    public function holds(): bool
    {
        $available = $this->availableMb();

        return $available !== null && $available >= self::RESERVE_MB;
    }

    /** The memory that can still be taken, in mebibytes: the machine's, or less where a container is capped; null when unknown. */
    public function availableMb(): ?int
    {
        if (preg_match('/^MemAvailable:\s+(\d+) kB/m', $this->read('/proc/meminfo'), $match) !== 1) {
            return null;
        }
        $available = intdiv((int) $match[1], 1024);
        foreach ([
            ['/sys/fs/cgroup/memory.max', '/sys/fs/cgroup/memory.current', '/sys/fs/cgroup/memory.stat', 'inactive_file'],
            ['/sys/fs/cgroup/memory/memory.limit_in_bytes', '/sys/fs/cgroup/memory/memory.usage_in_bytes', '/sys/fs/cgroup/memory/memory.stat', 'total_inactive_file'],
        ] as [$limitFile, $usedFile, $statFile, $cached]) {
            $limit = trim($this->read($limitFile));
            if (!ctype_digit($limit)) {
                continue;
            }
            // Cached file pages count as used, though the kernel gives them back before it kills anything.
            $cache = preg_match('/^' . $cached . ' (\d+)$/m', $this->read($statFile), $match) === 1 ? (int) $match[1] : 0;
            $available = min($available, max(0, intdiv((int) $limit - (int) trim($this->read($usedFile)) + $cache, 1_048_576)));
        }

        return $available;
    }

    /** The cores this process may run on, 1 when they cannot be read. */
    private function cores(): int
    {
        if (preg_match('/^Cpus_allowed_list:\s+(\S+)/m', $this->read('/proc/self/status'), $match) !== 1) {
            return 1;
        }
        $cores = 0;
        foreach (explode(',', $match[1]) as $range) {
            [$first, $last] = explode('-', $range) + [1 => null];
            $cores += (int) ($last ?? $first) - (int) $first + 1;
        }

        return $cores;
    }

    /** A file's text, empty when it is not there. */
    private function read(string $path): string
    {
        return is_readable($this->root . $path) ? (string) @file_get_contents($this->root . $path) : '';
    }
}
