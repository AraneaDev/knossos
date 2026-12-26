<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Store;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Scan\ProjectScanService;
use Knossos\Scan\ScanOptions;
use Knossos\Store\CachedPayload;
use Knossos\Store\MigrationRunner;
use Knossos\Store\SnapshotPayload;
use Knossos\Store\SqliteConnection;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

/** A database written with whole hashes in its ids goes on as if they had always been short. */
#[Group('store')]
final class ShorterIdsMigrationTest extends KnossosTestCase
{
    /** Every column that holds an id of this kind, and the kind's rows with it. */
    private const IDS = "SELECT m.name AS tbl, c.name AS col FROM sqlite_master m JOIN pragma_table_info(m.name) c WHERE m.type = 'table' AND c.type = 'TEXT' AND m.name NOT LIKE 'sqlite%'";

    #[TestWith(['incremental'])]
    #[TestWith(['full'])]
    public function testAScanOnAnUpgradedDatabaseFindsTheSameGraph(string $mode): void
    {
        $root = $this->scratchDirectory();
        mkdir($root . '/src');
        file_put_contents($root . '/src/A.php', "<?php\nnamespace App;\nfinal class A extends B { public function run(): void { \$this->stop(); } }\n");
        file_put_contents($root . '/src/B.php', "<?php\nnamespace App;\nclass B { public function stop(): void {} }\n");
        // A route makes the class behind it an entry point, a classification.
        file_put_contents($root . '/src/HomeCommand.php', "<?php\nnamespace App;\nuse Symfony\\Component\\Console\\Command\\Command;\nfinal class HomeCommand extends Command {}\n");
        $root = (string) realpath($root);
        $scanned = $this->freshTestDatabase();
        $first = (new ProjectScanService($scanned, self::repositoryRoot(), [$root]))->scan($root);
        $pdo = $this->asEarlierVersion($scanned, StableId::seed('root:' . $root));
        self::assertNotSame([], $this->wholeHashes($pdo));
        self::assertGreaterThan(0, (int) $pdo->query('SELECT COUNT(*) FROM classifications')->fetchColumn());
        $nodes = 'SELECT canonical_name || kind, id FROM nodes ORDER BY 1';
        $before = $pdo->query($nodes)->fetchAll(PDO::FETCH_KEY_PAIR);

        (new MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();

        self::assertSame([], $this->wholeHashes($pdo));
        self::assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
        self::assertSame(array_map(StableId::short(...), $before), $pdo->query($nodes)->fetchAll(PDO::FETCH_KEY_PAIR));
        foreach ($pdo->query('SELECT payload_json FROM contribution_cache')->fetchAll(PDO::FETCH_COLUMN) as $payload) {
            self::assertIsArray(json_decode(CachedPayload::decode($payload), true, 512, JSON_THROW_ON_ERROR));
        }

        file_put_contents($root . '/src/C.php', "<?php\nnamespace App;\nfinal class C {}\n");
        $roles = 'SELECT id, node_id || role || rule_id FROM classifications ORDER BY 1';
        $rolesBefore = $pdo->query($roles)->fetchAll(PDO::FETCH_KEY_PAIR);
        $second = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(mode: $mode));
        self::assertNotSame([], $rolesBefore);
        self::assertSame($rolesBefore, $pdo->query($roles)->fetchAll(PDO::FETCH_KEY_PAIR));
        self::assertSame($first->projectId, $second->projectId);
        self::assertSame(array_map(StableId::short(...), $before), array_intersect_key($pdo->query($nodes)->fetchAll(PDO::FETCH_KEY_PAIR), $before));

        // The first snapshot still holds the whole hashes, in its payload.
        $diff = ArchitectureQueryService::forDatabase($pdo)->services()->diffQueries->snapshotDiff($first->projectId, $first->snapshotId);
        $counts = array_map(static fn(array $section): array => $section['counts'], $diff->data['changes']);
        self::assertSame(0, $counts['components']['removed'] + $counts['components']['changed']);
        self::assertSame(0, $counts['relationships']['removed'] + $counts['relationships']['changed'] + $counts['relationships']['moved']);
        self::assertSame(['added' => 0, 'removed' => 0, 'changed' => 0], $counts['roles']);
        self::assertGreaterThan(0, $counts['components']['added']);
    }

