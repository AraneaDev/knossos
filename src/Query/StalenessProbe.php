<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use Knossos\Git\HistoryIndex;
use Knossos\Query\Drift\DriftOracle;
use Knossos\Query\Drift\FirstAnsweringDriftOracle;
use Knossos\Query\Drift\GitDriftOracle;
use Knossos\Query\Drift\WalkDriftOracle;
use Knossos\Store\ProjectRepository;
use PDO;

/**
 * Reports how far a project's graph has drifted from its source.
 *
 * Attached to query results so an answer from an out-of-date graph is visibly
 * qualified rather than silently wrong, and so tools can offer to rescan before
 * answering.
 */
final readonly class StalenessProbe
{
    private Closure $wallClock;

    private ?DriftOracle $oracle;

    /**
     * @param Closure(string): bool|null $rootAdmitted whether a project root may be read; null (the
     *        CLI, the dashboard, the session brief: the user's own process) admits every root
     */
    public function __construct(private PDO $pdo, ?Closure $wallClock = null, ?DriftOracle $oracle = null, private ?Closure $rootAdmitted = null, private ?HistoryIndex $historyIndex = null, private ?string $continuationTarget = null)
    {
        $this->wallClock = $wallClock ?? static fn(): int => time();
        $this->oracle = $oracle;
    }

    /** Use the same graph and root authorization as this probe for retained results. */
    public function continuations(?Closure $admit = null): ContinuationService
    {
        return new ContinuationService($this->pdo, $this->rootAdmitted ?? $admit, $this->historyIndex, $this->continuationTarget);
    }

    /**
     * How far a project's graph has drifted from its source, or null when it has none.
     *
     * @return array<string, mixed>|null
     */
    public function probe(string $projectId): ?array
    {
        return $this->snapshot($projectId)->staleness;
    }

    /**
     * The same verdict, together with the scan it was measured against.
     *
     * The pair comes from here rather than being assembled by the caller
     * because only this method knows which scan the oracle was pointed at. A
     * caller that probed and then looked the active scan up again would be
     * naming a second moment, which is the very gap the identity is meant to
     * close: reuse is safe exactly when the answer being annotated came out of
     * the graph the verdict describes, and a scan completing in between makes
     * that false without anything observable changing.
     */
    public function snapshot(string $projectId, ?RequestBudget $budget = null): StalenessSnapshot
    {
        // 'catalog' and 'server' are scopes, not projects: the tools using them
        // describe the server itself. Probing them found no project row and
        // reported state 'missing' with advice to run scan_project — a project
        // that does not exist, and a scan that would not change the answer.
        if ($projectId === '' || $projectId === 'catalog' || $projectId === 'server') {
            return new StalenessSnapshot($projectId, null, null);
        }
        $project = $this->fetchProject($projectId);
        if ($project === null) {
            return new StalenessSnapshot($projectId, $this->missing(), null);
        }
        $activeScanId = $project['active_scan_id'];
        $attempt = $this->newerAttemptStatus($projectId, $activeScanId);
        $running = $attempt === 'running';
        if (!is_string($activeScanId) || $activeScanId === '') {
            return new StalenessSnapshot($projectId, $this->missing(), null, scanRunning: $running);
        }

        $finishedAt = $this->activeFinishedAt($activeScanId);
        $ageSeconds = $this->age($finishedAt);
        $newerAttempt = $attempt !== null;
        $root = $project['root_realpath'];
        if ($this->rootAdmitted !== null && !($this->rootAdmitted)($root)) {
            // Outside the server's allowed roots no file is read and no git
            // runs. A newer scan attempt is a database fact and still counts.
            return new StalenessSnapshot($projectId, $this->outsideRoots($newerAttempt, $finishedAt, $ageSeconds), $activeScanId, scanRunning: $running);
        }
        $oracle = $this->oracle ?? new FirstAnsweringDriftOracle(
            new GitDriftOracle($this->pdo, budget: $budget),
            new WalkDriftOracle($this->pdo, budget: $budget),
        );
        $drift = $budget?->spent() ? null : $oracle->drift($projectId, $activeScanId, $root, $finishedAt);
        $drifted = $drift?->total();

        // 'unverified' when no newer scan attempt exists but content-change
        // detection was skipped (root missing, or too many files to fingerprint):
        // the graph cannot be confirmed fresh, and must not be reported as such.
        $state = match (true) {
            $newerAttempt || ($drifted !== null && $drifted > 0) => 'stale',
            $drifted === null => 'unverified',
            default => 'fresh',
        };
        $result = [
            'state' => $state,
            'scanned_at' => $finishedAt,
            'age_seconds' => $ageSeconds,
        ];
        if ($drift !== null) {
            $result['changed_files_since'] = $drift->changed;
            $result['added_files_since'] = $drift->added;
            if ($drift->additionsTruncated) {
                // Present only when it is true, and named so it cannot be read
                // as part of the count: the walk stopped at its ceiling, so
                // added_files_since is a floor. A caller that costs a rescan
                // against it would be costing the wrong change set.
                $result['added_files_truncated'] = true;
            }
            $result['deleted_files_since'] = $drift->deleted;
        }
        if ($state === 'stale') {
            $result['guidance'] = 'Graph may be stale; rescan with scan_project for current results.';
        } elseif ($state === 'unverified') {
            $result['guidance'] = 'Change detection was skipped (project root unavailable or too many files); freshness is unconfirmed. Rescan with scan_project to be certain.';
        }

        return new StalenessSnapshot($projectId, $result, $activeScanId, $drift, $running);
    }

    /**
     * The verdict for a project whose root lies outside the allowed roots, measured without reading it.
     *
     * @return array<string, mixed>
     */
    private function outsideRoots(bool $newerAttempt, ?string $finishedAt, ?int $ageSeconds): array
    {
        return [
            'state' => $newerAttempt ? 'stale' : 'unverified',
            'reason' => 'root_denied',
            'scanned_at' => $finishedAt,
            'age_seconds' => $ageSeconds,
            // scan_project refuses a root outside the allowed roots, so the
            // usual "rescan" advice could not be followed here.
            'guidance' => $newerAttempt
                ? "Graph may be stale, and this project's root is outside this server's allowed roots, so it cannot be rescanned here; add the root to the allowed roots to rescan or verify it."
                : "Change detection runs only inside this server's allowed roots, and this project's root is outside them; freshness is unconfirmed.",
        ];
    }

    /**
     * The shape returned when a project has no graph at all, which requires a scan rather than a refresh.
     *
     * @return array<string, mixed>
     */
    private function missing(): array
    {
        return [
            'state' => 'missing',
            'scanned_at' => null,
            'age_seconds' => null,
            'guidance' => 'No active graph for this project; call scan_project first.',
        ];
    }

    /**
     * The project row backing the probe.
     *
     * @return array<string, mixed>|null
     */
    private function fetchProject(string $projectId): ?array
    {
        return (new ProjectRepository($this->pdo))->find($projectId, ['active_scan_id', 'root_realpath']);
    }

    /** When the active scan finished, the reference point for every age calculation. */
    private function activeFinishedAt(string $scanId): ?string
    {
        $statement = $this->pdo->prepare('SELECT finished_at FROM scans WHERE id = :id');
        $statement->execute(['id' => $scanId]);
        $row = $statement->fetch();
        if ($row === false || !is_string($row['finished_at'])) {
            return null;
        }
        return $row['finished_at'];
    }

    /** Seconds since the graph was built, which is what makes staleness legible. */
    private function age(?string $finishedAt): ?int
    {
        if ($finishedAt === null) {
            return null;
        }
        $then = strtotime($finishedAt);
        if ($then === false) {
            return null;
        }
        return max(0, ($this->wallClock)() - $then);
    }

    /**
     * The latest outstanding or unsuccessful attempt, including the first scan.
     * A start is stored to the second, so attempts within one second are told apart by the order
     * they were made in (`rowid`), never by their ids, which are hashes.
     */
    private function newerAttemptStatus(string $projectId, ?string $activeScanId): ?string
    {
        $statement = $this->pdo->prepare(
            'SELECT id, status FROM scans WHERE project_id = :project ORDER BY started_at DESC, rowid DESC LIMIT 1',
        );
        $statement->execute(['project' => $projectId]);
        $latest = $statement->fetch();
        if ($latest === false || $latest['id'] === $activeScanId) {
            return null;
        }
        return in_array($latest['status'], ['running', 'failed', 'cancelled'], true) ? $latest['status'] : null;
    }
}
