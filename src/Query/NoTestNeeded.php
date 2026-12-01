<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Classification\ToolConfigModuleRule;
use Knossos\Store\ChunkedInQuery;
use PDO;

/**
 * The files that need no test of their own, which {@see UntestedQueryService}
 * leaves out of scope with the test code:
 *
 * - a Rust crate root (or any Rust file) of only `mod` declarations and crate
 *   attributes: its nodes are modules and the package, and nothing in it has
 *   an edge out but `contains`, so there is no code in it to run;
 * - a test-runner config's support file: one a `vitest.config.*` or
 *   `jest.config.*` names (an alias target, a setup file, a
 *   `new URL("./x", import.meta.url)` path) and nothing outside that config
 *   and the file itself refers to. It is the suite's own double or hook. A
 *   file production code also imports is not only the suite's, and stays.
 *
 * The config's reference is whatever edge the scan gives it, today an
 * `imports`; the classification rules see one node at a time and cannot
 * tell what a config names, so the rule is read here, from the graph.
 *
 * {@see self::entryPoints()} names components rather than files: a Rust
 * binary's or build script's `fn main`, which Cargo runs and no test calls.
 */
final class NoTestNeeded
{
    /** A test runner's config by filename: `vitest.config.mjs`, `jest.config.ts`. */
    private const RUNNER_CONFIG = '/^(?:vitest|jest)\.config\.[a-z]+$/i';

    /** A Rust binary's root by path: `src/main.rs`, `src/bin/x.rs`, `src/bin/x/main.rs`. */
    private const RUST_BINARY_ROOT = '#(?:^|/)(?:src/main\.rs|src/bin/[^/]+\.rs|src/bin/[^/]+/main\.rs)$#';

    /** A crate root by path, `src/main.rs` or `src/lib.rs`: what is before `src/` is the package's directory. */
    private const RUST_CRATE_ROOT = '#^(.*?)src/(?:main|lib)\.rs$#';

    /**
     * Every node in a file that needs no test.
     *
     * @return array<string, true>
     */
    public static function of(PDO $pdo, string $projectId): array
    {
        $files = [...self::modDeclarationsOnly($pdo, $projectId), ...self::runnerSupport($pdo, $projectId)];
        $nodes = [];
        $sql = 'SELECT id FROM nodes WHERE project_id = ? AND file_id IN (%s)';
        foreach (ChunkedInQuery::rows($pdo, $sql, array_values(array_unique($files)), [$projectId], [], PDO::FETCH_COLUMN) as $id) {
            $nodes[(string) $id] = true;
        }

        return $nodes;
    }

    /**
     * The `fn main` of each Rust binary root and build script: a top-level
     * function of that name in a module the worker marked `executable`, in
     * a file at one of Cargo's default target paths. A build script is a
     * `build.rs` in a package's directory, the one holding a crate root's
     * `src/` (the manifest beside it is no scanned file); a module named
     * `src/build.rs` is not one. Cargo runs it, so it
     * needs no test of its own, though what it calls does: it is left out,
     * never walked from. A `[[bin]]` the manifest gives a custom `path` is one too: the
     * scan classified its file as named by the `Cargo.toml`. A `main`
     * anywhere else is an ordinary function.
     *
     * @return array<string, true>
     */
    public static function entryPoints(PDO $pdo, string $projectId): array
    {
        $statement = $pdo->prepare(
            "SELECT n.id, f.relative_path, EXISTS (SELECT 1 FROM classifications c WHERE c.project_id = n.project_id AND c.node_id = n.id AND c.role = 'application.entry_point' "
            . "AND (json_extract(c.attributes_json, '$.named_by') = 'Cargo.toml' OR json_extract(c.attributes_json, '$.named_by') LIKE '%/Cargo.toml')) FROM nodes n JOIN files f ON f.id = n.file_id JOIN edges e ON e.project_id = n.project_id AND e.target_id = n.id AND e.kind = 'contains' "
            . "JOIN nodes m ON m.id = e.source_id WHERE n.project_id = :project AND n.language = 'rust' AND n.kind = 'function' AND n.display_name = 'main' "
            . "AND m.kind = 'module' AND json_extract(m.attributes_json, '$.executable') = 1",
        );
        $statement->execute(['project' => $projectId]);
        $mains = $statement->fetchAll(PDO::FETCH_NUM);
        if ($mains === []) {
            return [];
        }
        $statement = $pdo->prepare("SELECT relative_path FROM files WHERE project_id = :project AND language = 'rust'");
        $statement->execute(['project' => $projectId]);
        $packages = [];
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $path) {
            if (preg_match(self::RUST_CRATE_ROOT, (string) $path, $match) === 1) {
                $packages[$match[1]] = true;
            }
        }
        $found = [];
        foreach ($mains as [$id, $path, $named]) {
            $path = (string) $path;
            if ((int) $named === 1) {
                $found[(string) $id] = true;
                continue;
            }
            $buildScript = basename($path) === 'build.rs' && isset($packages[substr($path, 0, -strlen('build.rs'))]);
            if ($buildScript || preg_match(self::RUST_BINARY_ROOT, $path) === 1) {
                $found[(string) $id] = true;
            }
        }