    /** A database written without foreign keys can hold reads whose cache entry is gone. */
    public function testReadsAreKeptExceptThoseWithoutACacheEntry(): void
    {
        $pdo = $this->earlierSchema();
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec("INSERT INTO contribution_cache(project_id, owner_key, file_path, content_hash, scanner_id, scanner_version, configuration_hash, payload_json, updated_at) VALUES ('p', 'a', 'a', 'h', 's', '1', 'c', '{}', 't')");
        $pdo->exec("INSERT INTO contribution_reads VALUES ('p', 'a', 'x', 'h'), ('p', 'a', 'y', NULL), ('p', 'gone', 'x', 'h')");
        $pdo->exec('PRAGMA foreign_keys = ON');

        (new MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();

        self::assertSame([['a', 'x', 'h'], ['a', 'y', null]], $pdo->query('SELECT owner_key, read_path, read_hash FROM contribution_reads')->fetchAll(PDO::FETCH_NUM));
        self::assertSame(['blob', '{}'], [$pdo->query('SELECT typeof(payload_json) FROM contribution_cache')->fetchColumn(), CachedPayload::decode($pdo->query('SELECT payload_json FROM contribution_cache')->fetchColumn())]);
    }

    public function testTheConnectionKeepsItsOwnSettings(): void
    {
        $read = static fn(PDO $pdo): array => array_map(static fn(string $name): mixed => $pdo->query('PRAGMA ' . $name)->fetchColumn(), ['cache_size', 'secure_delete', 'temp_store', 'analysis_limit', 'foreign_keys']);
        $pdo = $this->earlierSchema();
        $before = $read($pdo);
        (new MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();

        self::assertSame($before, $read($pdo));
    }

    public function testAnotherProcessUpdatingTheDatabaseIsNamedInsteadOfWaitedFor(): void
    {
        $lock = $this->scratchDirectory() . '/migrate.lock';
        $held = fopen($lock, 'c');
        self::assertIsResource($held);
        self::assertTrue(flock($held, LOCK_EX));
        $this->expectExceptionMessage('is being updated');

        (new MigrationRunner(SqliteConnection::open(':memory:'), self::repositoryRoot() . '/migrations', $lock, 0))->migrate();
    }

    public function testASessionOfAnEarlierVersionCannotAddAProject(): void
    {
        $pdo = $this->freshTestDatabase();
        $this->expectExceptionMessage('Restart it to use the new version');
        $pdo->prepare("INSERT INTO projects(id, name, root_realpath, created_at, updated_at) VALUES (?, 'n', '/n', 't', 't')")->execute([StableId::seed('root:/n')]);
    }

    /** The schema before this migration, empty. */
    private function earlierSchema(): PDO
    {
        $migrations = $this->scratchDirectory();
        foreach (glob(self::repositoryRoot() . '/migrations/0*.sql') ?: [] as $file) {
            if (basename($file) < '036') {
                copy($file, $migrations . '/' . basename($file));
            }
        }
        $pdo = SqliteConnection::open(':memory:');
        (new MigrationRunner($pdo, $migrations))->migrate();

        return $pdo;
    }

    /**
     * What `$scanned` holds, as the version before wrote it: the ids with a
     * whole hash (a project's own from `$seed`, any other's padded), the cached
     * results as JSON and the snapshots with those same ids in them.
     */
    private function asEarlierVersion(PDO $scanned, string $seed): PDO
    {
        $long = static fn(mixed $value): mixed => is_string($value) && preg_match('/\A[a-z_]+_[0-9a-f]{24}\z/', $value) === 1
            ? (str_starts_with($seed, $value) ? $seed : $value . str_repeat('0', 40)) : $value;
        $pdo = $this->earlierSchema();
        $pdo->exec('PRAGMA foreign_keys = OFF');
        foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite%' AND name NOT IN ('schema_migrations', 'stored_answers')")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            foreach ($scanned->query("SELECT * FROM {$table}")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $row = array_map($long, $row);
                if (in_array($table, ['classifications', 'edges'], true)) {
                    // Hashed from the component's id, so another hash than the one a scan gives it now.
                    $row['id'] = self::rehashed((string) $row['id']);
                }
                if ($table === 'contribution_cache') {
                    $row['payload_json'] = CachedPayload::decode($row['payload_json']);
                } elseif ($table === 'scan_snapshots') {
                    $row['payload_json'] = SnapshotPayload::encode((string) preg_replace_callback('/"([a-z_]+_[0-9a-f]{24})"/', static fn(array $id): string => '"' . (str_starts_with($id[1], 'edge_') ? self::rehashed($long($id[1])) : $long($id[1])) . '"', SnapshotPayload::decode($row['payload_json'])));
                }
                $pdo->prepare(sprintf('INSERT INTO %s(%s) VALUES (%s)', $table, implode(', ', array_keys($row)), implode(', ', array_fill(0, count($row), '?'))))->execute(array_values($row));
            }
        }
        $pdo->exec('PRAGMA foreign_keys = ON');

        return $pdo;
    }

    /** An id of the same kind with another whole hash. */
    private static function rehashed(string $id): string
    {
        return preg_replace('/[0-9a-f]+\z/', '', $id) . hash('sha256', $id);
    }

    /** @return list<string> the columns holding an id with a whole hash */
    private function wholeHashes(PDO $pdo): array
    {
        $found = [];
        foreach ($pdo->query(self::IDS)->fetchAll(PDO::FETCH_ASSOC) as ['tbl' => $table, 'col' => $column]) {
            foreach ($pdo->query("SELECT DISTINCT {$column} FROM {$table}")->fetchAll(PDO::FETCH_COLUMN) as $value) {
                if (is_string($value) && StableId::short($value) !== $value) {
                    $found[] = $table . '.' . $column;
                    break;
                }
            }
        }

        return $found;
    }
}
