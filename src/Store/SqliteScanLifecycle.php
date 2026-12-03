<?php

declare(strict_types=1);

namespace Knossos\Store;

use InvalidArgumentException;
use PDO;

/**
 * Projects and scans: creating them, promoting a finished scan to the active
 * graph, recording a failure, and pruning snapshot history on completion.
 *
 * Completion is transactional and asserts that exactly one running scan
 * changed state: two writers racing to finish would otherwise leave a project
 * pointing at a graph that only half exists.
 */
final class SqliteScanLifecycle
{
    public function __construct(
        private readonly SqliteStatementCache $statements,
        private readonly SqliteTransactions $transactions,
    ) {}

    /** Upsert by id: a rescan of the same root updates the name/config rather than creating a second project. */
    public function saveProject(string $id, string $name, string $rootRealpath, array $config = []): void
    {
        $now = SqliteValues::now();
        $statement = $this->statements->pdo()->prepare(
            'INSERT INTO projects(id, name, root_realpath, config_json, created_at, updated_at) ' .
            'VALUES (:id, :name, :root, :config, :created, :updated) ' .
            'ON CONFLICT(id) DO UPDATE SET name = excluded.name, root_realpath = excluded.root_realpath, ' .
            'config_json = excluded.config_json, updated_at = excluded.updated_at',
        );
        $statement->execute([
            'id' => $id,
            'name' => $name,
            'root' => $rootRealpath,
            'config' => SqliteValues::json($config),
            'created' => $now,
            'updated' => $now,
        ]);
    }

    /**
     * The project row, or null when the id is unknown.
     *
     * @return array<string, mixed>|null the raw row, or null when the id is unknown
     */
    public function findProject(string $id): ?array
    {
        return (new ProjectRepository($this->statements->pdo()))->find($id);
    }

    /**
     * Open a scan in `running` state.
     *
     * @param string $scannerSetHash identifies the analyzer set; a change invalidates
     *        incremental reuse, because facts from a different analyzer are not comparable
     * @param ?string $gitHead the scan root's HEAD sha, or null when the root is not a
     *        Git repository (or Git could not be asked)
     * @param ?string $dirtyPathsJson the encoded {@see \Knossos\Git\DirtyPathSet} of tracked
     *        paths that differed from $gitHead when the scan read them, or null when there
     *        is no such set to trust. An unrecorded set makes the drift oracle decline
     *        rather than report a graph fresh it could not verify.
     * @param ?string $unitInputsJson the encoded {@see \Knossos\Discovery\UnitInputSet} of
     *        manifests the scan read but stores no `files` row for, so an edit to one is
     *        decidable by the same hash comparison every other input is decided by
     * @throws InvalidArgumentException when $mode is neither full nor incremental
     */
    public function createScan(string $id, string $projectId, string $mode, string $scannerSetHash, ?string $gitHead = null, ?string $dirtyPathsJson = null, ?string $unitInputsJson = null): void
    {
        if (!in_array($mode, ['full', 'incremental'], true)) {
            throw new InvalidArgumentException('Scan mode must be full or incremental.');
        }

        $statement = $this->statements->pdo()->prepare(
            'INSERT INTO scans(id, project_id, mode, status, scanner_set_hash, started_at, git_head, dirty_paths_json, unit_inputs_json) ' .
            'VALUES (:id, :project, :mode, :status, :hash, :started, :head, :dirty, :units)',
        );
        $statement->execute([
            'id' => $id,
            'project' => $projectId,
            'mode' => $mode,
            'status' => 'running',
            'hash' => $scannerSetHash,
            'started' => SqliteValues::now(),
            'head' => $gitHead,
            'dirty' => $dirtyPathsJson,
            'units' => $unitInputsJson,
        ]);
    }

