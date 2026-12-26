<?php

declare(strict_types=1);

namespace Knossos\Store;

use Closure;
use PDO;
use RuntimeException;

/**
 * Rewrites payloads an earlier version stored as text in the compressed form
 * used now: cached scan results ({@see CachedPayload}) and archived
 * snapshots ({@see SnapshotPayload}). What they say stays the same.
 */
final readonly class StoredPayloadCompactor
{
    /** How many rows are rewritten in one transaction. */
    private const BATCH = 100;

    /** @param PDO $pdo the graph database; the caller keeps other writers out */
    public function __construct(private PDO $pdo) {}

    /**
     * Rewrite every payload still stored as text.
     *
     * @return int how many rows were rewritten
     */
    public function compact(): int
    {
        return $this->rewrite('contribution_cache', CachedPayload::encode(...))
            + $this->rewrite('scan_snapshots', static fn(string $stored): string => SnapshotPayload::binary(SnapshotPayload::decode($stored)));
    }

    /**
     * Rewrite one table's text payloads.
     *
     * @param Closure(string): string $encode the stored text to the bytes that replace it
     */
    private function rewrite(string $table, Closure $encode): int
    {
        $rowids = $this->pdo->query("SELECT rowid FROM {$table} WHERE typeof(payload_json) = 'text'")->fetchAll(PDO::FETCH_COLUMN);
        $read = $this->pdo->prepare("SELECT payload_json FROM {$table} WHERE rowid = ?");
        $write = $this->pdo->prepare("UPDATE {$table} SET payload_json = :payload WHERE rowid = :row");
        $done = 0;
        foreach (array_chunk($rowids, self::BATCH) as $batch) {
            $done += (new SqliteTransactions($this->pdo))->run(static function () use ($batch, $read, $write, $encode): int {
                $written = 0;
                foreach ($batch as $rowid) {
                    $read->execute([$rowid]);
                    $stored = (string) $read->fetchColumn();
                    $read->closeCursor();
                    try {
                        $payload = $encode($stored);
                    } catch (RuntimeException) {
                        // A damaged row is left as it is, for its reader to report.
                        continue;
                    }
                    $write->bindValue('payload', $payload, PDO::PARAM_LOB);
                    $write->bindValue('row', (int) $rowid, PDO::PARAM_INT);
                    $write->execute();
                    ++$written;
                }

                return $written;
            });
        }

        return $done;
    }
}
