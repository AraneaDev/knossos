<?php

declare(strict_types=1);

namespace Knossos\Watch;

use Closure;
use Knossos\Cancellation\CancellationToken;
use Knossos\Cancellation\ScanCancelledException;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use Knossos\Roots\AllowedRoots;
use Knossos\Scan\HistorySpawner;
use Knossos\Scan\ScanProcessException;
use RuntimeException;

/**
 * Runs each scan as a `knossos scan` process of its own, for a watcher or an
 * MCP server that lives for hours.
 *
 * A scan of a real project peaks at a couple of hundred megabytes. In one
 * long-lived PHP process most of that stays allocated after the scan ends:
 * the few allocations still alive pin the memory chunks they sit in, so a
 * watcher that once scanned would hold over a hundred megabytes while it
 * idles. A process per scan gives every byte back when it exits; the
 * watcher itself stays at what polling needs.
 *
 * A scan process never outlives its bounds: past `$timeoutMs`, on
 * cancellation (the watcher shutting down) or once whoever started the
 * watcher is gone, it is asked to stop (SIGINT, which a scan answers by
 * shutting its workers down) and, if it has not within a grace period,
 * killed with everything in its process group. It is started in a process
 * group of its own (`setsid`) so that kill reaches what it started and
 * nothing of the watcher's.
 */
