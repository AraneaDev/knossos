<?php

declare(strict_types=1);

namespace Knossos\Git;

use Knossos\Query\RequestBudget;
use PDO;

/** Bounded reclamation of unpublished batches and expired activity. */
final class HistoryRetention
{
    /**
     * Limit each cascading delete to a single bounded commit. Keep a
     * matching in-progress traversal intact even if its cutoff is older.
     *
     * @param array<string,mixed>|null $published
     */
    public static function clean(PDO $db, ?array $published, RequestBudget $budget, bool $abandon): bool
    {
        $high = $published['batch'] ?? 0;
        $removed = false;
        $rules = [
            'batch < ?' => [$published['first_batch'] ?? 0],
        ];
        if ($abandon) {
            $rules['batch > ?'] = [$high];
        }
        if ($published !== null) {
            // Nothing beyond the last in-window commit can affect a count.
            $last = $db->prepare('SELECT batch,position FROM commits WHERE batch BETWEEN ? AND ? AND timestamp >= ? ORDER BY batch,position DESC LIMIT 1');
            $last->execute([$published['first_batch'], $high, $published['cutoff']]);
            $end = $last->fetch(PDO::FETCH_ASSOC);
            $last->closeCursor();
            if ($end) {
                $rules['batch < ?'] = [$end['batch']];
                $rules['batch = ? AND position > ?'] = [$end['batch'], $end['position']];
            } else {
                $rules['batch <= ?'] = [$high];
            }
        }
        foreach ($rules as $where => $values) {
            $delete = $db->prepare("DELETE FROM commits WHERE (batch,position) = (SELECT batch,position FROM commits WHERE $where LIMIT 1)");
            do {
                $delete->execute($values);
                $removed = $removed || $delete->rowCount() > 0;
                if ($budget->spent()) {
                    if (!$removed) {
                        throw new GitTimeout('History budget spent.');
                    }
                    return false;
                }
            } while ($delete->rowCount() > 0);
        }
        return $published === null || self::compact($db, $high, $published['cutoff'], $budget);
    }

    /** Retain only path transitions needed to trace older in-window activity. */
    private static function compact(PDO $db, int $high, int $cutoff, RequestBudget $budget): bool
    {
        $next = $db->prepare('SELECT batch,position FROM commits WHERE timestamp < ? AND batch <= ? LIMIT 1');
        $drop = $db->prepare("DELETE FROM memberships WHERE batch=? AND position=? AND kind NOT IN ('A','D','C','R')");
        $empty = $db->prepare('DELETE FROM commits WHERE batch=? AND position=? AND NOT EXISTS (SELECT 1 FROM memberships WHERE batch=? AND position=?)');
        $clear = $db->prepare('UPDATE commits SET commit_id=NULL, timestamp=NULL, author_key=NULL WHERE batch=? AND position=?');
        while (true) {
            $next->execute([$cutoff, $high]);
            $key = $next->fetch(PDO::FETCH_NUM);
            $next->closeCursor();
            if (!$key) {
                return true;
            }
            $drop->execute($key);
            $empty->execute([...$key, ...$key]);
            if ($empty->rowCount() === 0) {
                $clear->execute($key);
            }
            if ($budget->spent()) {
                return false;
            }
        }
    }
}
