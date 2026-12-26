<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use Knossos\Store\ProjectRepository;
use PDO;
use Throwable;

/**
 * Computes, after a scan, the figures the pane's trend and the next review's
 * quality gate would otherwise compute while someone waits for them.
 *
 * The scan that publishes a snapshot archives the one before it, whose
 * figures no cache holds yet, and the live graph's trend point is new too.
 * Each is a few seconds on a large project, and the dashboard the pane reads
 * through a 30 s wrapper spends them first. Run off the scan's critical path
 * (`knossos warm-metrics`, started detached by every scan that publishes;
 * {@see \Knossos\Scan\MetricsWarmSpawner}), this computes them in a bounded
 * order and stores each as it finishes:
 *
 * 1. the live graph's trend point ({@see SnapshotMetricsCache::live()});
 * 2. the default health answer ({@see StoredHealth}), whose reads take longer
 *    than its time window once the graph has left the page cache;
 * 3. the quality gate's figures of the newest retained archive, the baseline
 *    `review_diff` and `quality_gate` default to after a scan;
 * 4. every complete archive among the trend's newest
 *    {@see DashboardService::TREND_POINTS} whose trend figures the cache
 *    misses, newest first, since the pane's deltas compare the newest;
 * 5. the project's dashboard picture ({@see DashboardPictures}), when it has
 *    one (its pane was opened before) and no read stored this scan's yet, so
 *    the pane opens on the last scan whoever ran it.
 *
 * It starts no item it expects to end past its wall budget and stops at the
 * first item that fails. Once the project's active scan is no longer the one
 * it started for, it finishes its item and goes on with the new scan, within
 * the same budget ({@see self::warm()}). Each figure set is read in a read transaction of its own, so it
 * never holds the write lock while it computes and a scan is never kept
 * waiting; its stores are the cache's, which never wait either.
 */