final readonly class ProcessScanner
{
    /** How long to wait between looks at a running scan. */
    private const POLL_US = 20_000;

    /** How long a scan asked to stop may take before it is killed. */
    private const GRACE_MS = 3_000;

    /**
     * @param string $installationRoot where `bin/knossos` lives
     * @param string $databasePath the graph the scan writes
     * @param int $timeoutMs the longest one scan may run
     * @param (Closure(): bool)|null $alive false once whoever started the watcher is gone: the scan is stopped
     * @param (Closure(): void)|null $heartbeat called every `$heartbeatMs` while a scan runs, so the watcher still says it is there
     * @param (Closure(array<string, mixed>): void)|null $progress given each event of the scan's `--progress` as it comes
     */
    public function __construct(
        private string $installationRoot,
        private string $databasePath,
        private int $timeoutMs = 300_000,
        private ?Closure $alive = null,
        private ?Closure $heartbeat = null,
        private int $heartbeatMs = 15_000,
        private ?Closure $progress = null,
        private ?AllowedRoots $historyRoots = null,
    ) {}

    /** Runs one scan of `$root` in `$mode` and reads back its result. */
    public function scan(string $root, ?string $mode = null, ?CancellationToken $cancellation = null): ResultEnvelope
    {
        // A watcher's scan is a background scan: it carries enricher facts over rather than running enrichers.
        return $this->run($root, $mode === null ? ['--no-enrichers'] : ['--no-enrichers', '--mode=' . $mode], $cancellation);
    }

    /**
     * Runs one `knossos scan` of `$root` with `$arguments` and reads back its result.
     *
     * @param list<string> $arguments the scan's options, besides the database and the output format
     */
    public function run(string $root, array $arguments, ?CancellationToken $cancellation = null): ResultEnvelope
    {
        $argv = [PHP_BINARY, $this->installationRoot . '/bin/knossos', 'scan', $root, '--db=' . $this->databasePath, '--json', ...($this->progress === null ? [] : ['--progress']), ...$arguments];
        $setsid = self::setsid();
        $environment = $this->historyRoots === null ? null : HistorySpawner::environment($root, $this->historyRoots) + getenv();
        $process = proc_open($setsid === null ? $argv : [$setsid, ...$argv], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, env_vars: $environment);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start a scan process.');
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $pid = (int) proc_get_status($process)['pid'];
        $group = $setsid !== null && self::leadsGroup($pid);
        $started = hrtime(true);
        $beat = $started;
        $stdout = '';
        $stderr = '';
        $unread = '';
        do {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= $this->said($unread, (string) stream_get_contents($pipes[2]));
            $stop = match (true) {
                $cancellation?->isCancelled() === true => 'cancelled',
                $this->alive !== null && !($this->alive)() => 'cancelled',
                hrtime(true) - $started >= $this->timeoutMs * 1_000_000 => 'timeout',
                default => null,
            };
            if ($stop !== null) {
                self::stop($process, $pid, $group);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                throw $stop === 'cancelled'
                    ? new ScanCancelledException('The scan was cancelled.')
                    : new ScanTimeoutException(sprintf('The scan ran past its %d s limit and was stopped.', intdiv($this->timeoutMs, 1000)));
            }
            if ($this->heartbeat !== null && hrtime(true) - $beat >= $this->heartbeatMs * 1_000_000) {
                $beat = hrtime(true);
                ($this->heartbeat)();
            }
            $status = proc_get_status($process);
            if ($status['running']) {
                usleep(self::POLL_US);
            }
        } while ($status['running']);
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= $this->said($unread, (string) stream_get_contents($pipes[2])) . $unread;
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $result = json_decode($stdout, true);
        if ($status['exitcode'] !== 0 || !is_array($result) || !is_string($result['project_id'] ?? null) || !is_string($result['snapshot_id'] ?? null)) {
            throw $status['signaled'] ? ScanProcessException::killed($status['termsig']) : ScanProcessException::fromOutput($stderr, $status['exitcode']);
        }
        return ResultFactory::operation(
            $result['project_id'],
            $result['snapshot_id'],
            (string) ($result['summary'] ?? ''),
            is_array($result['data'] ?? null) ? $result['data'] : [],
            is_array($result['evidence'] ?? null) ? $result['evidence'] : [],
            is_array($result['warnings'] ?? null) ? $result['warnings'] : [],
            ($result['truncated'] ?? false) === true,
        );
    }

    /**
     * What `$text`, after the unfinished line `$unread`, says besides progress:
     * each progress event is handed on, and any other line is the scan's own
     * account of a failure. The line it ends in the middle of stays `$unread`.
     */
    private function said(string &$unread, string $text): string
    {
        if ($this->progress === null || $text === '') {
            return $text;
        }
        $lines = explode("\n", $unread . $text);
        $unread = (string) array_pop($lines);
        $other = '';
        foreach ($lines as $line) {
            $event = str_starts_with($line, '{"event":"progress"') ? json_decode($line, true) : null;
            if (is_array($event)) {
                ($this->progress)($event);
            } else {
                $other .= $line . "\n";
            }
        }

        return $other;
    }

    /**
     * Asks the scan to stop, then kills it and its process group when it has
     * not stopped within {@see self::GRACE_MS}.
     *
     * @param resource $process
     * @param bool $group whether the scan was seen to lead a process group of its own
     */
    private static function stop(mixed $process, int $pid, bool $group): void
    {
        $posix = function_exists('posix_kill');
        if ($posix && $pid > 1) {
            @posix_kill($pid, 2);
        }
        $deadline = hrtime(true) + self::GRACE_MS * 1_000_000;
        while (proc_get_status($process)['running'] && hrtime(true) < $deadline) {
            usleep(self::POLL_US);
        }
        // The group outlives its leader while anything it started is left: killed whether or not the scan itself stopped.
        if ($group && $posix) {
            @posix_kill(-$pid, 9);
        }
        if (proc_get_status($process)['running']) {
            proc_terminate($process, 9);
        }
    }

    /**
     * Whether the process leads its own process group: `setsid` takes a
     * moment to get there after the spawn, so this waits a little for it.
     * Only a group seen to be the scan's own is ever signalled.
     */
    private static function leadsGroup(int $pid): bool
    {
        if ($pid <= 1 || !function_exists('posix_getpgid')) {
            return false;
        }
        $deadline = hrtime(true) + 250_000_000;
        while (@posix_getpgid($pid) !== $pid && hrtime(true) < $deadline) {
            usleep(200);
        }
        return @posix_getpgid($pid) === $pid;
    }

    /** `setsid`, so the scan leads a process group of its own; null where there is none. */
    private static function setsid(): ?string
    {
        foreach (['/usr/bin/setsid', '/bin/setsid'] as $path) {
            if (PHP_OS_FAMILY !== 'Windows' && is_executable($path)) {
                return $path;
            }
        }
        return null;
    }
}
