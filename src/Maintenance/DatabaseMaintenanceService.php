<?php

declare(strict_types=1);

namespace Knossos\Maintenance;

use DateTimeImmutable;
use InvalidArgumentException;
use Knossos\Notes\{NotesFile, NotesTransferService};
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use Knossos\Scan\{ProjectScanService, ProjectScanner, ScanOptions};
use Knossos\Scan\ProjectWriterLease;
use Knossos\Scan\ProjectWriterLock;
use Knossos\Store\ProjectRepository;
use Knossos\Store\StoredPayloadCompactor;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Housekeeping on the derived graph database.
 *
 * Integrity check, WAL checkpoint, optimize, atomic backup, and the destructive
 * project and stale-scan removals. The destructive operations preview by default
 * and act only when explicitly told to, because the caller is often an agent and
 * a mistaken deletion is not recoverable from inside the session.
 */
final readonly class DatabaseMaintenanceService
{
    public function __construct(private PDO $pdo, private string $databasePath) {}

    /**
     * {@see ProjectMoveService::move()}
     *
     * @param \Knossos\Roots\RootsFile|null $roots null leaves roots.json alone
     */
    public function moveProject(string $from, string $to, bool $execute, \Knossos\Scan\ProjectScanner $scanner, ?\Knossos\Roots\RootsFile $roots = null): ResultEnvelope
    {
        return (new ProjectMoveService($this->pdo))->move($from, $to, $execute, $scanner, $roots);
    }

    /**
     * Write a project's annotations to a notes file.
     *
     * @param string $root the checkout, which must already be scanned
     * @param string|null $file where to write; null means knossos-notes.json in the root
     */
    public function exportNotes(string $root, ?string $file): ResultEnvelope
    {
        $real = self::realRoot($root);
        $projectId = ProjectScanService::projectIdOf($real);
        if (!(new ProjectRepository($this->pdo))->exists($projectId)) {
            throw new InvalidArgumentException(sprintf('NOTES_PROJECT_NOT_SCANNED: scan %s first.', $real));
        }
        $result = (new NotesTransferService($this->pdo))->export($projectId, $real, $file ?? self::defaultFile($real));

        return ResultFactory::operation(
            $projectId,
            '',
            sprintf('Exported %d %s to %s.', $result['total'], $result['total'] === 1 ? 'note' : 'notes', $result['file']) . ($result['replaced'] ? ' (replaced the previous file)' : ''),
            $result,
        );
    }

    /**
     * Preview, or perform, importing a notes file into the project a root scans as.
     *
     * A root nothing has scanned is scanned first, even for a preview: the
     * unmatched and stale counts need a graph to compare the notes against.
     *
     * The file is read and checked before any scan, so a missing or bad file
     * leaves no new project behind.
     *
     * @param string|null $file the notes file; null means knossos-notes.json in the root
     * @param bool $confine require the file to lie inside the root; the CLI turns it off for a file it was told to read
     */
    public function importNotes(string $root, ?string $file, bool $execute, ProjectScanner $scanner, bool $confine = true): ResultEnvelope
    {
        $real = self::realRoot($root);
        $projectId = ProjectScanService::projectIdOf($real);
        $path = $file ?? self::defaultFile($real);
        $confineTo = $confine ? $real : null;
        NotesTransferService::load($path, $confineTo);
        $scanned = false;
        if (!(new ProjectRepository($this->pdo))->exists($projectId)) {
            $scanner->scan($real, new ScanOptions(runEnrichers: true));
            $scanned = true;
        }
        $result = (new NotesTransferService($this->pdo))->import($projectId, $path, $execute, $confineTo);
        $done = $result['new'] + $result['replaced'];
        $noun = $result['total'] === 1 ? 'note' : 'notes';
        $counts = sprintf('%d new, %d replaced, %d kept; %d on missing components, %d stale', $result['new'], $result['replaced'], $result['kept'], $result['unmatched'], $result['stale']);
        if (!$execute) {
            $summary = sprintf('Dry run: %d %s would be imported into %s (%s).', $result['total'], $noun, $real, $counts);
        } elseif ($done === 0) {
            $summary = $result['kept'] === 0
                ? sprintf('Nothing imported into %s: the file has no notes.', $real)
                : sprintf('Nothing imported into %s: all %d %s already kept.', $real, $result['kept'], $result['kept'] === 1 ? 'note' : 'notes');
        } else {
            $summary = sprintf('Imported %d %s into %s (%s).', $done, $done === 1 ? 'note' : 'notes', $real, $counts);
        }

        return ResultFactory::operation(
            $projectId,
            '',
            $summary,
            $result + ['scanned' => $scanned],
            warnings: $execute ? [] : ['Set execute=true to import.'],
        );
    }

    /** The checkout as a real directory path, or a refusal. */
    private static function realRoot(string $root): string
    {
        $real = realpath($root);
        if ($real === false || !is_dir($real)) {
            throw new InvalidArgumentException(sprintf('NOTES_ROOT_NOT_DIRECTORY: %s is not an existing directory.', $root));
        }

        return $real;
    }

    /** Where a notes file lives when the caller names none. */
    private static function defaultFile(string $root): string
    {
        return $root . '/' . NotesFile::DEFAULT_NAME;
    }

    /** Delete a project and its graph, previewing the row counts unless executing. */
    public function removeProject(string $projectId, bool $execute = false): ResultEnvelope
    {
        $project = $this->project($projectId);
        $counts = $this->projectCounts($projectId);
        if (!$execute) {
            return ResultFactory::operation($projectId, $project['active_scan_id'] ?? '', 'Dry run: project would be removed.', [
                'executed' => false, 'project' => ['id' => $projectId, 'name' => $project['name']], 'counts' => $counts,
            ], warnings: ['Set execute=true to permanently remove this project and its stored graph.']);
        }

        (new HistoryRetirement($this->pdo))->remove($projectId);

        return ResultFactory::operation($projectId, $project['active_scan_id'] ?? '', 'Project and stored graph removed.', [
            'executed' => true, 'project' => ['id' => $projectId, 'name' => $project['name']], 'removed' => $counts,
        ]);
    }

    /**
     * Drop failed, cancelled, or abandoned scan records older than the cutoff.
     *
     * No default for the age: both callers, the MCP tool and the CLI, validate
     * and pass their own, so a third copy here could only drift from theirs.
     */
    public function cleanupStaleScans(string $projectId, int $olderThanHours, bool $execute = false): ResultEnvelope
    {
        if ($olderThanHours < 1 || $olderThanHours > 8760) {
            throw new InvalidArgumentException('older_than_hours must be between 1 and 8760.');
        }
        $project = $this->project($projectId);
        $cutoff = (new DateTimeImmutable())->modify(sprintf('-%d hours', $olderThanHours));
        $statement = $this->pdo->prepare(
            "SELECT s.id, s.status, s.started_at FROM scans s WHERE s.project_id = :project AND s.id <> COALESCE(:active, '') " .
            "AND s.status IN ('running', 'failed', 'cancelled') ORDER BY s.started_at, s.rowid LIMIT 1001",
        );
        $statement->execute(['project' => $projectId, 'active' => $project['active_scan_id']]);
        $candidates = [];
        foreach ($statement->fetchAll() as $scan) {
            try {
                $started = new DateTimeImmutable($scan['started_at']);
            } catch (Throwable) {
                continue;
            }
            if ($started < $cutoff) {
                $candidates[] = $scan;
            }
        }
        $truncated = count($candidates) > 1000;
        $candidates = array_slice($candidates, 0, 1000);
        $protected = [];
        $removable = [];
        foreach ($candidates as $scan) {
            if ($this->scanReferenceCount($scan['id']) > 0) {
                $protected[] = $scan['id'];
            } else {
                $removable[] = $scan['id'];
            }
        }
        if ($execute && $removable !== []) {
            $lease = (new ProjectWriterLock($this->pdo))->acquire($projectId);
            try {
                $this->pdo->beginTransaction();
                $delete = $this->pdo->prepare('DELETE FROM scans WHERE id = :scan AND project_id = :project');
                // Explicitly, so a connection that does not enforce foreign
                // keys cannot leave metrics behind for a snapshot that is gone.
                $deleteMetrics = $this->pdo->prepare('DELETE FROM snapshot_metrics WHERE scan_id = :scan');
                $deleteGateFigures = $this->pdo->prepare('DELETE FROM snapshot_gate_figures WHERE scan_id = :scan');
                $deleteFindings = $this->pdo->prepare('DELETE FROM snapshot_test_findings WHERE scan_id = :scan');
                foreach ($removable as $scanId) {
                    $deleteMetrics->execute(['scan' => $scanId]);
                    $deleteGateFigures->execute(['scan' => $scanId]);
                    $deleteFindings->execute(['scan' => $scanId]);
                    $delete->execute(['scan' => $scanId, 'project' => $projectId]);
                }
                $this->pdo->commit();
            } catch (Throwable $error) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $error;
            } finally {
                $lease->release();
            }
        }

        return ResultFactory::operation(
            $projectId,
            $project['active_scan_id'] ?? '',
            sprintf('%s %d stale scan%s.', $execute ? 'Removed' : 'Dry run: would remove', count($removable), count($removable) === 1 ? '' : 's'),
            ['executed' => $execute, 'older_than_hours' => $olderThanHours, 'removable_scan_ids' => $removable, 'protected_scan_ids' => $protected],
            warnings: $protected === [] ? ($execute ? [] : ['Set execute=true to remove the listed stale scans.']) : ['Referenced scans were protected from cleanup.'],
            truncated: $truncated,
        );
    }

    /** Run one maintenance action, previewing unless explicitly told to execute. */
    public function maintain(string $action, bool $execute = false, ?string $backupName = null): ResultEnvelope
    {
        if (!in_array($action, ['integrity', 'checkpoint', 'optimize', 'vacuum', 'backup'], true)) {
            throw new InvalidArgumentException('action must be integrity, checkpoint, optimize, vacuum, or backup.');
        }
        if ($action === 'integrity') {
            $rows = $this->pdo->query('PRAGMA integrity_check(100)')->fetchAll(PDO::FETCH_COLUMN);
            $ok = $rows === ['ok'];
            return ResultFactory::operation('database', '', $ok ? 'Database integrity check passed.' : 'Database integrity check reported problems.', [
                'action' => $action, 'executed' => true, 'ok' => $ok, 'results' => $rows,
            ], warnings: $ok ? [] : ['Restore from a verified backup before attempting manual repair.']);
        }

        if (!$execute) {
            $data = ['action' => $action, 'executed' => false];
            if ($action === 'backup') {
                $data['target'] = $this->backupTarget($backupName);
            }
            return ResultFactory::operation('database', '', sprintf('Dry run: database %s would run.', $action), $data, warnings: ['Set execute=true to perform this maintenance action.']);
        }

        $leases = $this->acquireAllProjectLeases();
        try {
            $data = ['action' => $action, 'executed' => true];
            if ($action === 'checkpoint') {
                $data['result'] = $this->pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetch();
            } elseif ($action === 'optimize') {
                $this->pdo->exec('PRAGMA optimize');
            } elseif ($action === 'vacuum') {
                $data += $this->vacuum();
            } else {
                $data += $this->backup($backupName);
            }
        } finally {
            foreach ($leases as $lease) {
                $lease->release();
            }
        }

        return ResultFactory::operation('database', '', sprintf('Database %s completed.', $action), $data);
    }

    /**
     * Rebuild the database file, returning the free pages the rebuild reclaimed.
     *
     * Deleting a project, or ageing a retained snapshot out of history, leaves
     * its pages on the free list rather than returning them to the filesystem.
     * Snapshots are the largest rows this schema holds, so without a rebuild the
     * file keeps the high-water mark of every graph ever archived into it.
     *
     * Payloads an earlier version stored as text are compressed first, so the
     * rebuild gives back what that saves too.
     *
     * @return array{compressed_payloads: int, reclaimed_pages: int, page_size: int, freed_bytes: int, log_truncated: bool}
     */
    private function vacuum(): array
    {
        $compressed = (new StoredPayloadCompactor($this->pdo))->compact();
        $before = (int) $this->pdo->query('PRAGMA freelist_count')->fetchColumn();
        $pageSize = (int) $this->pdo->query('PRAGMA page_size')->fetchColumn();
        // VACUUM cannot run inside a transaction, and acquireAllProjectLeases
        // has already kept writers out for the duration.
        $this->pdo->exec('VACUUM');
        // VACUUM rewrites every page through the write-ahead log, so without
        // this the reclaimed space reappears as a WAL the size of the database.
        // The checkpoint can be blocked by a concurrent reader, and reporting
        // freed bytes while the log still holds them would be a lie: its busy
        // flag is carried out so the caller knows the file did not shrink.
        $checkpoint = $this->pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetch();
        $blocked = is_array($checkpoint) && (int) reset($checkpoint) !== 0;
        // Every page that was free is reclaimed: VACUUM rebuilds the file with
        // an empty free list, and the leases taken in maintain() keep every
        // writer out until this returns. Counting the free list again after
        // the rebuild only ever subtracted zero.
        $reclaimed = $before;

        return [
            'compressed_payloads' => $compressed,
            'reclaimed_pages' => $reclaimed,
            'page_size' => $pageSize,
            'freed_bytes' => $reclaimed * $pageSize,
            'log_truncated' => !$blocked,
        ];
    }

    /**
     * The project row, so a removal reports what it is about to delete.
     *
     * @return array<string, mixed>
     */
    private function project(string $projectId): array
    {
        $project = (new ProjectRepository($this->pdo))->find($projectId, ['id', 'name', 'active_scan_id']);
        if (!is_array($project)) {
            throw new InvalidArgumentException(sprintf('Unknown project: %s', $projectId));
        }
        return $project;
    }

    /**
     * Row counts per table for a project, which is what makes a removal preview meaningful.
     *
     * @return array<string, int>
     */
    private function projectCounts(string $projectId): array
    {
        $counts = [];
        foreach (['scans', 'files', 'nodes', 'edges', 'diagnostics', 'annotations', 'test_findings', 'snapshot_test_findings'] as $table) {
            $statement = $this->pdo->prepare(sprintf('SELECT COUNT(*) FROM %s WHERE project_id = :project', $table));
            $statement->execute(['project' => $projectId]);
            $counts[$table] = (int) $statement->fetchColumn();
        }
        return $counts;
    }

    /** How many graph rows a scan is still the last writer of, so cleanup cannot orphan them. */
    private function scanReferenceCount(string $scanId): int
    {
        $count = 0;
        foreach (['files', 'nodes', 'edges', 'classifications', 'boundaries', 'boundary_memberships', 'test_findings'] as $table) {
            $statement = $this->pdo->prepare(sprintf('SELECT COUNT(*) FROM %s WHERE last_scan_id = :scan', $table));
            $statement->execute(['scan' => $scanId]);
            $count += (int) $statement->fetchColumn();
        }
        return $count;
    }

    /**
     * Take every writer lease before a destructive change, so no scan is mid-write.
     *
     * @return list<ProjectWriterLease>
     */
    private function acquireAllProjectLeases(): array
    {
        $ids = (new ProjectRepository($this->pdo))->ids(1001);
        if (count($ids) > 1000) {
            throw new RuntimeException('Database maintenance is limited to 1000 projects per invocation.');
        }
        $leases = [];
        try {
            $lock = new ProjectWriterLock($this->pdo);
            foreach ($ids as $id) {
                $leases[] = $lock->acquire((string) $id);
            }
        } catch (Throwable $error) {
            foreach ($leases as $lease) {
                $lease->release();
            }
            throw $error;
        }
        return $leases;
    }

    /** Resolve and validate the backup path, refusing to overwrite an existing file. */
    private function backupTarget(?string $backupName): string
    {
        if ($this->databasePath === ':memory:') {
            throw new InvalidArgumentException('Backup requires a file-backed database.');
        }
        $backupName ??= 'knossos-' . gmdate('Ymd-His') . '.sqlite';
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,119}\.sqlite\z/', $backupName)) {
            throw new InvalidArgumentException('backup_name must be a simple .sqlite filename without directories.');
        }
        return dirname($this->databasePath) . '/backups/' . $backupName;
    }

    /**
     * Copy the database atomically via SQLite's backup API rather than a file copy, which would capture a torn WAL.
     *
     * @return array{target: string, bytes: int}
     */
    private function backup(?string $backupName): array
    {
        $target = $this->backupTarget($backupName);
        $directory = dirname($target);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the database backup directory.');
        }
        if (file_exists($target)) {
            throw new InvalidArgumentException('Backup target already exists.');
        }
        $temporary = $directory . '/.' . basename($target) . '.' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            $this->pdo->exec('VACUUM INTO ' . $this->pdo->quote($temporary));
            $copy = new PDO('sqlite:' . $temporary, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $copy->exec('DELETE FROM scan_locks');
            $copy = null;
            // Owner-only before it is published, so the backup is never in place readable by others.
            if (!chmod($temporary, 0600)) {
                throw new RuntimeException('Unable to restrict database backup permissions.');
            }
            if (!rename($temporary, $target)) {
                throw new RuntimeException('Unable to atomically publish database backup.');
            }
            clearstatcache(true, $target);

            return ['target' => $target, 'bytes' => (int) filesize($target)];
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
