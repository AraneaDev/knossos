<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Roots\AllowedRoots;
use Knossos\Scan\ScanFailureClass;
use Knossos\Scan\ScanFailureLog;
use Knossos\Scan\ScanOptions;
use Knossos\Scan\ScanProgress;
use Knossos\Scan\ScanTarget;
use Knossos\Scanner\Worker\WorkerException;
use PDO;
use Throwable;

/**
 * An incremental scan the person asked for from the architecture pane.
 *
 * The pane offers it when the snapshot is stale or the tree has drifted, so
 * the figures it draws catch up without waiting for the next edit. It writes
 * under the same rules as `turn-brief`: only inside a root the operator
 * allowed, and incrementally. It scans a project that is already known. The one exception is the first scan right
 * after the person allowed a root in the pane: a path that is exactly one
 * of the allowed roots and has no project yet gets its first full scan, and
 * that is the only case where `knossos rescan` creates the database file
 * (see {@see \Knossos\Cli\Command\BriefCommand}).
 * A path merely inside an allowed root still answers `unscanned`. Unlike a turn brief it
 * reports nothing about the change itself: the pane reloads its dashboard
 * after it.
 */
final readonly class RescanService
{
    /**
     * @param PDO $pdo an existing, migrated graph database
     * @param string $databasePath where $pdo lives; locates `roots.json`
     * @param string $installationRoot where the scanner workers live
     */
    public function __construct(
        private PDO $pdo,
        private string $databasePath,
        private string $installationRoot,
    ) {}

    /**
     * Rescan the project that owns `$path`, or say why not.
     *
     * Statuses: `ok`, `not-allowed` (with `roots_file` and `refused_root`),
     * `missing`, `unscanned` and `scan-failed` (with `reason`, the wording for the
     * `failure_class` the scan failed with). An `ok` scan that dropped a
     * language carries a `degraded_reason`: the signal's wording when a signal
     * killed its worker (with `signal`), else the plain reason the language
     * failed ({@see \Knossos\Scan\DegradedReason}).
     *
     * @param ?ScanProgress $progress where the scan says how far it got (`--progress`); null says nothing
     * @return array<string, mixed>
     */
    public function rescan(string $path, ?ScanProgress $progress = null): array
    {
        $absolute = realpath($path) ?: $path;
        $envelope = [
            'path' => $absolute, 'project_root' => null, 'project_id' => null, 'snapshot_id' => null,
            'scanned_at' => null, 'scan_ms' => null, 'reason' => null, 'failure_class' => null, 'signal' => null, 'degraded_reason' => null, 'roots_file' => null, 'refused_root' => null,
        ];
        [$allowed, $project, $refusal] = (new ScanTarget($this->pdo, $this->databasePath))->resolve($absolute);
        $first = $project === null && ($refusal['status'] ?? null) === 'unscanned' && self::isAllowedRoot($allowed, $absolute);
        if ($project === null && !$first) {
            return ($refusal ?? []) + $envelope;
        }
        $root = $first ? $absolute : (string) $project['root_realpath'];
        $started = hrtime(true);
        $disarm = ScanFailureLog::forDatabase($this->databasePath)?->watchForFatal($root, 'pane') ?? static function (): void {};
        try {
            // Recorded in the ledger, so a turn brief whose edits this scan took in can still report them.
            $scan = (new ScannerFactory($this->pdo, $this->installationRoot, $this->databasePath))->ledgered($allowed)->scan($root, new ScanOptions(mode: $first ? 'full' : 'incremental', cancellation: $progress?->watching(null), startedBy: 'pane', progress: $progress));
        } catch (Throwable $failure) {
            $class = ScanFailureClass::of($failure);
            $signal = $failure instanceof WorkerException ? $failure->terminatingSignal : null;

            $disarm();

            return ['status' => 'scan-failed', 'reason' => ScanFailureClass::wording($class, $failure->getMessage(), $signal), 'failure_class' => $class, 'signal' => $signal, 'project_root' => $root] + $envelope;
        }

        $disarm();
        $signals = array_values($scan->data['worker_signals'] ?? []);
        $degradedBy = $signals === [] ? null : (int) $signals[0];
        $reasons = array_values($scan->data['degraded_reasons'] ?? []);

        return [
            'status' => 'ok',
            'project_root' => $root,
            'project_id' => $scan->projectId,
            'snapshot_id' => $scan->snapshotId,
            'scanned_at' => time(),
            'scan_ms' => intdiv(hrtime(true) - $started, 1_000_000),
            // A scan lands with a language missing when its worker was killed, timed out, exited or never started; saying so
            // shows the pane a failure, and a kill, by its signal, lets it try again.
            'degraded_reason' => match (true) {
                $degradedBy !== null => ScanFailureClass::wording(ScanFailureClass::KILLED, '', $degradedBy),
                $reasons !== [] => (string) $reasons[0],
                default => null,
            },
            'signal' => $degradedBy,
        ] + $envelope;
    }

    /** Whether `$absolute` is, after realpath, exactly one of the roots allowed right now. */
    public static function isAllowedRoot(AllowedRoots $allowed, string $absolute): bool
    {
        foreach ($allowed->current() as $root) {
            if ((realpath($root) ?: $root) === $absolute) {
                return true;
            }
        }

        return false;
    }
}