    /**
     * Promote a running scan to the project's active snapshot and prune history.
     *
     * Transactional, and asserts exactly one running scan was updated: two writers
     * racing to finish would otherwise leave the project pointing at a graph that
     * only half-exists.
     *
     * @throws InvalidArgumentException when no running scan matches the project
     */
    public function completeScan(string $projectId, string $scanId): void
    {
        $this->transactions->run(function () use ($projectId, $scanId): void {
            $updateScan = $this->statements->pdo()->prepare(
                'UPDATE scans SET status = :status, finished_at = :finished ' .
                'WHERE id = :id AND project_id = :project AND status = :running',
            );
            $updateScan->execute([
                'status' => 'complete',
                'finished' => SqliteValues::now(),
                'id' => $scanId,
                'project' => $projectId,
                'running' => 'running',
            ]);
            if ($updateScan->rowCount() !== 1) {
                throw new InvalidArgumentException('Running scan not found for project.');
            }

            $updateProject = $this->statements->pdo()->prepare(
                'UPDATE projects SET active_scan_id = :scan, updated_at = :updated WHERE id = :project',
            );
            $updateProject->execute([
                'scan' => $scanId,
                'updated' => SqliteValues::now(),
                'project' => $projectId,
            ]);
            $retention = (new ProjectRepository($this->statements->pdo()))->config($projectId)['snapshot_retention'] ?? null;
            $this->pruneSnapshotHistory($projectId, is_int($retention) ? $retention : GraphRepository::DEFAULT_SNAPSHOT_RETENTION);
        });
    }

    /**
     * Restamp a completed scan's finished_at, recording that its graph was
     * re-verified against the source without being rebuilt.
     *
     * finished_at is read as "when this graph last agreed with the tree", and it
     * is what StalenessProbe compares directory mtimes against to notice added
     * files. A scan that discovered no change has re-established that agreement,
     * so leaving the timestamp where it was reports drift that no later scan
     * could ever clear. Restricted to a complete scan: a running or terminal one
     * has no completion to restate, and its timestamp means something else.
     */
    public function refreshScanCompletion(string $projectId, string $scanId): void
    {
        $this->statements->prepare(
            "UPDATE scans SET finished_at = :finished WHERE id = :id AND project_id = :project AND status = 'complete'",
        )->execute(['finished' => SqliteValues::now(), 'id' => $scanId, 'project' => $projectId]);
    }

    /**
     * Record how long the scan that built this graph took.
     *
     * Measured rather than inferred, and deliberately not written by the
     * no-change fast path: that path rebuilds nothing, so its own wall time
     * says nothing about what rebuilding would cost, and the duration of the
     * scan that did build the graph is the estimate worth keeping. Restricted
     * to a complete scan for the same reason refreshScanCompletion() is: a
     * running or terminal one has no completed work to describe.
     */
    public function recordScanDuration(string $projectId, string $scanId, int $milliseconds): void
    {
        $this->statements->prepare(
            "UPDATE scans SET duration_ms = :duration WHERE id = :id AND project_id = :project AND status = 'complete'",
        )->execute(['duration' => max(0, $milliseconds), 'id' => $scanId, 'project' => $projectId]);
    }

    /**
     * Record a terminal failed/cancelled scan for diagnostics.
     *
     * Silently skips a project that was never persisted: the failure may have been
     * the persist itself, and there is nothing for the foreign key to reference.
     *
     * @throws InvalidArgumentException on an unknown mode or a non-terminal status
     */
    public function recordFailedScan(string $id, string $projectId, string $mode, string $status): void
    {
        if (!in_array($mode, ['full', 'incremental'], true)) {
            throw new InvalidArgumentException('Scan mode must be full or incremental.');
        }
        if (!in_array($status, ['failed', 'cancelled'], true)) {
            throw new InvalidArgumentException('Terminal scan status must be failed or cancelled.');
        }
        $this->transactions->run(function () use ($id, $projectId, $mode, $status): void {
            // A terminal record for a project that was never persisted has nothing
            // to reference and nothing to clean up, so skip it rather than trip the
            // scans.project_id foreign key.
            if (!(new ProjectRepository($this->statements->pdo()))->exists($projectId)) {
                return;
            }
            $now = SqliteValues::now();
            $statement = $this->statements->pdo()->prepare(
                'INSERT INTO scans(id, project_id, mode, status, scanner_set_hash, started_at, finished_at) ' .
                'VALUES (:id, :project, :mode, :status, :hash, :started, :finished)',
            );
            $statement->execute([
                'id' => $id,
                'project' => $projectId,
                'mode' => $mode,
                'status' => $status,
                'hash' => '',
                'started' => $now,
                'finished' => $now,
            ]);
        });
    }

