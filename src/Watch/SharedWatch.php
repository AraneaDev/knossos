<?php

declare(strict_types=1);

namespace Knossos\Watch;

use Closure;
use Knossos\Cancellation\CancellationToken;
use Knossos\Configuration\ProjectConfigurationLoader;
use Knossos\Install\VersionSwitch;
use Knossos\Result\ResultEnvelope;
use Knossos\Roots\AllowedRoots;
use Knossos\Scan\HistorySpawner;
use Knossos\Scan\ScanLedger;
use Knossos\Scan\ScanTarget;
use Knossos\Scan\TreeFingerprint;
use Knossos\Store\WalCheckpoint;
use PDO;
use Throwable;

/**
 * The live watcher the Claude Code mod starts: `knossos watch <path> --shared`.
 *
 * It watches only what a turn brief may scan, an existing project in an
 * allowed root, and never creates a database or a project. Sessions that
 * share a data directory share one watcher per project ({@see WatchLock}):
 * the first to ask leads and scans; any other follows, polling the project's
 * active snapshot (one row, never a scan) and saying when it moves, and
 * takes the lead over when the leader is gone.
 *
 * The leader's scans are recorded in the {@see ScanLedger}, so a turn brief
 * that finds its edits already scanned can still tell what they changed.
 * Changes another writer already scanned are taken in without a scan.
 *
 * Events, one JSON object each: `refused` (with the brief commands' status),
 * `following` (with the leader's `owner_pid` and `snapshot_id`, again whenever
 * the leader stops or starts answering), `leading`,
 * then the leader's {@see WatchService} events, `snapshot` when another
 * writer's scan moved the active snapshot, and `stopped` last. `ready`,
 * `leading` and `following` carry this process's `pid`.
 */
