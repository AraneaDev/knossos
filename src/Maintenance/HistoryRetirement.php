<?php

declare(strict_types=1);

namespace Knossos\Maintenance;

use Closure;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\ProjectWriterLock;
use Knossos\Store\ProjectRepository;
use PDO;
use RuntimeException;
use Throwable;

/** Retire a project's graph and derived history under the same pair of writer locks. */
final readonly class HistoryRetirement
{
    public function __construct(private PDO $pdo) {}

    /**
     * Keep the lock inode across removal. A worker already waiting at the
     * boundary will recheck registration after acquiring it. Unlink before
     * commit so a filesystem error leaves a registered, rebuildable project.
     *
     * @param (Closure():void)|null $prepare Prepare the destination under both source locks, before the transaction.
     * @param (Closure():void)|null $transfer Move any annotations in this transaction.
     */
    public function remove(string $projectId, ?Closure $transfer = null, ?Closure $prepare = null): void
    {
        $lease = (new ProjectWriterLock($this->pdo))->acquire($projectId);
        try {
            $path = null;
            if ($this->pdo->query('PRAGMA database_list')->fetchColumn(2)) {
                $index = RuntimeFactory::historyIndex($this->pdo, []);
                $path = $index->path($projectId);
                $lock = $index->writerLock($projectId);
                if (!flock($lock, LOCK_EX | LOCK_NB)) {
                    throw new RuntimeException('History writer busy. Retry the original operation.');
                }
            }
            if ($prepare !== null) {
                $prepare();
            }
            $this->pdo->beginTransaction();
            if ($transfer !== null) {
                $transfer();
            }
            (new ProjectRepository($this->pdo))->remove($projectId);
            if ($path !== null) {
                foreach ([$path, $path . '-journal', $path . '-wal', $path . '-shm'] as $file) {
                    clearstatcache(true, $file);
                    if ((file_exists($file) || is_link($file)) && !@unlink($file)) {
                        throw new RuntimeException('Cannot retire project history.');
                    }
                }
            }
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        } finally {
            if (isset($lock)) {
                fclose($lock);
            }
            $lease->release();
        }
    }
}