final readonly class SnapshotMetricsWarmer
{
    /** How long one warm may go on starting work, in milliseconds. */
    public const BUDGET_MS = 120_000;

    private SnapshotResolver $snapshots;
    private SnapshotMetrics $metrics;
    private SnapshotMetricsCache $cache;

    /**
     * @param QualityGateQueryService $gate whose baseline figures are warmed
     * @param ProjectCatalogQueryService $catalog the snapshot listing the trend walks
     * @param Closure|null $clock nanosecond clock, injectable so the budget is testable
     * @param int $budgetMs how long a warm may go on starting work
     * @param StoredHealth|null $health the health answer to prepare; null prepares none
     */
    public function __construct(
        private PDO $pdo,
        private QualityGateQueryService $gate,
        private ProjectCatalogQueryService $catalog,
        private ?Closure $clock = null,
        private int $budgetMs = self::BUDGET_MS,
        private ?StoredHealth $health = null,
    ) {
        $this->snapshots = new SnapshotResolver($pdo);
        $this->metrics = new SnapshotMetrics($pdo, $clock);
        $this->cache = new SnapshotMetricsCache($pdo);
    }

    /** A warmer over the services of one database. */
    public static function of(QueryServices $services, ?Closure $clock = null, int $budgetMs = self::BUDGET_MS): self
    {
        return new self($services->pdo, $services->gateQueries, $services->catalogQueries, $clock, $budgetMs, $services->storedHealth);
    }

    /**
     * Computes and stores what the caches miss for `$projectId`'s active
     * snapshot, in the order above, until done, past the budget, or at a
     * failure.
     *
     * When another scan becomes active mid-run, it finishes its item and
     * starts over for that scan, within what is left of the same budget. The
     * scan that moved it starts a warmer of its own, but while this one holds
     * the project's lock that one finds it taken and exits: this one is the
     * newer scan's warmer too.
     *
     * `$longest` is the longest item so far, in nanoseconds, the estimate the
     * budget check starts no item past. It is read and left updated, so a
     * later run under the same budget (a hand-over after the lock is
     * released) keeps that history instead of starting from nothing.
     *
     * @param int $longest the longest item so far, in nanoseconds, carried in and out
     * @return array{project_id: string, scan_id: string|null, warmed: list<string>, skipped: list<string>, superseded: list<string>, stopped: string|null}
     *         the scan it warmed last, what it stored, by item (`live:<scan>`, `health:<scan>`, `baseline:<scan>`, `archive:<scan>`, `picture:<scan>`),
     *         the items it could not read whole (past the row cap), the scans it left for a newer one,
     *         and why it stopped early: `time_limit`, `failed`, `no_active_scan`, or null when it finished
     */
    public function warm(string $projectId, int &$longest = 0): array
    {
        $deadline = $this->now() + $this->budgetMs * 1_000_000;
        $scanId = $this->activeScan($projectId);
        $report = ['project_id' => $projectId, 'scan_id' => $scanId, 'warmed' => [], 'skipped' => [], 'superseded' => [], 'stopped' => null];
        while ($scanId !== null) {
            $next = $this->warmScan($projectId, $scanId, $deadline, $longest, $report);
            if ($next === $scanId || $report['stopped'] !== null) {
                return $report;
            }
            $report['superseded'][] = $scanId;
            $report['scan_id'] = $scanId = $next;
        }

        return array_replace($report, ['stopped' => 'no_active_scan']);
    }

    /**
     * Warms what the caches miss for `$scanId` into `$report`, and returns
     * the project's active scan when it stopped: `$scanId` when it finished or
     * stopped (`$report['stopped']` says why), another when that one replaced
     * it, null when none is active any more.
     *
     * @param int $longest the longest item so far, in nanoseconds, kept across scans
     * @param array{project_id: string, scan_id: string|null, warmed: list<string>, skipped: list<string>, superseded: list<string>, stopped: string|null} $report
     */
    private function warmScan(string $projectId, string $scanId, int $deadline, int &$longest, array &$report): ?string
    {
        $stamp = $this->health?->stamp($projectId);
        foreach ($this->missing($projectId, $scanId) as $item => $work) {
            $started = $this->now();
            // Never start what, taking as long as the longest so far, would end past the budget.
            if ($started + $longest >= $deadline) {
                $report['stopped'] = 'time_limit';

                return $scanId;
            }
            $active = $this->activeScan($projectId);
            if ($active !== $scanId) {
                return $active;
            }
            try {
                $report[$work() ? 'warmed' : 'skipped'][] = $item;
            } catch (Throwable) {
                // An unreadable archive, a database gone away: what was stored stays, nothing else is.
                $report['stopped'] = 'failed';

                return $scanId;
            }
            $longest = max($longest, $this->now() - $started);
        }
        // The history index of the same scan may land after the health answer was ranked without it.
        if ($this->health !== null && $this->health->stamp($projectId) !== $stamp && !$this->health->settled($projectId)) {
            $this->health->warm($projectId);
        }
        // Finished; a scan that published meanwhile is warmed too.
        return $this->activeScan($projectId);
    }

    /**
     * The work the caches miss, in order, by item name: each computes one
     * figure set and stores it, and says false when the snapshot is past
     * what is read whole.
     *
     * @return array<string, Closure(): bool>
     */
    private function missing(string $projectId, string $scanId): array
    {
        $work = [];
        if ($this->cache->live($projectId, $scanId) === null) {
            $work['live:' . $scanId] = fn(): bool => $this->warmLive($projectId, $scanId);
        }
        if ($this->health?->settled($projectId) === false) {
            $work['health:' . $scanId] = fn(): bool => $this->health->warm($projectId);
        }
        $archives = array_values(array_filter(
            $this->catalog->listSnapshots($projectId, DashboardService::TREND_POINTS)->data['snapshots'],
            static fn(array $snapshot): bool => !$snapshot['active'] && $snapshot['complete_archive'] === true,
        ));
        $newest = $archives[0] ?? null;
        if ($newest !== null && $this->cache->gateFigures((string) $newest['scan_id'], (string) $newest['captured_at'], (int) $newest['byte_size']) === null) {
            $work['baseline:' . $newest['scan_id']] = fn(): bool => $this->warmBaseline($projectId, $scanId, (string) $newest['scan_id']);
        }
        foreach ($archives as $archive) {
            [$archived, $capturedAt, $byteSize] = [(string) $archive['scan_id'], (string) $archive['captured_at'], (int) $archive['byte_size']];
            if ($this->cache->get($archived, $capturedAt, $byteSize) === null) {
                $work['archive:' . $archived] = fn(): bool => $this->warmArchive($projectId, $archived, $capturedAt, $byteSize);
            }
        }
        $picture = (new DashboardPictures($this->pdo))->of($projectId);
        if ($picture !== null && $picture['scan_id'] !== $scanId) {
            $work['picture:' . $scanId] = fn(): bool => $this->warmPicture($projectId, $scanId, $picture['options']);
        }

        return $work;
    }

    /**
     * The dashboard for the options the last picture was read for; reading
     * one stores it. Nothing when the pane's own reload after the scan stored
     * it while the items before this one ran.
     *
     * @param array{fan_in_threshold: int, boundary_axes: int} $options
     */
    private function warmPicture(string $projectId, string $scanId, array $options): bool
    {
        $pictures = new DashboardPictures($this->pdo);
        if (($pictures->of($projectId)['scan_id'] ?? null) !== $scanId) {
            $root = $this->pdo->prepare('SELECT root_realpath FROM projects WHERE id = :id');
            $root->execute(['id' => $projectId]);
            DashboardService::patient($this->pdo)->dashboard((string) $root->fetchColumn(), $options['fan_in_threshold'], $options['boundary_axes']);
        }

        return ($pictures->of($projectId)['scan_id'] ?? null) === $scanId;
    }

    /** The live graph's trend point, read in one transaction with the scan id it belongs to. */
    private function warmLive(string $projectId, string $scanId): bool
    {
        $figures = $this->inRead(function () use ($projectId, $scanId): ?array {
            // The live tables and the active scan id, read in the same transaction: the figures are that scan's.
            return $this->activeScan($projectId) === $scanId
                ? $this->metrics->snapshotFigures($this->snapshots->facts($projectId, $this->snapshots->resolve($projectId, 'active', $scanId)))
                : null;
        });
        if ($figures === null) {
            return false;
        }
        $this->cache->putLive($projectId, $scanId, $figures);

        return true;
    }

    /** The trend figures of one retained archive, as the trend computes them. */
    private function warmArchive(string $projectId, string $archived, string $capturedAt, int $byteSize): bool
    {
        // No active scan named: an archive the listing found is resolved as one.
        $figures = $this->inRead(fn(): array => $this->metrics->snapshotFigures($this->snapshots->facts($projectId, $this->snapshots->resolve($projectId, $archived, ''))));
        if ($figures === null) {
            return false;
        }
        $this->cache->put($archived, $capturedAt, $byteSize, $figures);

        return true;
    }

    /**
     * The gate's figures of `$archived` as a baseline, computed and kept the
     * way the gate keeps them ({@see QualityGateQueryService::baselineFigures()}).
     * An archive never changes, so this needs no transaction of its own, and
     * the gate stores the figures as it computes them.
     */
    private function warmBaseline(string $projectId, string $scanId, string $archived): bool
    {
        try {
            $this->gate->baselineFigures($projectId, $this->snapshots->resolve($projectId, $archived, $scanId));
        } catch (SnapshotTooLargeException) {
            return false;
        }

        return true;
    }

    /**
     * `$read` in a read transaction of its own, null when the snapshot it
     * reads is past what is read whole.
     *
     * @template T
     * @param Closure(): (T|null) $read
     * @return T|null
     */
    private function inRead(Closure $read): mixed
    {
        $this->pdo->beginTransaction();
        try {
            return $read();
        } catch (SnapshotTooLargeException) {
            return null;
        } finally {
            $this->pdo->commit();
        }
    }

    /** The project's active scan id, or null when it has none (or is gone). */
    private function activeScan(string $projectId): ?string
    {
        return (new ProjectRepository($this->pdo))->activeScanOf($projectId);
    }

    /** The clock, in nanoseconds. */
    private function now(): int
    {
        return $this->clock === null ? hrtime(true) : ($this->clock)();
    }
}