        return $found;
    }

    /**
     * The Rust files holding only modules and the package, with no edge out
     * of them but `contains`.
     *
     * @return list<string> file ids
     */
    private static function modDeclarationsOnly(PDO $pdo, string $projectId): array
    {
        $statement = $pdo->prepare(
            "SELECT f.id FROM files f WHERE f.project_id = :project AND f.language = 'rust' "
            . 'AND EXISTS (SELECT 1 FROM nodes n WHERE n.project_id = f.project_id AND n.file_id = f.id) '
            . "AND NOT EXISTS (SELECT 1 FROM nodes n WHERE n.project_id = f.project_id AND n.file_id = f.id AND n.kind NOT IN ('module', 'package')) "
            . "AND NOT EXISTS (SELECT 1 FROM nodes n JOIN edges e ON e.source_id = n.id AND e.project_id = n.project_id WHERE n.project_id = f.project_id AND n.file_id = f.id AND e.kind != 'contains')",
        );
        $statement->execute(['project' => $projectId]);

        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * The files a test-runner config refers to that nothing else outside
     * them refers to.
     *
     * @return list<string> file ids
     */
    private static function runnerSupport(PDO $pdo, string $projectId): array
    {
        $statement = $pdo->prepare(
            'SELECT DISTINCT s.id, sf.relative_path FROM classifications c JOIN nodes s ON s.id = c.node_id JOIN files sf ON sf.id = s.file_id WHERE c.project_id = :project AND c.role = :role',
        );
        $statement->execute(['project' => $projectId, 'role' => ToolConfigModuleRule::ROLE]);
        $configs = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$id, $path]) {
            if (self::isRunnerConfig((string) $path)) {
                $configs[] = (string) $id;
            }
        }
        // Sought by source: joined from the classifications, SQLite read the
        // project's whole edge index instead, 1.5 s on this repository.
        $sql = 'SELECT DISTINCT t.file_id FROM edges e INDEXED BY edges_project_source_idx JOIN nodes s ON s.id = e.source_id JOIN nodes t ON t.id = e.target_id '
            . "WHERE e.project_id = ? AND e.source_id IN (%s) AND e.kind != 'contains' AND t.file_id IS NOT NULL AND t.file_id != s.file_id";
        $candidates = [];
        foreach (ChunkedInQuery::rows($pdo, $sql, $configs, [$projectId], [], PDO::FETCH_COLUMN) as $file) {
            $candidates[(string) $file] = true;
        }
        if ($candidates === []) {
            return [];
        }
        // Any other referrer, a node in no file among them, keeps the file listed.
        $sql = 'SELECT t.file_id, sf.relative_path FROM nodes t JOIN edges e ON e.target_id = t.id AND e.project_id = t.project_id JOIN nodes s ON s.id = e.source_id '
            . "LEFT JOIN files sf ON sf.id = s.file_id WHERE t.project_id = ? AND t.file_id IN (%s) AND e.kind != 'contains' AND (s.file_id IS NULL OR s.file_id != t.file_id)";
        foreach (ChunkedInQuery::rows($pdo, $sql, array_keys($candidates), [$projectId], [], PDO::FETCH_NUM) as [$file, $path]) {
            if ($path === null || !self::isRunnerConfig((string) $path)) {
                unset($candidates[(string) $file]);
            }
        }

        return array_map('strval', array_keys($candidates));
    }

    /** Whether a path is a test runner's config file. */
    private static function isRunnerConfig(string $path): bool
    {
        return preg_match(self::RUNNER_CONFIG, basename($path)) === 1;
    }
}
