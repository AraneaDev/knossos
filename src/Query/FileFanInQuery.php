<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Store\ChunkedInQuery;
use Knossos\Store\EdgeQueries;
use Knossos\Store\EnrichedFacts;
use Knossos\Store\SharedNodeKinds;

/**
 * How many other files depend on each file, over the impact edge kinds.
 *
 * Counts distinct dependent files, not edges: a file calling forty methods
 * of another is one dependent. Edges inside one file never count, so a
 * class calling its own helpers does not look like a hub. Nor do edges to or
 * from a node every file declares for itself ({@see SharedNodeKinds}): an
 * `external_*` node stands for a symbol declared outside the project
 * (`sprintf`, a vendor class), and an `endpoint` for a URL. Each is filed
 * under whichever file first named it, so counting it would make that file
 * look depended on by every other caller of the same built-in or URL. An
 * enricher's edge never counts either: fan-in is a metric of native code.
 *
 * Each row carries two boundary answers that are easy to confuse:
 * `boundaries` lists the boundaries the file's dependents sit in (where a
 * change reaches), and `boundary` is the file's own label (where the file
 * sits, labelled as {@see BoundaryLabels} labels components), null when none
 * of its components sits in a boundary.
 */
final readonly class FileFanInQuery extends AbstractArchitectureQueryService
{
    /**
     * Files with at least $threshold dependent files, most depended-on first.
     *
     * @return list<array{path: string, dependent_files: int, boundaries: list<string>, boundary: string|null}>
     */
    public function aboveThreshold(string $projectId, int $threshold, int $cap = 500): array
    {
        return array_values($this->labelled($projectId, $this->select($projectId, null, $threshold, $cap)));
    }

    /**
     * Fan-in for the given paths; a path nobody depends on reports zero.
     *
     * Every path is a bound SQLite variable alongside the edge kinds, so a list
     * beyond the build's variable limit (32766 by default) fails; callers pass
     * the handful of files an edit touched.
     *
     * @param list<string> $paths
     * @return array<string, array{path: string, dependent_files: int, boundaries: list<string>, boundary: string|null, top_dependents: list<string>}>
     */
    public function forPaths(string $projectId, array $paths, int $topDependents = 5): array
    {
        $found = $paths === [] ? [] : $this->select($projectId, $paths, 1, count($paths));
        foreach ($paths as $path) {
            $found[$path] ??= ['path' => $path, 'dependent_files' => 0, 'boundaries' => []];
        }
        $found = $this->labelled($projectId, $found);
        $result = [];
        foreach ($paths as $path) {
            $row = $found[$path];
            // None asked for: no read for each path.
            $row['top_dependents'] = $topDependents > 0 ? $this->dependents($projectId, $path, $topDependents) : [];
            $result[$path] = $row;
        }
        return $result;
    }

    /**
     * Those of `$paths` the graph holds, in the order given.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function held(string $projectId, array $paths): array
    {
        if ($paths === []) {
            return [];
        }
        // Chunked: a branch can touch more paths than one statement binds.
        $held = [];
        foreach (ChunkedInQuery::rows($this->pdo, 'SELECT relative_path FROM files WHERE project_id = ? AND relative_path IN (%s)', $paths, [$projectId], [], \PDO::FETCH_NUM) as [$path]) {
            $held[(string) $path] = true;
        }

        return array_values(array_filter($paths, static fn(string $path): bool => isset($held[$path])));
    }

    /**
     * The rows with each file's own boundary label added as `boundary`.
     *
     * @param array<string, array{path: string, dependent_files: int, boundaries: list<string>}> $rows
     * @return array<string, array{path: string, dependent_files: int, boundaries: list<string>, boundary: string|null}>
     */
    private function labelled(string $projectId, array $rows): array
    {
        $labels = $rows === [] ? [] : BoundaryLabels::load($this->pdo, $projectId)->forFiles($projectId, array_map('strval', array_keys($rows)));
        foreach ($rows as $path => $row) {
            $rows[$path] = $row + ['boundary' => $labels[$path] ?? null];
        }

        return $rows;
    }

    /**
     * One grouped pass: per target file, its distinct dependent-file count and
     * the boundaries those dependents belong to, optionally restricted to paths.
     *
     * @param list<string>|null $paths
     * @return array<string, array{path: string, dependent_files: int, boundaries: list<string>}>
     */
    private function select(string $projectId, ?array $paths, int $threshold, int $cap): array
    {
        $rows = $this->counts($projectId, $paths, $threshold, $cap);
        foreach ($this->dependentBoundaries($projectId, array_map('strval', array_keys($rows))) as $path => $names) {
            $rows[$path]['boundaries'] = $names;
        }
        return $rows;
    }

    /**
     * Count distinct dependents without reading boundary labels for risk ranking.
     * @param list<string> $paths
     * @return array<string,int>
     */
    public function countsForPaths(string $projectId, array $paths): array
    {
        $counts = array_fill_keys($paths, 0);
        if ($paths !== []) {
            foreach ($this->counts($projectId, $paths, 1, count($paths)) as $path => $row) {
                $counts[$path] = $row['dependent_files'];
            }
        }
        return $counts;
    }

    /**
     * One grouped query shared by labelled reports and counts alone.
     * @param list<string>|null $paths
     * @return array<string, array{path: string, dependent_files: int, boundaries: list<string>}>
     */
    private function counts(string $projectId, ?array $paths, int $threshold, int $cap): array
    {
        $kinds = implode(',', array_fill(0, count(self::IMPACT_EDGE_KINDS), '?'));
        // Every file reads the project's edges once, through the kind index.
        // A few files read their own: each file, its components, and the edges
        // into each, in that order (CROSS JOIN keeps it), the kinds checked on
        // the row. Left to the planner, a few files also read every edge of
        // the project first: half a second a file on 100,000 edges.
        $from = $paths === null
            ? 'FROM edges e JOIN nodes tn ON tn.id = e.target_id JOIN files tf ON tf.id = tn.file_id JOIN nodes sn ON sn.id = e.source_id'
            : 'FROM files tf CROSS JOIN nodes tn ON tn.file_id = tf.id CROSS JOIN edges e ON e.project_id = tf.project_id AND e.target_id = tn.id CROSS JOIN nodes sn ON sn.id = e.source_id';
        $kindFilter = $paths === null ? "e.kind IN ($kinds)" : EdgeQueries::kindFilteredIn('e.kind', self::IMPACT_EDGE_KINDS);
        $pathFilter = $paths === null ? '' : ' AND tf.relative_path IN (' . implode(',', array_fill(0, count($paths), '?')) . ')';
        // Ranked and cut first: the boundaries are then read for the files kept alone, not for every candidate.
        $sql = <<<SQL
            SELECT tf.relative_path AS path, COUNT(DISTINCT sn.file_id) AS dependent_files
              $from
             WHERE e.project_id = ? AND $kindFilter AND {$this->native('e')}
               AND sn.file_id IS NOT NULL AND sn.file_id <> tn.file_id
               AND {$this->owned('sn')}
               AND {$this->owned('tn')}
               $pathFilter
             GROUP BY tf.id
            HAVING COUNT(DISTINCT sn.file_id) >= ?
             ORDER BY dependent_files DESC, path ASC
             LIMIT ?
            SQL;
        $statement = $this->pdo->prepare($sql);
        $this->bindAll($statement, [$projectId, ...self::IMPACT_EDGE_KINDS, ...($paths ?? []), $threshold, $cap]);
        $statement->execute();
        $rows = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[(string) $row['path']] = ['path' => (string) $row['path'], 'dependent_files' => (int) $row['dependent_files'], 'boundaries' => []];
        }
        return $rows;
    }

    /**
     * For each of `$paths`, the boundaries its dependents sit in, each once and
     * by name: over the same impact edges {@see self::select()} counts, the
     * file's own components and external symbols left out.
     *
     * @param list<string> $paths
     * @return array<string, list<string>>
     */
    private function dependentBoundaries(string $projectId, array $paths): array
    {
        if ($paths === []) {
            return [];
        }
        // Read from the files out, in join order, as select() reads a few files.
        $kinds = EdgeQueries::kindFilteredIn('e2.kind', self::IMPACT_EDGE_KINDS);
        $sql = <<<SQL
            SELECT tf.relative_path, b.name
              FROM files tf
              CROSS JOIN nodes t2 ON t2.file_id = tf.id
              CROSS JOIN edges e2 ON e2.project_id = tf.project_id AND e2.target_id = t2.id
              CROSS JOIN nodes s2 ON s2.id = e2.source_id
              JOIN boundary_memberships bm ON bm.node_id = s2.id
              JOIN boundaries b ON b.id = bm.boundary_id
             WHERE tf.project_id = ? AND tf.relative_path IN (%s)
               AND s2.file_id <> tf.id AND {$this->owned('s2')}
               AND $kinds AND {$this->native('e2')} AND {$this->owned('t2')}
             GROUP BY tf.relative_path, b.name
             ORDER BY tf.relative_path, b.name
            SQL;
        $boundaries = [];
        foreach (ChunkedInQuery::rows($this->pdo, $sql, $paths, [$projectId], self::IMPACT_EDGE_KINDS, \PDO::FETCH_NUM) as [$path, $name]) {
            $boundaries[(string) $path][] = (string) $name;
        }

        return $boundaries;
    }

    /**
     * Every dependent file of each of `$paths`, by path, each list
     * alphabetical, over the impact edges {@see self::select()} counts: what
     * lets a caller count the files a set of paths reaches without counting
     * one twice. A path nothing depends on is left out.
     *
     * @param list<string> $paths
     * @return array<string, list<string>>
     */
    public function dependentsOf(string $projectId, array $paths): array
    {
        if ($paths === []) {
            return [];
        }
        $kinds = implode(',', array_fill(0, count(self::IMPACT_EDGE_KINDS), '?'));
        $sql = <<<SQL
            SELECT DISTINCT tf.relative_path, sf.relative_path
              FROM files tf
              JOIN nodes tn ON tn.file_id = tf.id
              JOIN edges e ON e.target_id = tn.id
              JOIN nodes sn ON sn.id = e.source_id
              JOIN files sf ON sf.id = sn.file_id
             WHERE tf.project_id = ? AND tf.relative_path IN (%s)
               AND e.project_id = tf.project_id AND sf.id <> tf.id AND e.kind IN ($kinds) AND {$this->native('e')}
               AND {$this->owned('sn')}
               AND {$this->owned('tn')}
             ORDER BY tf.relative_path, sf.relative_path
            SQL;
        $dependents = [];
        foreach (ChunkedInQuery::rows($this->pdo, $sql, $paths, [$projectId], self::IMPACT_EDGE_KINDS, \PDO::FETCH_NUM) as [$path, $dependent]) {
            $dependents[(string) $path][] = (string) $dependent;
        }

        return $dependents;
    }

    /**
     * Up to $limit dependent file paths of $path, alphabetical.
     *
     * @return list<string>
     */
    private function dependents(string $projectId, string $path, int $limit): array
    {
        // Read from the file out, as select() reads a few files.
        $kinds = EdgeQueries::kindFilteredIn('e.kind', self::IMPACT_EDGE_KINDS);
        $statement = $this->pdo->prepare(<<<SQL
            SELECT DISTINCT sf.relative_path
              FROM files tf
              CROSS JOIN nodes tn ON tn.file_id = tf.id
              CROSS JOIN edges e ON e.project_id = tf.project_id AND e.target_id = tn.id
              CROSS JOIN nodes sn ON sn.id = e.source_id
              JOIN files sf ON sf.id = sn.file_id
             WHERE tf.project_id = ? AND $kinds AND {$this->native('e')} AND tf.relative_path = ? AND sf.id <> tf.id
               AND {$this->owned('sn')}
               AND {$this->owned('tn')}
             ORDER BY sf.relative_path
             LIMIT ?
            SQL);
        $this->bindAll($statement, [$projectId, ...self::IMPACT_EDGE_KINDS, $path, $limit]);
        $statement->execute();
        return array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * The files that depend on each of `$paths` most, by path: at most
     * `$limit` each, most dependency edges first (ties by path), the file
     * itself left out. One windowed query for the whole list, so a page of
     * fan-in entries costs one pass over their edges.
     *
     * @param list<string> $paths
     * @return array<string, list<string>>
     */
    public function topDependents(string $projectId, array $paths, int $limit): array
    {
        if ($paths === [] || $limit < 1) {
            return [];
        }
        $kinds = implode(',', array_fill(0, count(self::IMPACT_EDGE_KINDS), '?'));
        $listed = implode(',', array_fill(0, count($paths), '?'));
        $statement = $this->pdo->prepare(<<<SQL
            SELECT target, source FROM (
                SELECT tf.relative_path AS target, sf.relative_path AS source,
                       ROW_NUMBER() OVER (PARTITION BY tf.id ORDER BY COUNT(*) DESC, sf.relative_path) AS nth
                  FROM edges e
                  JOIN nodes tn ON tn.id = e.target_id
                  JOIN files tf ON tf.id = tn.file_id
                  JOIN nodes sn ON sn.id = e.source_id
                  JOIN files sf ON sf.id = sn.file_id
                 WHERE e.project_id = ? AND e.kind IN ($kinds) AND {$this->native('e')} AND tf.project_id = ? AND tf.relative_path IN ($listed) AND sf.id <> tf.id
                   AND {$this->owned('sn')} AND {$this->owned('tn')}
                 GROUP BY tf.id, sf.id
            ) WHERE nth <= ? ORDER BY target, nth
            SQL);
        $this->bindAll($statement, [$projectId, ...self::IMPACT_EDGE_KINDS, $projectId, ...$paths, $limit]);
        $statement->execute();
        $top = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $top[(string) $row['target']][] = (string) $row['source'];
        }
        return $top;
    }

    /** The condition that an edge is native: fan-in is a metric, and an enricher's edge never counts; see {@see EnrichedFacts}. */
    private function native(string $alias): string
    {
        return EnrichedFacts::excludeSql($alias);
    }

    /** The condition that a node's file stands for its owner; see {@see SharedNodeKinds}. */
    private function owned(string $alias): string
    {
        return SharedNodeKinds::ownedByFileSql($alias . '.kind');
    }

    /**
     * Bind positional parameters keeping integers as integers. PDO's execute()
     * sends every value as text, and SQLite orders an integer below any text,
     * so a bare `COUNT(...) >= '1'` would never hold.
     *
     * @param list<int|string> $values
     */
    private function bindAll(\PDOStatement $statement, array $values): void
    {
        foreach ($values as $index => $value) {
            $statement->bindValue($index + 1, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
    }
}
