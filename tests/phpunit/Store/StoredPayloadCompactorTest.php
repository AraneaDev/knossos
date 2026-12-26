<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Store;

use Knossos\Store\CachedPayload;
use Knossos\Store\SnapshotPayload;
use Knossos\Store\StoredPayloadCompactor;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/** Payloads an earlier version stored as text become compressed and say the same. */
#[Group('store')]
final class StoredPayloadCompactorTest extends KnossosTestCase
{
    public function testTextPayloadsAreRewrittenOnceAndADamagedOneIsLeftAlone(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $cached = '{"owner_key":"a.ts","nodes":[]}';
        $row = $pdo->prepare('INSERT INTO contribution_cache(project_id, owner_key, file_path, content_hash, scanner_id, scanner_version, configuration_hash, payload_json, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $row->execute([$ids['project'], 'a.ts', 'a.ts', 'h', 's', '1', 'c', $cached, '2026-01-01T00:00:00Z']);
        $facts = '{"schema":1,"facts":{}}';
        $snapshot = $pdo->prepare('INSERT INTO scan_snapshots(scan_id, project_id, scanner_set_hash, config_hash, complete, fact_count, byte_size, payload_json, captured_at) VALUES (?, ?, ?, ?, 1, 0, 23, ?, ?)');
        $scan = $pdo->prepare('INSERT INTO scans SELECT ' . $this->scanColumns($pdo) . ' FROM scans WHERE id = ?');
        foreach (['old' => SnapshotPayload::encode($facts), 'plain' => $facts, 'damaged' => SnapshotPayload::PREFIX . '!!'] as $name => $payload) {
            $scan->execute([$name, $ids['scan']]);
            $snapshot->execute([$name, $ids['project'], 'x', 'c', $payload, '2026-01-01T00:00:00Z']);
        }

        self::assertSame(3, (new StoredPayloadCompactor($pdo))->compact());

        $stored = $pdo->query('SELECT payload_json FROM contribution_cache')->fetchColumn();
        self::assertNotSame($cached, $stored);
        self::assertSame($cached, CachedPayload::decode($stored));
        $snapshots = $pdo->query('SELECT scan_id, payload_json FROM scan_snapshots')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (['old', 'plain'] as $name) {
            self::assertTrue(SnapshotPayload::isBinary($snapshots[$name]));
            self::assertSame($facts, SnapshotPayload::decode($snapshots[$name]));
        }
        self::assertSame(SnapshotPayload::PREFIX . '!!', $snapshots['damaged']);
        self::assertSame(0, (new StoredPayloadCompactor($pdo))->compact());
    }

    /** The columns of a scan, with a placeholder for its id. */
    private function scanColumns(PDO $pdo): string
    {
        $columns = array_column($pdo->query('PRAGMA table_info(scans)')->fetchAll(PDO::FETCH_ASSOC), 'name');

        return implode(', ', array_map(static fn(string $column): string => $column === 'id' ? '?' : $column, $columns));
    }
}