final readonly class SharedWatch
{
    /** The shortest gap between two `scan_progress` events of the same stage and language. */
    private const PROGRESS_MS = 500;

    /** How often the leader rewrites its lock state, idle or scanning. */
    private const HEARTBEAT_MS = 15_000;

    /** How often an idle leader retries emptying the write-ahead log, besides once each time it settles. */
    private const CHECKPOINT_MS = 60_000;

    /** The longest one scan of the watcher's may run before it is stopped, unless the project sets `limits.watch_scan_timeout_ms`. */
    public const DEFAULT_SCAN_TIMEOUT_MS = 300_000;

    /**
     * @param PDO $pdo an existing, migrated graph database
     * @param string $databasePath where $pdo lives: locates `roots.json` and the lock directory beside it
     * @param string $installationRoot where the scanner workers live
     * @param (Closure(string): int)|null $scanLimit how long a scan of the given project root may run, asked before each scan; {@see self::scanTimeoutMs()} when null
     */
    public function __construct(
        private PDO $pdo,
        private string $databasePath,
        private string $installationRoot,
        private ?Closure $scanLimit = null,
    ) {}

    /**
     * Watches `$path`'s project until cancelled, orphaned (`$alive` false),
     * replaced by another installed version or `$maxPolls` polls have run.
     *
     * @param callable(array<string, mixed>): void $emit
     * @param (Closure(): bool)|null $alive
     * @param int|null $reportedPid the process id the session should signal,
     *   when it is not this one: a watcher in a container is reached through
     *   the docker client that started it, and its own id names another process
     */
    public function run(string $path, int $pollMs, int $debounceMs, CancellationToken $cancellation, callable $emit, ?Closure $alive = null, ?int $maxPolls = null, ?int $reportedPid = null): void
    {
        // Who is watching: the session that started this process signals it by this id when it ends.
        $pid = $reportedPid ?? SessionLink::ownProcess();
        // A watcher runs the code it started with for as long as it lives, and a newer one would follow it. So one
        // whose version was replaced stops as an orphan does, and whoever reads it starts the version installed now.
        // One started from another version than the installed one was asked for by its path, and is left alone.
        $pinned = VersionSwitch::replaced($this->installationRoot);
        $replaced = fn(): bool => !$pinned && VersionSwitch::replaced($this->installationRoot);
        $wanted = $alive;
        $alive = static fn(): bool => ($wanted === null || $wanted()) && !$replaced();
        $emit = static function (array $event) use ($emit, $pid, $wanted, $replaced): void {
            if (($event['reason'] ?? null) === 'orphaned' && ($wanted === null || $wanted()) && $replaced()) {
                $event['reason'] = 'updated';
            }
            $emit(in_array($event['event'] ?? null, ['ready', 'leading', 'following'], true) ? $event + ['pid' => $pid] : $event);
        };
        [$allowed, $project, $refusal] = (new ScanTarget($this->pdo, $this->databasePath))->resolve(realpath($path) ?: $path);
        if ($project === null) {
            $emit(['event' => 'refused'] + ($refusal ?? ['status' => 'unscanned']));
            return;
        }
        $projectId = (string) $project['id'];
        $root = (string) $project['root_realpath'];
        $ledger = new ScanLedger($this->pdo);
        $dir = dirname($this->databasePath) . '/watch';
        $lock = WatchLock::acquire($dir, $projectId);
        $scanHolder = ExternalScanProbe::holderIn($this->pdo, $projectId);
        if ($lock === null) {
            $lock = (new WatchFollower($ledger, $dir, $projectId, $scanHolder))->follow($pollMs, $cancellation, $emit, $alive, $maxPolls);
            if ($lock === null) {
                $orphaned = !$cancellation->isCancelled() && !$alive();
                $emit(['event' => 'stopped', 'reason' => $cancellation->isCancelled() ? 'cancelled' : ($orphaned ? 'orphaned' : 'poll_limit')]);
                return;
            }
            $emit(['event' => 'leading', 'snapshot_id' => $ledger->activeSnapshot($projectId)]);
        }
        try {
            $this->lead($lock, $root, $projectId, $ledger, $allowed, $pollMs, $debounceMs, $cancellation, $emit, $alive, $maxPolls, $scanHolder);
        } finally {
            $lock->release();
        }
    }

    /**
     * Watches as the leader, keeping the lock's state current.
     *
     * @param callable(array<string, mixed>): void $emit
     * @param (Closure(): bool)|null $alive
     * @param Closure(): ?array{pid: ?int, held_seconds: int} $scanHolder who holds the project's write lease, if anyone
     */
    private function lead(WatchLock $lock, string $root, string $projectId, ScanLedger $ledger, AllowedRoots $allowed, int $pollMs, int $debounceMs, CancellationToken $cancellation, callable $emit, ?Closure $alive, ?int $maxPolls, Closure $scanHolder): void
    {
        $known = $ledger->activeSnapshot($projectId);
        $say = static function (?string $snapshot, string $phase) use ($lock, $projectId, $root, &$known): void {
            $known = $snapshot ?? $known;
            $lock->write(['project_id' => $projectId, 'project_root' => $root, 'snapshot_id' => $known, 'phase' => $phase]);
        };
        $say(null, 'starting');
        $current = function (array $fingerprint, ?array $paths) use ($ledger, $projectId, $root, $allowed): bool {
            $graph = $ledger->hashes($projectId);
            if ($paths === null) {
                try {
                    return TreeFingerprint::changes($graph, TreeFingerprint::of($root, $allowed, false)) === [];
                } catch (Throwable) {
                    return false;
                }
            }
            foreach ($paths as $p) {
                // A path on disk the graph never held is a new file or a configuration unit, which it holds no hash for: scan.
                if (($fingerprint[$p] ?? null) !== ($graph[$p] ?? null)) {
                    return false;
                }
            }
            return true;
        };
        // The heartbeat goes to stdout too: a reader that waits for a line notices it is still there (and can stop it).
        // The leader holds the database open for hours and mostly reads it. SQLite checkpoints only when a write
        // commits, and only as far as the readers open then allow, so the log a scan grew would keep that size
        // until the next write. Empty it each time the watcher settles, and retry while it idles: a server or
        // a metrics warmer that was reading at the last attempt has finished by the next.
        $checkpointedAt = null;
        $checkpoint = function (bool $settled) use (&$checkpointedAt): void {
            $now = hrtime(true);
            if (!$settled && $checkpointedAt !== null && $now - $checkpointedAt < self::CHECKPOINT_MS * 1_000_000) {
                return;
            }
            $checkpointedAt = $now;
            WalCheckpoint::truncate($this->pdo);
        };
        $beat = static function (?string $snapshot, string $phase) use ($say, $emit, $checkpoint): void {
            $say($snapshot, $phase);
            $emit(['event' => 'heartbeat']);
            if ($phase === 'idle') {
                $checkpoint(false);
            }
        };
        $hooks = new WatchHooks($projectId, $current, static fn(): ?string => $ledger->activeSnapshot($projectId), $alive, $beat, self::HEARTBEAT_MS, $scanHolder);
        // Each scan in a process of its own: the watcher idles for hours, and a scan's memory goes with its process.
        // That process (`knossos scan`) records the scan in the ledger itself, under the scan's own write lease.
        // Bounded in time, stopped with the watcher, and still beating while it runs: a follower sees a leader that
        // scans, and only one that stopped answering reads as stuck.
        // The limit is read for each scan, so an edit to `limits.watch_scan_timeout_ms` holds from the next one.
        $limit = $this->scanLimit ?? static fn(string $root): int => self::scanTimeoutMs($root, $allowed);
        $scanner = fn(string $root, ?string $mode, CancellationToken $cancellation): ResultEnvelope => (new ProcessScanner($this->installationRoot, $this->databasePath, $limit($root), $alive, static fn() => $beat(null, 'scanning'), self::HEARTBEAT_MS, self::progressOf($emit), $allowed))->scan($root, $mode, $cancellation);
        $observer = static function (array $event) use ($emit, $say, $checkpoint): void {
            $phase = ['ready' => 'idle', 'scan_started' => 'scanning', 'scan_completed' => 'idle', 'absorbed' => 'idle'][$event['event']] ?? null;
            if ($phase !== null) {
                $say(isset($event['snapshot_id']) ? (string) $event['snapshot_id'] : null, $phase);
            }
            $emit($event);
            if ($phase === 'idle') {
                $checkpoint(true);
            }
        };
        (new WatchService($scanner, $allowed, history: new HistorySpawner($this->installationRoot, $this->databasePath)))->run($root, $pollMs, $debounceMs, 1000, $cancellation, $observer, $maxPolls, $hooks);
    }

    /**
     * Passes a scan's progress on as `scan_progress`: a new stage or language
     * at once, counts that moved within one at most every
     * {@see self::PROGRESS_MS}. The scan's own heartbeats say nothing new.
     *
     * @param callable(array<string, mixed>): void $emit
     * @return Closure(array<string, mixed>): void
     */
    private static function progressOf(callable $emit): Closure
    {
        $said = null;
        $saidAt = 0;

        return static function (array $event) use ($emit, &$said, &$saidAt): void {
            $at = [$event['stage'] ?? null, $event['language'] ?? null];
            if ($at[0] === 'heartbeat' || ($at === $said && hrtime(true) - $saidAt < self::PROGRESS_MS * 1_000_000)) {
                return;
            }
            [$said, $saidAt] = [$at, hrtime(true)];
            $emit(['event' => 'scan_progress'] + $event);
        };
    }

    /**
     * How long one scan of the watcher's may run: the project's
     * `limits.watch_scan_timeout_ms`, else {@see self::DEFAULT_SCAN_TIMEOUT_MS}.
     * A configuration that cannot be loaded gets the default and does not
     * stop the watch: the scan reports that fault itself.
     *
     * @phpstan-impure
     */
    public static function scanTimeoutMs(string $root, AllowedRoots $allowed): int
    {
        try {
            return ProjectConfigurationLoader::load($root, $allowed)->watchScanTimeoutMs ?? self::DEFAULT_SCAN_TIMEOUT_MS;
        } catch (Throwable) {
            return self::DEFAULT_SCAN_TIMEOUT_MS;
        }
    }
}
