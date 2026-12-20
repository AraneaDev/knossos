<?php

declare(strict_types=1);

namespace Knossos\Result;

use Closure;
use PDO;
use Throwable;

/**
 * Disposable sidecar. Offsets refer to materialized positions, so duplicate
 * ranks and repeated reads never require a sort or a new graph traversal.
 */
final readonly class PageStore
{
    private const QUOTA = 32 * 1024 * 1024;
    private const TTL = 600;
    private const MAX_ROWS = 100000;
    private const MAX_PAGE = 1000;

    // Unrecognized fields reject the whole list. In particular neither free-form
    // scanner attributes, source, signatures nor request metadata have a slot.
    private const FIELDS = [
        'id', 'kind', 'name', 'canonical_name', 'display_name', 'origin', 'confidence', 'type',
        'path', 'line', 'start_line', 'end_line', 'start_column', 'end_column', 'language',
        'component_id', 'source_id', 'target_id', 'edge_id', 'boundary_id', 'file_id', 'node_id',
        'source_component_id', 'target_component_id', 'edge_kind', 'relationship', 'direction',
        'rank', 'score', 'distance', 'depth', 'count', 'size', 'weight', 'fan_in', 'fan_out',
        'total', 'changed', 'added', 'removed', 'severity', 'status', 'rule_id', 'category',
    ];
    private const NESTED = [
        'component', 'node', 'target', 'via', 'members', 'roles', 'boundaries', 'edges',
        'nodes', 'components', 'files', 'evidence', 'from', 'to', 'location', 'items',
    ];

    /** @param (Closure(): int)|null $clock Unix seconds. A null path disables storage. */
    public function __construct(private ?string $path, private ?Closure $clock = null) {}

    /**
     * Retain only the omitted suffix of a ranked list. Never return a handle
     * until eviction, rows, scope and first offset have committed together.
     *
     * @param list<mixed> $rows
     * @param array<string, array<string, array<string, mixed>>> $legends
     */
    public function put(PageScope $scope, array $rows, int $offset, array $legends = []): ?string
    {
        $total = count($rows);
        if ($this->path === null || !array_is_list($rows) || $offset < 0 || $offset >= $total || $total - $offset > self::MAX_ROWS) {
            return null;
        }
        try {
            $identity = $scope->encode();
            if ($identity === null || !self::safeLegends($legends)) {
                return null;
            }
            $bytes = strlen($identity);
            $refs = [];
            $strings = preg_match('/(^|\.)(files|changed_files|unresolved_files|members|via|components|tests|paths|items)$/D', $scope->section);
            $encoded = [];
            for ($i = $offset; $i < $total; ++$i) {
                $remaining = self::QUOTA - $bytes;
                $row = $rows[$i];
                if (is_array($row) ? array_is_list($row) : !$strings) {
                    return null;
                }
                if (!self::safeRow($row, $remaining)) {
                    return null;
                }
                if ($legends !== []) {
                    self::references($row, $refs);
                }
                $encoded[$i] = self::json($row);
                $bytes += strlen($encoded[$i]);
                if ($bytes > self::QUOTA) {
                    return null;
                }
            }

            $legend = self::json(self::referencedLegends($legends, $refs));
            $bytes += strlen($legend);
            if ($bytes > self::QUOTA) {
                return null;
            }
            $db = $this->open();
            $db->exec('BEGIN IMMEDIATE');
            $db->exec(self::SCHEMA);
            $now = $this->now();
            self::makeRoom($db, $scope->projectId, $bytes, $now);
            $db->prepare('INSERT INTO lists(project, created, scope, legends, total, bytes) VALUES(?,?,?,?,?,?)')
                ->execute([$scope->projectId, $now, $identity, $legend, $total, $bytes]);
            $id = (int) $db->lastInsertId();
            $insert = $db->prepare('INSERT INTO ranked VALUES(?,?,?)');
            foreach ($encoded as $position => $row) {
                $insert->execute([$id, $position, $row]);
            }
            return self::commitHandle($db, $id, $offset);
        } catch (Throwable) {
            // Closing the dedicated connection rolls back an unfinished write.
            return null;
        }
    }

    /**
     * Resolve the saved query only against the currently authorized graph row.
     * The caller still checks scan existence and refreshes drift on every read.
     *
     * @param array<string, mixed> $project
     */
    public function resolve(array $project, string $cursor, ?string $historyGeneration = null): ?PageScope
    {
        try {
            $record = $this->lookup($cursor);
            if ($record === null) {
                return null;
            }
            $scope = PageScope::decode($record['scope']);
            return $scope->projectId === ($project['id'] ?? null)
                && $scope->root === ($project['root_realpath'] ?? null)
                && $scope->snapshotId === ($project['active_scan_id'] ?? null)
                && $scope->historyGeneration === $historyGeneration ? $scope : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A miss, expired handle or invalid scope returns an empty array.
     * Keep reads within one SQLite snapshot, even during concurrent eviction.
     *
     * @return array{}|array{rows: list<mixed>, legends: array<string, mixed>, offset: int, total: int}
     */
    public function read(PageScope $scope, string $cursor, int $limit): array
    {
        try {
            $record = $this->lookup($cursor, $scope);
            if ($record === null || $limit < 1) {
                return [];
            }
            $db = $record['db'];
            $query = $db->prepare('SELECT payload FROM ranked WHERE list_id = ? AND position >= ? ORDER BY position LIMIT ?');
            $limit = min($limit, self::MAX_PAGE, $record['total'] - $record['position']);
            $query->execute([$record['id'], $record['position'], $limit]);
            $rows = [];
            while (($row = $query->fetchColumn()) !== false) {
                $rows[] = json_decode($row, true, 32, JSON_THROW_ON_ERROR);
            }
            if (count($rows) !== $limit) {
                return [];
            }
            $legend = $db->prepare('SELECT legends FROM lists WHERE id = ?');
            $legend->execute([$record['id']]);
            $legends = json_decode($legend->fetchColumn(), true, 32, JSON_THROW_ON_ERROR);
            return ['rows' => $rows, 'legends' => $legends, 'offset' => $record['position'], 'total' => $record['total']];
        } catch (Throwable) {
            return [];
        }
    }

    /** Issue a stable handle only for positive progress after final byte fitting. */
    public function advance(PageScope $scope, string $cursor, int $shown): ?string
    {
        try {
            $record = $this->lookup($cursor, $scope, true);
            if ($record === null || $shown < 1 || $shown > self::MAX_PAGE || $shown >= $record['total'] - $record['position']) {
                return null;
            }
            return self::commitHandle($record['db'], $record['id'], $record['position'] + $shown);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Bind a live handle to its immutable scope within one transaction.
     * @return array{db: PDO, id: int, scope: string, total: int, position: int}|null
     */
    private function lookup(string $cursor, ?PageScope $scope = null, bool $write = false): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $cursor) || $this->path === null || !is_file($this->path)) {
            return null;
        }
        $db = $this->open();
        $db->exec($write ? 'BEGIN IMMEDIATE' : 'BEGIN');
        $lookup = $db->prepare(
            'SELECT id, scope, total, position FROM handles JOIN lists ON lists.id = handles.list_id
             WHERE cursor = ? AND created > ? AND created <= ?',
        );
        $now = $this->now();
        $lookup->execute([$cursor, $now - self::TTL, $now]);
        $row = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($scope !== null && $scope->encode() !== $row['scope'])) {
            return null;
        }
        return ['db' => $db] + $row;
    }

    /** Preserve the first handle issued for the same absolute offset. */
    private static function commitHandle(PDO $db, int $id, int $offset): string
    {
        $db->prepare('INSERT INTO handles VALUES(?,?,?) ON CONFLICT(list_id, position) DO NOTHING')
            ->execute([$id, $offset, bin2hex(random_bytes(32))]);
        $query = $db->prepare('SELECT cursor FROM handles WHERE list_id = ? AND position = ?');
        $query->execute([$id, $offset]);
        $cursor = $query->fetchColumn();
        $db->exec('COMMIT');
        return $cursor;
    }

    /** Keep the newest prefix that fits, using insertion order to break ties. */
    private static function makeRoom(PDO $db, string $project, int $bytes, int $now): void
    {
        $db->prepare('DELETE FROM lists WHERE id IN (SELECT id FROM lists WHERE created <= ? ORDER BY created LIMIT 32)')->execute([$now - self::TTL]);
        $db->prepare(
            'DELETE FROM lists WHERE id IN (
                SELECT id FROM (
                    SELECT id, SUM(bytes) OVER (ORDER BY created DESC, id DESC) AS used
                    FROM lists WHERE project = ?
                ) WHERE used > CAST(? AS INTEGER)
            )',
        )->execute([$project, self::QUOTA - $bytes]);
    }

    /** Acquire no graph locks and never wait for another sidecar reader or writer. */
    private function open(): PDO
    {
        $path = $this->path;
        if ($path === null || is_link($path)) {
            throw new \RuntimeException('Page storage is unavailable.');
        }
        if (!is_file($path)) {
            $file = @fopen($path, 'xb');
            if ($file === false) {
                throw new \RuntimeException('Page storage cannot be created.');
            }
            fclose($file);
            if (!@chmod($path, 0600)) {
                throw new \RuntimeException('Page storage cannot be made private.');
            }
        }
        clearstatcache(true, $path);
        $mode = @fileperms($path);
        if ($mode === false || ($mode & 0077) !== 0) {
            throw new \RuntimeException('Page storage is not private.');
        }
        $db = new PDO('sqlite:' . $path, options: [PDO::ATTR_TIMEOUT => 0]);
        $db->exec('PRAGMA foreign_keys = ON');
        return $db;
    }

    /** Read wall time shared by processes, in seconds. */
    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    /** Encode once for both byte accounting and storage. */
    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION, 32);
    }

    /**
     * Accept only the two legend formats emitted by the compact renderer.
     * @param array<string, array<string, array<string, mixed>>> $legends
     */
    private static function safeLegends(array $legends): bool
    {
        $remaining = self::QUOTA;
        foreach ($legends as $name => $entries) {
            if (!in_array($name, ['component_legend', 'boundary_legend'], true) || !is_array($entries)) {
                return false;
            }
            foreach ($entries as $key => $entry) {
                $remaining -= strlen((string) $key);
                $identity = $name === 'component_legend' ? 'kind' : 'name';
                if (!is_array($entry) || !is_string($entry[$identity] ?? null) || !self::safeRow($entry, $remaining)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Keep boundary entries reached through a retained component as well as direct references.
     * @param array<string, mixed> $legends
     * @param array<string, true> $refs
     * @return array<string, mixed>
     */
    private static function referencedLegends(array $legends, array $refs): array
    {
        $kept = [];
        foreach (['component_legend', 'boundary_legend'] as $name) {
            $entries = array_intersect_key($legends[$name] ?? [], $refs);
            if ($entries !== []) {
                $kept[$name] = $entries;
                self::references($entries, $refs);
            }
        }
        return $kept;
    }

    /**
     * Collect candidate legend keys in the same way as the final result formatter.
     * @param array<string, true> $refs
     */
    private static function references(mixed $value, array &$refs): void
    {
        if (is_string($value)) {
            $refs[$value] = true;
        } elseif (is_array($value)) {
            foreach ($value as $item) {
                self::references($item, $refs);
            }
        }
    }

    /** Validate every level before encoding. Lists of names and paths are also valid rows. */
    private static function safeRow(mixed $row, int &$remaining, int $depth = 0): bool
    {
        if (is_string($row)) {
            $remaining -= strlen($row) + 2;
            return $remaining >= 0;
        }
        if (!is_array($row) || $depth > 10 || count($row) > self::MAX_ROWS) {
            return false;
        }
        $remaining -= 2;
        $list = array_is_list($row);
        foreach ($row as $key => $value) {
            if ($remaining < 0) {
                return false;
            }
            if ($list || in_array($key, self::NESTED, true)) {
                if (!self::safeRow($value, $remaining, $depth + 1)) {
                    return false;
                }
            } elseif ($key === 'source' && in_array($value, ['explicit', 'inferred'], true)) {
                continue;
            } elseif (!in_array($key, self::FIELDS, true) || (!is_scalar($value) && $value !== null)) {
                return false;
            } else {
                $remaining -= strlen($key) + (is_string($value) ? strlen($value) : 1);
            }
        }
        return $remaining >= 0;
    }

    private const SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS lists (
            id INTEGER PRIMARY KEY, project TEXT NOT NULL, created INTEGER NOT NULL,
            scope TEXT NOT NULL, legends TEXT NOT NULL, total INTEGER NOT NULL, bytes INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS expiry ON lists(created);
        CREATE INDEX IF NOT EXISTS eviction ON lists(project, created, id);
        CREATE TABLE IF NOT EXISTS ranked (
            list_id INTEGER REFERENCES lists(id) ON DELETE CASCADE,
            position INTEGER NOT NULL, payload TEXT NOT NULL, PRIMARY KEY(list_id, position)
        ) WITHOUT ROWID;
        CREATE TABLE IF NOT EXISTS handles (
            list_id INTEGER REFERENCES lists(id) ON DELETE CASCADE,
            position INTEGER NOT NULL, cursor TEXT UNIQUE NOT NULL, PRIMARY KEY(list_id, position)
        ) WITHOUT ROWID;
        SQL;
}
