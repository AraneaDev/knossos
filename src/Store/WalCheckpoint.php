<?php

declare(strict_types=1);

namespace Knossos\Store;

use PDO;
use Throwable;

/**
 * Checkpoints the write-ahead log at a quiet moment and truncates it to nothing.
 *
 * SQLite checkpoints on its own only when a write commits, and only as far as
 * the oldest open reader allows. A reader open at that moment (a server
 * answering a call, a watcher polling, a metrics warmer) leaves the log at the
 * size of the last scan, and `journal_size_limit` only trims it when the next
 * write restarts the log. A database that is read for hours between scans
 * therefore kept a log of hundreds of megabytes for hours.
 *
 * A best effort and never a failure: a passive checkpoint first copies what it
 * can without blocking anyone, then a truncating one empties the log if no
 * reader still needs it. Both run with no busy timeout, so a busy database
 * returns at once and the next attempt tries again.
 */
final class WalCheckpoint
{
    private function __construct() {}

    /**
     * Whether the log was fully checkpointed and truncated. False when the
     * connection is inside a transaction, has no write-ahead log, or a reader
     * or writer was busy; never throws.
     */
    public static function truncate(PDO $pdo): bool
    {
        if ($pdo->inTransaction()) {
            return false;
        }
        try {
            if (strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn()) !== 'wal') {
                return false;
            }
            $timeout = (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn();
        } catch (Throwable) {
            return false;
        }
        try {
            $pdo->exec('PRAGMA busy_timeout = 0');
            $pdo->query('PRAGMA wal_checkpoint(PASSIVE)')->fetchAll();
            $row = $pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetch(PDO::FETCH_NUM);

            return is_array($row) && (int) $row[0] === 0;
        } catch (Throwable) {
            return false;
        } finally {
            try {
                $pdo->exec('PRAGMA busy_timeout = ' . $timeout);
            } catch (Throwable) {
            }
        }
    }
}