    /** Drop the oldest snapshots beyond the project's retention setting. */
    private function pruneSnapshotHistory(string $projectId, int $retention): void
    {
        $statement = $this->statements->pdo()->prepare('SELECT scan_id FROM scan_snapshots WHERE project_id = :project ORDER BY captured_at DESC, rowid DESC');
        $statement->execute(['project' => $projectId]);
        $snapshotIds = $statement->fetchAll(PDO::FETCH_COLUMN);
        $deleteSnapshot = $this->statements->pdo()->prepare('DELETE FROM scan_snapshots WHERE scan_id = :scan AND project_id = :project');
        // Explicitly, not through the cascade: a scan's own write runs with
        // foreign keys off, and there the cascade never fires.
        $deleteMetrics = $this->statements->pdo()->prepare('DELETE FROM snapshot_metrics WHERE scan_id = :scan');
        $deleteGateFigures = $this->statements->pdo()->prepare('DELETE FROM snapshot_gate_figures WHERE scan_id = :scan');
        $deleteFindings = $this->statements->pdo()->prepare('DELETE FROM snapshot_test_findings WHERE scan_id = :scan');
        foreach (array_slice($snapshotIds, $retention) as $snapshotId) {
            $deleteMetrics->execute(['scan' => $snapshotId]);
            $deleteGateFigures->execute(['scan' => $snapshotId]);
            $deleteFindings->execute(['scan' => $snapshotId]);
            $deleteSnapshot->execute(['scan' => $snapshotId, 'project' => $projectId]);
        }
        $candidates = $this->statements->pdo()->prepare(
            "SELECT id FROM scans WHERE project_id = :project AND status = 'complete' " .
            'AND id <> COALESCE((SELECT active_scan_id FROM projects WHERE id = :project), \'\') ' .
            'AND NOT EXISTS (SELECT 1 FROM scan_snapshots ss WHERE ss.scan_id = scans.id)',
        );
        $candidates->execute(['project' => $projectId]);
        $removable = array_diff($candidates->fetchAll(PDO::FETCH_COLUMN), $this->scansTheGraphNames($projectId));
        $deleteScan = $this->statements->pdo()->prepare('DELETE FROM scans WHERE id = :scan AND project_id = :project');
        foreach ($removable as $scanId) {
            $deleteScan->execute(['scan' => $scanId, 'project' => $projectId]);
        }
    }

    /**
     * The scans a row of the project's graph still names as its last writer.
     *
     * Rows of the large tables stay on the scan that wrote them, so a scan
     * with no snapshot left can still be referenced, and deleting it would
     * leave those rows pointing at nothing. Read once per table rather than
     * asked per candidate: the column has no index, so each question reads
     * the project's rows, and the candidates grow with every scan kept.
     *
     * @return list<string>
     */
    private function scansTheGraphNames(string $projectId): array
    {
        $named = [];
        foreach (SqliteGraphPruner::WRITER_STAMPED_TABLES as $table) {
            $statement = $this->statements->pdo()->prepare(sprintf('SELECT DISTINCT last_scan_id FROM %s WHERE project_id = :project', $table));
            $statement->execute(['project' => $projectId]);
            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $scanId) {
                $named[(string) $scanId] = true;
            }
        }

        return array_map('strval', array_keys($named));
    }
}
