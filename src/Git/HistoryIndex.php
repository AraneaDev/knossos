<?php

declare(strict_types=1);

namespace Knossos\Git;

use Closure;
use InvalidArgumentException;
use Knossos\Cancellation\WorkBudget;
use Knossos\Configuration\ProjectConfiguration;
use Knossos\Configuration\ProjectConfigurationLoader;
use Knossos\Roots\AllowedRoots;
use Knossos\Roots\RootGuard;
use Knossos\Store\StableId;
use PDO;
use Pdo\Sqlite;
use PDOException;
use RuntimeException;

/**
 * Disposable sidecar, one file and one nonblocking SQLite writer per project.
 * Published rows form a range of batches. At most one extra batch exists,
 * invisible to readers until the writer advances the published watermark.
 */
final readonly class HistoryIndex
{
    private AllowedRoots $roots;

    /**
     * @param AllowedRoots|list<string> $allowedRoots
     * @param null|Closure():int $clock Unix seconds, independent of the monotonic request deadline
     */
    public function __construct(
        private ?string $directory,
        AllowedRoots|array $allowedRoots,
        private int $sourceFiles = 0,
        private ?Closure $clock = null,
        private ?GitProcessRunnerInterface $runner = null,
        private ?PDO $graph = null,
    ) {
        $this->roots = AllowedRoots::of($allowedRoots);
    }

    /** The same location for background workers, readers and project retirement. */
    public function path(string $projectId): string
    {
        if (!$this->directory || $projectId === '') {
            throw new RuntimeException('Missing history location.');
        }
        return $this->directory . '/' . hash('sha256', $projectId) . '.sqlite';
    }

    /**
     * Take over the file of a project whose id was still the whole hash.
     *
     * The file is named after the project id, so shortening the id would
     * leave it behind and read the whole history again.
     */
    private function adoptFormerFile(string $project, string $root): void
    {
        $former = StableId::seed('root:' . $root);
        if (StableId::short($former) !== $project) {
            return;
        }
        $from = $this->path($former);
        $to = $this->path($project);
        // With a log beside it a process of the earlier version may have it open.
        if (is_file($from) && !file_exists($to) && !file_exists($from . '-wal')) {
            @rename($from, $to);
        }
    }

    /** Read one bounded batch. Continue only on building, never on a stalled cap. */
    public function refresh(string $projectId, string $root, WorkBudget $budget): HistoryGeneration
    {
        return $this->access($projectId, $root, $budget, true);
    }

    /** Check root permission before a file query resolves a path or reads its default window. */
    public function configuredDays(string $root): int
    {
        clearstatcache(true);
        return ProjectConfigurationLoader::load($root, $this->roots)->historyDays;
    }

    /** Load placement constraints under the same root grant, independently of history availability.
     * @return list<array<string,mixed>>
     */
    public function placementPolicies(string $root): array
    {
        clearstatcache(true);
        return ProjectConfigurationLoader::load($root, $this->roots)->policies;
    }

    /** Only the matching published generation may supply ranking evidence. */
    public function current(string $projectId, string $root, ?WorkBudget $budget = null): ?HistoryGeneration
    {
        $result = $this->status($projectId, $root, $budget);
        return $result->state === 'current' ? $result : null;
    }

    /** Return a reason instead of treating absent or incomplete evidence as zero.
     * @param list<string> $paths Ranked graph paths whose eligibility must be verified.
     */
    public function status(string $projectId, string $root, ?WorkBudget $budget = null, array $paths = []): HistoryGeneration
    {
        return $this->access($projectId, $root, $budget, false, $paths);
    }

    /** Resolve admission and configuration before starting any Git operation.
     * @param list<string> $paths
     */
    private function access(string $project, string $root, ?WorkBudget $parent, bool $write, array $paths = []): HistoryGeneration
    {
        $start = hrtime(true);
        try {
            clearstatcache(true);
            $root = (new RootGuard($this->roots))->resolve($root);
            $config = ProjectConfigurationLoader::load($root, $this->roots);
            if (!$config->historyEnabled) {
                return new HistoryGeneration('disabled', ['disabled']);
            }
            $this->adoptFormerFile($project, $root);
            $path = $this->path($project);
            $preflight = min($parent?->waitMs() ?? PHP_INT_MAX, ProjectConfiguration::historyLimits(0)['chunk_ms']);
            $files = $this->files($project, $root, WorkBudget::start($preflight, static fn(): int => hrtime(true), $start));
            $limits = ProjectConfiguration::historyLimits($files);
            $budget = WorkBudget::start(min($parent?->waitMs() ?? PHP_INT_MAX, $limits['chunk_ms']), static fn(): int => hrtime(true), $start);
            if (!$write && !is_file($path)) {
                return new HistoryGeneration('absent', ['absent']);
            }
            if ($write) {
                $lock = $this->writerLock($project);
                if (!flock($lock, LOCK_EX | LOCK_NB)) {
                    return new HistoryGeneration('busy', ['busy']);
                }
                $changed = $this->changed($project, $root, $config, $files, $budget);
                if ($changed !== null) {
                    return $changed;
                }
            }
            $db = $this->database($path, $write, $limits['retained_bytes']);
            $target = $this->capture($project, $root, $config, $files, $budget);
            $changed = $this->changed($project, $root, $config, $files, $budget);
            if ($changed !== null) {
                return $changed;
            }
            $published = $db->query("SELECT * FROM generations WHERE slot='published'")->fetch(PDO::FETCH_ASSOC) ?: null;
            $stage = $db->query("SELECT * FROM generations WHERE slot='stage'")->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($this->matches($published, $target) && ($published['oldest'] === null || $published['oldest'] >= $target['cutoff'])) {
                if ($write) {
                    $db->exec("DELETE FROM generations WHERE slot='stage'");
                    HistoryRetention::clean($db, $published, $budget, true);
                    $db->exec('COMMIT');
                }
                $excluded = $paths === [] ? [] : (new HistoryReader($config, $files, $this->runner))->excluded($root, $paths, $budget);
                return $this->view($project, $root, $published, $target['cutoff'], $excluded);
            }
            if (!$write) {
                if ($this->matches($stage, $target)) {
                    return $this->progress($stage);
                }
                $state = $published || $stage ? 'stale' : 'absent';
                return new HistoryGeneration($state, [$state], head: $target['head'], cutoff: $target['cutoff']);
            }
            try {
                $result = $this->advance($db, $project, $root, $config, $files, $target, $published, $stage, $budget);
                $db->exec(in_array($result->state, ['disabled', 'stale'], true) ? 'ROLLBACK' : 'COMMIT');
            } catch (PDOException $error) {
                if (($error->errorInfo[1] ?? null) === 13) {
                    $this->recordFull($db, $target, $published, $stage);
                }
                throw $error;
            }
            if ($result->state === 'current' && $budget->waitMs() > 0) {
                $this->retire($db, $budget);
            }
            return $result;
        } catch (GitTimeout|GitOutputLimitExceeded) {
            return new HistoryGeneration('capped', ['capped']);
        } catch (PDOException $error) {
            $state = match ($error->errorInfo[1] ?? null) {
                5, 6 => 'busy',
                13 => 'capped',
                default => 'unavailable',
            };
            return new HistoryGeneration($state, [$state]);
        } catch (RuntimeException|InvalidArgumentException) {
            return new HistoryGeneration('unavailable', ['unreadable']);
        }
    }

    /**
     * SQLITE_FULL rolls back the transaction (including any new offset).
     * Mark the last durable checkpoint capped if another writer has not
     * taken over. Never invent progress or replace a published generation.
     *
     * @param array<string,mixed> $target
     * @param array<string,mixed>|null $published
     * @param array<string,mixed>|null $stage
     */
    private function recordFull(PDO $db, array $target, ?array $published, ?array $stage): void
    {
        try {
            $db->exec('BEGIN IMMEDIATE');
            $old = $db->query("SELECT * FROM generations WHERE slot='published'")->fetch(PDO::FETCH_ASSOC) ?: null;
            $checkpoint = $db->query("SELECT * FROM generations WHERE slot='stage'")->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($old === $published && $checkpoint === $stage) {
                if ($this->matches($stage, $target)) {
                    $db->exec("UPDATE generations SET state='capped' WHERE slot='stage'");
                } else {
                    $this->save($db, $target + [
                        'batch' => ($published['batch'] ?? 0) + 1, 'id' => '', 'offset' => 0,
                        'base' => null, 'state' => 'capped',
                    ]);
                }
            }
            $db->exec('COMMIT');
        } catch (PDOException) {
            // Even the diagnostic may not fit. refresh() still reports capped.
        }
    }

    /** A project may disappear, move or disable history during a Git command. */
    private function changed(string $project, string $root, ProjectConfiguration $config, int $files, WorkBudget $budget): ?HistoryGeneration
    {
        clearstatcache(true);
        $guard = new RootGuard($this->roots);
        if ($guard->resolve($root) !== $root || $this->files($project, $root, $budget) !== $files) {
            return new HistoryGeneration('stale', ['stale']);
        }
        $live = ProjectConfigurationLoader::load($root, $this->roots);
        if (!$live->historyEnabled) {
            return new HistoryGeneration('disabled', ['disabled']);
        }
        if ($live->historyFingerprint() !== $config->historyFingerprint()) {
            return new HistoryGeneration('stale', ['stale']);
        }
        return null;
    }

    /** Resolve the live project again before publication, including its budget tier. */
    private function files(string $project, string $root, WorkBudget $budget): int
    {
        if ($budget->waitMs() === 0) {
            throw new GitTimeout('History budget spent.');
        }
        if ($this->graph === null) {
            return $this->sourceFiles;
        }
        $previous = (int) $this->graph->query('PRAGMA busy_timeout')->fetchColumn();
        try {
            $budget->clampWait($this->graph, $previous);
            $stmt = $this->graph->prepare('SELECT (SELECT count(*) FROM files WHERE project_id=p.id) FROM projects p WHERE id=? AND root_realpath=?');
            $budget->clampWait($this->graph, $previous);
            $stmt->execute([$project, $root]);
            $files = $stmt->fetchColumn();
        } finally {
            $this->graph->exec('PRAGMA busy_timeout = ' . $previous);
        }
        if ($files === false) {
            throw new RuntimeException('No local project.');
        }
        return (int) $files;
    }

    /**
     * Serialize even replacement of an oversized database across processes.
     *
     * @return resource
     */
    public function writerLock(string $project)
    {
        $path = $this->path($project);
        if (is_link(dirname($path)) || is_link($path . '.lock')) {
            throw new RuntimeException('Invalid history lock.');
        }
        if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0700, true) && !is_dir(dirname($path))) {
            throw new RuntimeException('Cannot create history directory.');
        }
        return @fopen($path . '.lock', 'ce') ?: throw new RuntimeException('Cannot open history lock.');
    }

    /**
     * DELETE journaling bounds the temporary rollback file by modified
     * pages, even with a long running reader. No WAL backlog or lock waits.
     */
    private function database(string $path, bool $write, int $bytes = 0): PDO
    {
        if (is_link($path) || is_link(dirname($path))) {
            throw new RuntimeException('Invalid history location.');
        }
        if (class_exists(Sqlite::class)) {
            $attribute = Sqlite::ATTR_OPEN_FLAGS;
            $flags = $write ? Sqlite::OPEN_READWRITE | Sqlite::OPEN_CREATE : Sqlite::OPEN_READONLY;
        } else {
            // PHP 8.3 predates the driver-specific PDO subclasses.
            $attribute = PDO::SQLITE_ATTR_OPEN_FLAGS;
            $flags = $write ? PDO::SQLITE_OPEN_READWRITE | PDO::SQLITE_OPEN_CREATE : PDO::SQLITE_OPEN_READONLY;
        }
        $db = new PDO('sqlite:' . $path, options: [$attribute => $flags, PDO::ATTR_TIMEOUT => 0]);
        $db->exec('PRAGMA trusted_schema = OFF; PRAGMA foreign_keys = ON');
        if (!$write) {
            return $db;
        }
        $pages = intdiv($bytes, (int) $db->query('PRAGMA page_size')->fetchColumn());
        if ((int) $db->query('PRAGMA max_page_count = ' . $pages)->fetchColumn() > $pages) {
            // A smaller tier can never use this generation. Require an
            // idle database before replacing it under the project lock.
            $db->exec('BEGIN EXCLUSIVE; ROLLBACK');
            unset($db);
            if (!@unlink($path)) {
                throw new RuntimeException('Cannot retire oversized history.');
            }
            return $this->database($path, true, $bytes);
        }
        $db->exec('BEGIN IMMEDIATE');
        $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
        if ($version === 2) {
            return $db;
        }
        if ($version === 1) {
            $db->exec('ALTER TABLE memberships ADD COLUMN coupling INTEGER');
        }
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS generations(
                slot TEXT PRIMARY KEY, id TEXT, scope TEXT, head TEXT, cutoff INTEGER, shallow INTEGER,
                batch INTEGER, base TEXT, offset INTEGER, state TEXT, oldest INTEGER, first_batch INTEGER
            );
            CREATE TABLE IF NOT EXISTS commits(
                batch INTEGER, position INTEGER, commit_id TEXT, timestamp INTEGER, author_key TEXT,
                PRIMARY KEY(batch DESC, position), UNIQUE(batch, commit_id)
            ) WITHOUT ROWID;
            CREATE INDEX IF NOT EXISTS expiry ON commits(timestamp);
            CREATE TABLE IF NOT EXISTS memberships(
                batch INTEGER, position INTEGER, path TEXT, kind TEXT, from_path TEXT, coupling INTEGER,
                PRIMARY KEY(batch DESC, position, path),
                FOREIGN KEY(batch, position) REFERENCES commits(batch, position) ON DELETE CASCADE
            ) WITHOUT ROWID;
            CREATE INDEX IF NOT EXISTS by_path ON memberships(path);
            PRAGMA user_version = 2;
            COMMIT;
            BEGIN IMMEDIATE;
            SQL);
        return $db;
    }

    /**
     * A later cutoff is safe when no retained membership has aged out.
     * A backwards jump needs a fresh traversal to restore expired rows.
     *
     * @param array<string,mixed>|null $row
     * @param array<string,mixed> $target
     */
    private function matches(?array $row, array $target): bool
    {
        return $row !== null && $row['scope'] === $target['scope'] && $row['head'] === $target['head'] && $row['cutoff'] <= $target['cutoff'];
    }

    /**
     * Hash the actual boundary, including changes between two shallow states.
     * HEAD is separate to permit proving fast-forwards within the same scope.
     *
     * @return array<string,mixed>
     */
    private function capture(string $project, string $root, ProjectConfiguration $config, int $files, WorkBudget $budget): array
    {
        $limits = ProjectConfiguration::historyLimits($files);
        $fingerprint = (new HistoryReader($config, $files, $this->runner))->fingerprint($root, $budget);
        $result = $this->git($root, $files, $budget, ['rev-parse', '--path-format=absolute', '--git-path', 'shallow', '--is-shallow-repository', 'HEAD^{commit}']);
        $lines = explode("\n", rtrim($result, "\n"));
        if (count($lines) !== 3 || !HistoryRecord::validId($lines[2]) || !in_array($lines[1], ['true', 'false'], true)) {
            throw new RuntimeException('Invalid history scope.');
        }
        [$file, $shallow, $head] = $lines;
        $boundary = $shallow === 'true' ? implode("\n", array_keys(HistoryReader::boundaries($file, $limits['subprocess_bytes']))) : '';
        return [
            'scope' => hash('sha256', implode("\0", ['history-v5', $project, $root, $fingerprint, $limits['retained_bytes'], $shallow, $boundary])),
            'head' => $head, 'shallow' => (int) ($shallow === 'true'),
            'cutoff' => max(0, ($this->clock === null ? time() : ($this->clock)()) - $config->historyDays * 86400),
        ];
    }

    /**
     * Run a hardened scope or ancestry check against the same deadline.
     *
     * @param non-empty-list<string> $args
     */
    private function git(string $root, int $files, WorkBudget $budget, array $args): string
    {
        $ms = $budget->waitMs();
        if ($ms === 0) {
            throw new GitTimeout('History budget spent.');
        }
        $runner = $this->runner ?? new GitProcessRunner(ProjectConfiguration::historyLimits($files)['subprocess_bytes']);
        return $runner->run([...GitCommand::checked($root, $ms), '--no-replace-objects', ...$args], $ms, 'history');
    }

    /**
     * Preserve the original range and cutoff while resuming: changing
     * either would make Git's --skip refer to a different commit.
     *
     * @param array<string,mixed> $target
     * @param array<string,mixed>|null $published
     * @param array<string,mixed>|null $stage
     */
    private function advance(PDO $db, string $project, string $root, ProjectConfiguration $config, int $files, array $target, ?array $published, ?array $stage, WorkBudget $budget): HistoryGeneration
    {
        $resume = $this->matches($stage, $target) && $stage['id'] !== '';
        if (!$resume) {
            $db->exec("DELETE FROM generations WHERE slot='stage'");
        }
        if (!HistoryRetention::clean($db, $published, $budget, !$resume)) {
            return new HistoryGeneration('building', ['capped'], head: $target['head'], cutoff: $target['cutoff']);
        }
        if (!$resume) {
            $batch = ($published['batch'] ?? 0) + 1;
            $stage = $target + [
                'batch' => $batch, 'id' => bin2hex(random_bytes(16)), 'offset' => 0,
                'base' => $this->base($published, $target, $root, $files, $budget),
                'state' => 'building',
            ];
        }
        if ($stage['base'] !== $stage['head']) {
            // Reserve a quarter of remaining work for verifying the inputs
            // even when a read times out in the middle of a traversal.
            $read = WorkBudget::start(intdiv(3 * $budget->waitMs(), 4), static fn(): int => hrtime(true));
            $this->ingest($db, $stage, $root, $config, $files, $read);
        } else {
            $stage['state'] = 'ready';
        }

        clearstatcache(true);
        $live = ProjectConfigurationLoader::load($root, $this->roots);
        if (!$live->historyEnabled) {
            return new HistoryGeneration('disabled', ['disabled']);
        }
        $verified = $this->capture($project, $root, $live, $this->files($project, $root, $budget), $budget);
        $changed = $this->changed($project, $root, $live, $files, $budget);
        if ($changed !== null || !$this->matches($stage, $verified)) {
            return $changed ?? new HistoryGeneration('stale', ['stale']);
        }
        $this->save($db, $stage);
        if ($stage['state'] !== 'ready') {
            return $this->progress($stage);
        }
        $first = $stage['base'] === null ? $stage['batch'] : $published['first_batch'];
        $db->exec("DELETE FROM generations WHERE slot='published'");
        $db->prepare(<<<'SQL'
            UPDATE generations SET slot='published', state='current', first_batch=?, cutoff=?,
                oldest=(SELECT min(timestamp) FROM commits WHERE batch>=? AND timestamp>=?)
            WHERE slot='stage'
            SQL)->execute([$first, $verified['cutoff'], $first, $verified['cutoff']]);
        return $this->view($project, $root, $stage, $verified['cutoff']);
    }

    /**
     * The swap excludes expired and replaced rows immediately. Reclaim
     * their pages separately so cleanup never delays the pointer swap.
     * Another writer may already have advanced the watermark.
     */
    private function retire(PDO $db, WorkBudget $budget): void
    {
        try {
            $db->exec('BEGIN IMMEDIATE');
            $published = $db->query("SELECT * FROM generations WHERE slot='published'")->fetch(PDO::FETCH_ASSOC);
            if ($published) {
                HistoryRetention::clean($db, $published, $budget, false);
            }
            $db->exec('COMMIT');
        } catch (PDOException|GitTimeout) {
            // A busy reader or writer can defer reclamation to the next batch.
        }
    }

    /**
     * Only a successful ancestry proof permits reuse. Unknown ancestry,
     * including a missing old object, falls back to a complete rebuild.
     *
     * @param array<string,mixed>|null $published
     * @param array<string,mixed> $target
     */
    private function base(?array $published, array $target, string $root, int $files, WorkBudget $budget): ?string
    {
        if (!$published || $published['scope'] !== $target['scope'] || $published['cutoff'] > $target['cutoff']) {
            return null;
        }
        $old = $published['head'];
        if ($old !== $target['head']) {
            try {
                $this->git($root, $files, $budget, ['merge-base', '--is-ancestor', $old, $target['head']]);
                // A merge can interleave the new side with the old prefix
                // in --topo-order. Rebuild when concatenation is unproven.
                if ($this->git($root, $files, $budget, ['rev-list', '--merges', '--max-count=1', $old . '..' . $target['head']]) !== '') {
                    return null;
                }
            } catch (RuntimeException) {
                return null;
            }
        }
        return $old;
    }

    /**
     * The offset advances only after the whole record has been stored.
     * A partial membership insert is undone before checkpointing.
     *
     * @param array<string,mixed> $stage
     */
    private function ingest(PDO $db, array &$stage, string $root, ProjectConfiguration $config, int $files, WorkBudget $budget): void
    {
        $reader = new HistoryReader($config, $files, $this->runner, $stage['offset'], preserveContinuity: true);
        $commit = $db->prepare('INSERT INTO commits VALUES (?,?,?,?,?)');
        $membership = $db->prepare('INSERT INTO memberships VALUES (?,?,?,?,?,?)');
        $start = $stage['offset'];
        $stopped = false;
        foreach ($reader->read($root, $stage['head'], $stage['base'], $stage['cutoff'], $budget) as $record) {
            $key = [$stage['batch'], $reader->offset()];
            $db->exec('SAVEPOINT record');
            $commit->execute([...$key, $record->commitId, $record->timestamp, $record->authorKey]);
            foreach ($record->changes as $i => $change) {
                if ($i % 64 === 0 && $budget->spent()) {
                    $db->exec('ROLLBACK TO record; RELEASE record');
                    $stopped = true;
                    break;
                }
                $membership->execute([...$key, $change['path'], $change['kind'], $change['from'], $reader->classification($record, $change)]);
            }
            if ($stopped) {
                break;
            }
            $db->exec('RELEASE record');
            $stage['offset'] = $reader->offset();
        }
        if (!$stopped) {
            $stage['offset'] = $reader->offset();
        }
        if (in_array('unreadable', $reader->reasons(), true)) {
            $stage['state'] = 'unavailable';
        } elseif ($stopped || in_array('capped', $reader->reasons(), true)) {
            $stage['state'] = $stage['offset'] > $start ? 'building' : 'capped';
        } else {
            $stage['state'] = 'ready';
        }
    }

    /**
     * Persist a checkpoint inside the same transaction as the memberships.
     *
     * @param array<string,mixed> $stage
     */
    private function save(PDO $db, array $stage): void
    {
        $db->prepare("INSERT OR REPLACE INTO generations VALUES ('stage',?,?,?,?,?,?,?,?,?,NULL,NULL)")->execute([
            $stage['id'], $stage['scope'], $stage['head'], $stage['cutoff'], $stage['shallow'],
            $stage['batch'], $stage['base'], $stage['offset'], $stage['state'],
        ]);
    }

    /**
     * Report incomplete coverage without exposing a staged revision to callers.
     *
     * @param array<string,mixed> $stage
     */
    private function progress(array $stage): HistoryGeneration
    {
        $state = $stage['state'];
        $reasons = [$state === 'unavailable' ? 'unreadable' : 'capped'];
        if ($stage['shallow']) {
            $reasons[] = 'shallow';
        }
        return new HistoryGeneration($state, $reasons, head: $stage['head'], cutoff: $stage['cutoff'], offset: $stage['offset']);
    }

    /**
     * Reject stale handles even if a consumer retained one across refreshes.
     *
     * @param array<string,mixed> $published
     * @param array<string|int,true> $excluded
     */
    private function view(string $project, string $root, array $published, int $cutoff, array $excluded = []): HistoryGeneration
    {
        $id = $published['id'];
        return new HistoryGeneration(
            'current',
            $published['shallow'] ? ['shallow'] : [],
            $id,
            $published['head'],
            $cutoff,
            $published['offset'],
            function (?WorkBudget $budget) use ($project, $root, $id): PDO {
                if ($this->current($project, $root, $budget)?->id !== $id) {
                    throw new RuntimeException('History no longer current.');
                }
                return $this->database($this->path($project), false);
            },
            $excluded,
        );
    }
}
