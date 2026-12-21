<?php

declare(strict_types=1);

namespace Knossos\Result;

use Closure;
use Knossos\Mcp\JsonRpc;
use Knossos\Mcp\ResponseOptions;
use Knossos\Query\RequestBudget;
use PDO;
use Throwable;

/**
 * Disposable sidecar. Offsets refer to materialized positions, so duplicate
 * ranks and repeated reads never require a sort or a new graph traversal.
 */
final readonly class PageStore
{
    private const QUOTA = 32 * 1024 * 1024;
    private const UNIT_LIMIT = 2 * 1024 * 1024;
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
        'occurrence_id', 'coupling_score', 'seed_path', 'declaration_count', 'covered_days', 'bulk_commits', 'formatting_edits', 'unclassified_edits', 'seed_commits', 'related_commits', 'shared_commits', 'union_commits',
        'in_degree', 'out_degree', 'cross_boundary_degree', 'rank', 'score', 'distance', 'depth', 'count', 'size', 'weight', 'fan_in', 'fan_out',
        'total', 'changed', 'added', 'removed', 'severity', 'status', 'rule_id', 'category',
        'line_count', 'bytes', 'no_inbound_edge', 'path_confidence', 'test', 'reachability', 'reason_code', 'code', 'relative_path',
    ];
    private const DESCRIPTOR = ['id', 'kind', 'name', 'canonical_name', 'display_name', 'origin', 'confidence', 'type'];
    private const CITATION = ['occurrence_id', 'path', 'start_line', 'end_line', 'start_column', 'end_column', 'line', 'component_id', 'edge_id', 'file_id', 'source_id', 'target_id', 'kind'];

    /** @param (Closure(): int)|null $clock Unix seconds. A null path disables storage. */
    public function __construct(private ?string $path, private ?Closure $clock = null) {}

    /**
     * Retain only the omitted suffix of a ranked list. Never return a handle
     * until eviction, rows, scope and first offset have committed together.
     *
     * @param (Closure(mixed, string): mixed)|null $projectRow Optional source-free projection of a producer record.
     * @param list<mixed> $rows
     * @param array<string, array<string, array<string, mixed>>> $legends
     */
    public function put(PageScope $scope, array $rows, int $offset, array $legends = [], ?Closure $projectRow = null, ?RequestBudget $budget = null): ?string
    {
        $total = count($rows);
        if ($this->path === null || !array_is_list($rows) || $offset < 0 || $offset >= $total || $total - $offset > self::MAX_ROWS) {
            return null;
        }
        try {
            $memoryLimit = ini_parse_quantity((string) ini_get('memory_limit'));
            if (!self::hasHeadroom($memoryLimit)) {
                return null;
            }
            $identity = $scope->encode();
            if ($identity === null || !self::safeLegends($legends)) {
                return null;
            }
            // Rows are indivisible. Reserve space for the qualified envelope and next action.
            $rowLimit = ResponseOptions::CEILINGS['full'] - strlen($identity) - 4096;
            $bytes = strlen($identity);
            $refs = [];
            $parts = explode('.', $scope->section);
            $section = end($parts);
            $encoded = [];
            for ($i = $offset; $i < $total; ++$i) {
                if ($budget?->spent()) {
                    return null;
                }
                $remaining = self::UNIT_LIMIT;
                $row = $projectRow === null ? $rows[$i] : $projectRow($rows[$i], $section);
                if (!self::hasHeadroom($memoryLimit) || !self::fitsUnit($row, $remaining) || !self::safeRow($row, $section)) {
                    return null;
                }
                if ($legends !== []) {
                    self::references($row, $refs, $legends);
                }
                $encoded[$i] = self::json($row);
                $bytes += strlen($encoded[$i]);
                if ($bytes > self::QUOTA || strlen($encoded[$i]) > $rowLimit) {
                    return null;
                }
            }

            if (!self::hasHeadroom($memoryLimit)) {
                return null;
            }
            $legend = self::json(self::referencedLegends($legends, $refs));
            $bytes += strlen($legend);
            if ($bytes > self::QUOTA || $budget?->spent()) {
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
                if ($budget?->spent()) {
                    return null;
                }
                $insert->execute([$id, $position, $row]);
            }
            return $budget?->spent() ? null : self::commitHandle($db, $id, $offset);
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
     * @param string|(Closure(?string):bool)|null $historyGeneration Verify only a generation actually used.
     */
    public function resolve(array $project, string $cursor, string|Closure|null $historyGeneration = null): ?PageScope
    {
        try {
            $record = $this->lookup($cursor);
            if ($record === null) {
                return null;
            }
            $scope = PageScope::decode($record['scope']);
            unset($record); // Release the page read transaction before a possible Git probe.
            return $scope->projectId === ($project['id'] ?? null)
                && $scope->root === ($project['root_realpath'] ?? null)
                && $scope->snapshotId === ($project['active_scan_id'] ?? null)
                && $scope->archiveGeneration === ($project['generation'] ?? null)
                && ($historyGeneration instanceof Closure
                    ? $historyGeneration($scope->historyGeneration)
                    : $scope->historyGeneration === $historyGeneration) ? $scope : null;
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
    public function read(PageScope $scope, string $cursor, int $limit, int $bytes = PHP_INT_MAX): array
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
                $bytes -= strlen($row);
                if ($bytes <= 0) {
                    break;
                }
            }
            if ($bytes > 0 && count($rows) !== $limit) {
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
        return json_encode($value, JsonRpc::WIRE_FLAGS | JSON_PRESERVE_ZERO_FRACTION, 32);
    }

    /**
     * Accept only the two legend formats emitted by the compact renderer.
     * @param array<string, array<string, array<string, mixed>>> $legends
     */
    private static function safeLegends(array $legends): bool
    {
        $remaining = self::UNIT_LIMIT;
        if (!self::fitsUnit($legends, $remaining)) {
            return false;
        }
        foreach ($legends as $name => $entries) {
            if (!in_array($name, ['component_legend', 'boundary_legend'], true) || !is_array($entries)) {
                return false;
            }
            foreach ($entries as $key => $entry) {
                if (!self::label((string) $key) || !is_array($entry)) {
                    return false;
                }
                if ($name === 'boundary_legend') {
                    if (count($entry) !== 2 || !self::label($entry['name'] ?? null) || !in_array($entry['source'] ?? null, ['explicit', 'inferred'], true)) {
                        return false;
                    }
                } elseif (!self::componentLegend($entry)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Admit only the non-source fields emitted by ComponentLegend.
     * @param array<string, mixed> $entry
     */
    private static function componentLegend(array $entry): bool
    {
        foreach ($entry as $key => $value) {
            $valid = match ($key) {
                'kind', 'origin', 'confidence', 'id' => self::label($value),
                'boundaries', 'roles' => self::collection($key, $value),
                default => false,
            };
            if (!$valid) {
                return false;
            }
        }
        return isset($entry['kind']);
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
                self::references($entries, $refs, $legends);
            }
        }
        return $kept;
    }

    /**
     * Collect candidate legend keys in the same way as the final result formatter.
     * @param array<string, true> $refs
     * @param array<string, mixed> $legends
     */
    private static function references(mixed $value, array &$refs, array $legends): void
    {
        if (is_string($value) && (isset($legends['component_legend'][$value]) || isset($legends['boundary_legend'][$value]))) {
            $refs[$value] = true;
        } elseif (is_array($value)) {
            foreach ($value as $item) {
                self::references($item, $refs, $legends);
            }
        }
    }

    /**
     * Bound each encoding allocation before calling json_encode. A control
     * byte can expand to six JSON bytes. Charge overhead for every list
     * element and key, even when many values share one PHP string.
     */
    private static function fitsUnit(mixed $value, int &$remaining, int $depth = 0): bool
    {
        $remaining -= 32;
        if (is_string($value)) {
            $remaining -= 6 * strlen($value);
        }
        if ($remaining < 0 || $depth > 8) {
            return false;
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $remaining -= 6 * strlen((string) $key);
                if (!self::fitsUnit($item, $remaining, $depth + 1)) {
                    return false;
                }
            }
        }
        return true;
    }

    /** Leave room for temporary JSON buffers, the result wrapper and SQLite. */
    private static function hasHeadroom(int $memoryLimit): bool
    {
        return $memoryLimit < 0 || $memoryLimit - memory_get_usage(true) >= 12 * 1024 * 1024;
    }

    /** Restrict text to bounded, single-line graph identifiers, names and paths. */
    private static function label(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 65536
            && preg_match('~\A[\p{L}\p{M}\p{N}_./\\\\:@$#,+()\[\] -]+\z~u', $value) === 1;
    }

    /**
     * A nested record can only contain the scalar fields declared for its type.
     * @param list<string> $fields
     */
    private static function record(mixed $value, array $fields): bool
    {
        if (!is_array($value) || array_is_list($value)) {
            return false;
        }
        foreach ($value as $key => $item) {
            if (!in_array($key, $fields, true) || !self::scalar($key, $item)) {
                return false;
            }
        }
        return true;
    }

    /** Never treat string values as records or accept arbitrary text in numeric columns. */
    private static function scalar(string $key, mixed $value): bool
    {
        if ($key === 'last_changed_at') {
            return $value === null || (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value) === 1);
        }
        if ($key === 'reason') {
            return $value === 'history_excluded';
        }
        if (in_array($key, ['commit_count', 'author_count', 'commit_weight', 'author_weight', 'static_proximity_weight', 'declaration_count', 'covered_days', 'bulk_commits', 'formatting_edits', 'unclassified_edits', 'seed_commits', 'related_commits', 'shared_commits', 'union_commits', 'in_degree', 'out_degree', 'cross_boundary_degree', 'line', 'start_line', 'end_line', 'start_column', 'end_column', 'distance', 'depth', 'count', 'rank', 'size'], true)) {
            return $value === null || is_int($value);
        }
        return $value === null || is_bool($value) || is_int($value) || is_float($value) || self::label($value);
    }

    /** Each citation needs a graph identifier or a path, with optional coordinates. */
    private static function citation(mixed $item): bool
    {
        return self::record($item, self::CITATION)
            && (is_string($item['path'] ?? null) || is_string($item['component_id'] ?? null) || is_string($item['edge_id'] ?? null));
    }

    /** Only descriptor lists whose schemas use symbolic references can hold strings. */
    private static function collection(string $key, mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            $valid = match ($key) {
                'evidence' => self::citation($item),
                'history_reasons' => in_array($item, ['shallow', 'window_limit', 'unclassified'], true),
                'roles', 'boundaries' => self::label($item) && !str_contains($item, ' '),
                'via', 'files' => self::label($item),
                'members', 'components' => self::label($item) || self::record($item, self::DESCRIPTOR),
                'nodes' => self::record($item, self::DESCRIPTOR),
                'edges' => self::record($item, ['id', 'kind', 'source_id', 'target_id', 'edge_id', 'confidence', 'weight']),
                'items' => self::record($item, self::FIELDS),
                default => false,
            };
            if (!$valid) {
                return false;
            }
        }
        return true;
    }

    /** Validate each nested field against its own shape, without a generic recursive fallback. */
    private static function safeRow(mixed $row, string $section): bool
    {
        if ($section === 'evidence') {
            return self::citation($row);
        }
        if (!is_array($row)) {
            return in_array($section, ['neighbours', 'files', 'top', 'boundaries', 'members', 'via', 'components', 'tests', 'paths', 'items'], true)
                && self::label($row);
        }
        if (array_is_list($row)) {
            return false;
        }
        foreach ($row as $key => $value) {
            $valid = match ($key) {
                'component', 'node', 'target', 'from', 'to' => self::record($value, self::DESCRIPTOR),
                'components' => is_int($value) || self::collection($key, $value),
                'location' => self::citation($value),
                'factors' => $section === 'risk_ranking' && self::record($value, ['commit_weight', 'author_weight', 'static_proximity_weight']),
                'change_signals' => $section === 'risk_ranking' && self::record($value, ['commit_count', 'author_count', 'last_changed_at', 'reason']),
                'via_supertype' => $section === 'usages' && self::label($value),
                'source' => in_array($value, ['explicit', 'inferred'], true),
                'history_reasons', 'roles', 'via', 'members', 'boundaries', 'files', 'evidence',
                'items', 'nodes', 'edges' => self::collection($key, $value),
                default => in_array($key, self::FIELDS, true) && self::scalar($key, $value),
            };
            if (!$valid) {
                return false;
            }
        }
        return true;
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
