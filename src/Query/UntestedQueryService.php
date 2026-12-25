<?php

declare(strict_types=1);

namespace Knossos\Query;

use InvalidArgumentException;
use Knossos\Classification\ToolConfigModuleRule;
use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use Knossos\Store\ChunkedInQuery;
use PDO;

/**
 * The files and components no test reaches through the graph: a quick list
 * of where a change would go out with nothing checking it.
 *
 * One forward walk from every test component along the impact edge kinds, as
 * far as the edges go, marks what the tests reach; what is left unmarked is
 * untested. The walk mirrors the stand-ins {@see TestReachSearch} reads
 * in the other direction: a method whose supertype method a test reaches may
 * be the one that runs, constructing a class runs its constructor, a
 * method called by code outside the graph is reached with its
 * {@see UnseenDispatch stand-in} (a reached type's impl of a trait outside
 * the project, the code building an object literal handed out as a declared
 * type, an anonymous PHP class's vendor overrides, a reached PHP type's
 * {@see MagicMethods magic methods}, which PHP runs unnamed). The
 * `register` of a Claude Code plugin's hooks module is reached from the
 * tests that load it through the engine's harness ({@see PluginHarness}). A
 * {@see CompositionRoots composition root} is reached but never walked out of:
 * a test that builds the application would otherwise reach every service
 * without using one.
 *
 * A type is reached when a test reaches one of its members. A declaration
 * without a body (an interface's or abstract method, anything a `.d.ts` or
 * an ambient block declares) is never listed: there is nothing in it to run.
 * Neither is a Rust binary's `fn main` ({@see NoTestNeeded::entryPoints()}),
 * which Cargo runs.
 *
 * Static, like every other answer here: a test that reaches code through a
 * framework, a callback or an untyped receiver is not seen, so "untested"
 * means "no test reaches it in the graph". A walk cut short by its bounds
 * says so, since everything past the cut would read as untested.
 */
final readonly class UntestedQueryService extends AbstractArchitectureQueryService
{
    /** The component kinds listed: the ones a test calls or builds. */
    private const LISTED_KINDS = ['class', 'interface', 'trait', 'enum', 'function', 'method'];

    /** The most nodes the walk visits by default. */
    public const MAX_NODES = 200_000;

    /** Frontier ids per query, well under SQLite's variable limit with the edge kinds added. */
    private const CHUNK = 500;

    /** Rounds of supertype and constructor stand-ins the walk resumes after. */
    private const MAX_ROUNDS = 8;

    /**
     * Files (or components) no test reaches, largest first (or by name).
     *
     * @param 'files'|'components' $granularity
     */
    public function untested(
        string $projectId,
        string $granularity = 'files',
        ?string $pathPrefix = null,
        int $limit = 50,
        int $offset = 0,
        int $maxNodes = self::MAX_NODES,
        int $timeoutMs = 5000,
    ): ResultEnvelope {
        self::assertLimit($limit);
        if (!in_array($granularity, ['files', 'components'], true)) {
            throw new InvalidArgumentException('granularity must be files or components.');
        }
        if ($offset < 0 || $offset > 100_000) {
            throw new InvalidArgumentException('Offset must be between 0 and 100000.');
        }
        if ($maxNodes < 1 || $maxNodes > self::MAX_NODES) {
            throw new InvalidArgumentException(sprintf('max_nodes must be between 1 and %d.', self::MAX_NODES));
        }
        if ($timeoutMs < 1 || $timeoutMs > 60_000) {
            throw new InvalidArgumentException('timeout_ms must be between 1 and 60000.');
        }
        $project = $this->project($projectId);
        $deadline = $this->deadline($timeoutMs);
        $walk = $this->reached($projectId, $maxNodes, $deadline);
        // Written the way the scan stores paths: `./src` is `src`.
        $prefix = $pathPrefix === null ? '' : (string) preg_replace('#^(?:\./)+#', '', $pathPrefix);
        $prefix = $prefix === '' ? null : $prefix;
        [$entries, $scope] = $granularity === 'files'
            ? $this->untestedFiles($projectId, $walk['reached'], $walk['left_out'], $prefix)
            : $this->untestedComponents($projectId, $walk['reached'], $walk['left_out'], $prefix);
        $total = count($entries);
        $page = array_slice($entries, $offset, $limit);
        $reasons = $walk['truncation_reasons'];
        $noun = $granularity === 'files' ? 'source files' : 'components';
        $summary = sprintf('%d of %d %s%s have no test reaching them in the graph.', $total, $scope, $noun, $prefix === null ? '' : ' under ' . $prefix);
        if ($total > count($page)) {
            $summary .= sprintf(' This page lists %d of them.', count($page));
        }
        if ($reasons !== []) {
            $summary = sprintf('The walk from the tests was truncated (%s). %d of %d %s remain unreached so far.', implode(', ', $reasons), $total, $scope, $noun);
        }

        return ResultFactory::analysis(
            $projectId,
            $project['active_scan_id'],
            $summary,
            [
                $granularity => $page,
                'total' => $total,
                'scope' => $scope,
                'returned' => count($page),
                'limit' => $limit,
                'offset' => $offset,
                'bounds' => ['visited' => count($walk['reached']), 'max_nodes' => $maxNodes, 'truncation_reasons' => $reasons],
            ],
            evidence: [],
            warnings: [
                'A program a test runs as a process is reached only when the test names its file or, in Rust, the binary through env!("CARGO_BIN_EXE_<name>"); one whose path comes from an environment variable or a script cannot be seen, so its entry point and what only it calls are listed here although the tests run them.',
            ],
            truncated: $reasons !== [] || $offset + count($page) < $total,
            answer: QueryCoverage::search($reasons, $walk['reached'] !== []),
            presentation: QueryCoverage::lists([$granularity => $page], [$granularity => $total]),
            ranked: [$granularity => $offset === 0 ? $entries : array_slice($entries, $offset)],
            bounds: ['max_nodes' => $maxNodes, 'timeout_ms' => $timeoutMs, 'offset' => $offset, 'limit' => $limit],
        );
    }

    /**
     * Every node a test reaches, the test nodes themselves among them.
     *
     * @return array{reached: array<string, true>, tests: array<string, true>, left_out: array<string, true>, truncation_reasons: list<string>}
     *         left_out: the test code, tool configs and {@see NoTestNeeded files needing no test}, which are never listed
     */
    private function reached(string $projectId, int $maxNodes, int $deadline): array
    {
        $statement = $this->pdo->prepare('SELECT DISTINCT node_id, role FROM classifications WHERE project_id = :project AND role IN (:test, :config)');
        $statement->execute(['project' => $projectId, 'test' => ReportableComponent::TEST_ROLE, 'config' => ToolConfigModuleRule::ROLE]);
        $tests = [];
        $configs = [];
        foreach ($statement->fetchAll() as $row) {
            if ($row['role'] === ReportableComponent::TEST_ROLE) {
                $tests[(string) $row['node_id']] = true;
            } else {
                $configs[(string) $row['node_id']] = true;
            }
        }
        $reached = [];
        $frontier = [];
        $reason = null;
        foreach (array_keys($tests) as $id) {
            if (count($reached) >= $maxNodes) {
                $reason = 'visit_limit';
                break;
            }
            $reached[(string) $id] = true;
            $frontier[] = (string) $id;
        }
        // A plugin's hooks entry that the engine's harness runs for a test is reached as a call from it would be.
        foreach (array_keys((new PluginHarness($this->pdo))->of($projectId)) as $entry) {
            if ($reason !== null || isset($reached[$entry])) {
                continue;
            }
            if (count($reached) >= $maxNodes) {
                $reason = 'visit_limit';
                break;
            }
            $reached[$entry] = true;
            $frontier[] = $entry;
        }
        // Read once: the unseen dispatch does not change between rounds.
        $hidden = (new UnseenDispatch($this->pdo))->of($projectId);
        for ($round = 0; $reason === null && $frontier !== [] && $round < self::MAX_ROUNDS; ++$round) {
            $reason = $this->walk($projectId, $frontier, $reached, $tests, $maxNodes, $deadline);
            $frontier = $reason === null ? $this->standIns($projectId, $reached, $hidden) : [];
            foreach ($frontier as $id) {
                if (count($reached) >= $maxNodes) {
                    $reason = 'visit_limit';
                    break;
                }
                $reached[$id] = true;
            }
        }

        // A tool's config is left out with the tests: its tool runs it, no test would.
        // So is a file that needs no test of its own.
        $leftOut = $tests + $configs + NoTestNeeded::of($this->pdo, $projectId);

        return ['reached' => $reached, 'tests' => $tests, 'left_out' => $leftOut, 'truncation_reasons' => $reason === null ? [] : [$reason]];
    }

    /**
     * Walk forward from `$frontier` along the impact edge kinds until nothing
     * new is met, marking what is met in `$reached`; the bound that cut the
     * walk, or null.
     *
     * @param list<string> $frontier
     * @param array<string, true> $reached
     * @param array<string, true> $tests the test nodes, never taken as wiring
     */
    private function walk(string $projectId, array $frontier, array &$reached, array $tests, int $maxNodes, int $deadline): ?string
    {
        $kinds = self::IMPACT_EDGE_KINDS;
        $placeholders = implode(', ', array_fill(0, count($kinds), '?'));
        // Sought by source: asked for distinct targets, SQLite read the
        // project's whole target index in order instead, 200 ms a chunk on
        // 100,000 edges and past the time limit on this repository.
        $sql = "SELECT DISTINCT target_id FROM edges INDEXED BY edges_project_source_idx WHERE project_id = ? AND kind IN ({$placeholders}) AND source_id IN (%s)";
        while ($frontier !== []) {
            if ($this->now() > $deadline) {
                return 'time_limit';
            }
            sort($frontier, SORT_STRING);
            // Wiring is reached, never walked out of.
            // A test's edges are the union of its bodies, never wiring.
            $roots = array_diff_key(CompositionRoots::of($this->pdo, $projectId, $frontier), $tests);
            $walked = array_values(array_filter($frontier, static fn(string $id): bool => !isset($roots[$id])));
            $next = [];
            foreach (array_chunk($walked, self::CHUNK) as $chunk) {
                foreach (ChunkedInQuery::rows($this->pdo, $sql, $chunk, [$projectId, ...$kinds], [], PDO::FETCH_COLUMN) as $target) {
                    $target = (string) $target;
                    if (isset($reached[$target])) {
                        continue;
                    }
                    if (count($reached) >= $maxNodes) {
                        return 'visit_limit';
                    }
                    $reached[$target] = true;
                    $next[] = $target;
                }
            }
            $frontier = $next;
        }

        return null;
    }

    /**
     * The methods not reached yet that a reached node stands in for: an
     * override or implementation of a reached supertype method, a
     * constructor of a reached class, and a method code outside the graph
     * calls whose {@see UnseenDispatch} stand-in is reached.
     *
     * @param array<string, true> $reached
     * @param array<string, list<string>> $hidden {@see UnseenDispatch}
     * @return list<string>
     */
    private function standIns(string $projectId, array $reached, array $hidden): array
    {
        $statement = $this->pdo->prepare("SELECT id FROM nodes WHERE project_id = :project AND kind = 'method'");
        $statement->execute(['project' => $projectId]);
        $methods = array_values(array_filter(
            array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)),
            static fn(string $id): bool => !isset($reached[$id]),
        ));
        $found = [];
        $sources = [
            SupertypeMethods::of($this->pdo, $projectId, $methods),
            ConstructedClasses::of($this->pdo, $projectId, $methods),
            array_intersect_key($hidden, array_flip($methods)),
        ];
        foreach ($sources as $standIns) {
            foreach ($standIns as $method => $stand) {
                foreach ($stand as $id) {
                    if (isset($reached[$id])) {
                        $found[(string) $method] = true;
                        break;
                    }
                }
            }
        }
        $found = array_keys($found);
        sort($found, SORT_STRING);

        return array_map('strval', $found);
    }

    /**
     * The source files none of whose components a test reaches, largest
     * first, and how many source files were in scope. A file holding test
     * code or a tool's config is not a source file here, and neither is a
     * file declaring only {@see ReportableComponent::isTypeDeclaration() type
     * declarations} (a `.d.ts`, `.d.mts` or `.pyi`), which holds no code to run, nor a file
     * {@see NoTestNeeded needing no test}.
     *
     * @param array<string, true> $reached
     * @param array<string, true> $leftOut
     * @return array{0: list<array{path: string, language: string, line_count: int, components: int}>, 1: int}
     */
    private function untestedFiles(string $projectId, array $reached, array $leftOut, ?string $prefix): array
    {
        $statement = $this->pdo->prepare(
            'SELECT f.relative_path, f.language, f.line_count, n.id, ' . ReportableComponent::typeDeclarationSql('n') . ' AS declaration '
            . 'FROM files f LEFT JOIN nodes n ON n.file_id = f.id AND n.project_id = f.project_id WHERE f.project_id = :project',
        );
        $statement->execute(['project' => $projectId]);
        $files = [];
        foreach ($statement->fetchAll() as $row) {
            $path = (string) $row['relative_path'];
            if ($prefix !== null && !str_starts_with($path, $prefix)) {
                continue;
            }
            $file = $files[$path] ?? ['path' => $path, 'language' => (string) $row['language'], 'line_count' => (int) $row['line_count'], 'components' => 0, 'reached' => false, 'test' => false, 'declaration' => null];
            if ($row['id'] !== null) {
                $id = (string) $row['id'];
                ++$file['components'];
                $file['reached'] = $file['reached'] || isset($reached[$id]);
                $file['test'] = $file['test'] || isset($leftOut[$id]);
                $file['declaration'] = ($file['declaration'] ?? true) && (int) $row['declaration'] === 1;
            }
            $files[$path] = $file;
        }
        // A declaration file the scan took no node from is known by its name.
        $source = array_filter($files, static fn(array $file): bool => !$file['test'] && !($file['declaration'] ?? self::isDeclarationPath($file['path'])));
        $untested = array_values(array_map(
            static fn(array $file): array => ['path' => $file['path'], 'language' => $file['language'], 'line_count' => $file['line_count'], 'components' => $file['components']],
            array_filter($source, static fn(array $file): bool => !$file['reached']),
        ));
        usort($untested, static fn(array $a, array $b): int => [$b['line_count'], $a['path']] <=> [$a['line_count'], $b['path']]);

        return [$untested, count($source)];
    }

    /** Whether a path names a type-declaration file: `.d.ts`, `.d.mts`, `.d.cts` or a Python stub. */
    private static function isDeclarationPath(string $path): bool
    {
        foreach (['.d.ts', '.d.mts', '.d.cts', '.pyi'] as $suffix) {
            if (str_ends_with($path, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The components no test reaches, by file then line, and how many were
     * in scope: declared in a scanned file, of a listed kind, neither test
     * code nor a tool's config, nor a {@see self::bodiless() bodiless
     * declaration} or a Rust {@see NoTestNeeded::entryPoints() entry point}.
     * Each says whether it has no inbound edge at
     * all; whether that makes it dead is the dead-code report's call, which
     * knows the entry points and the framework conventions.
     *
     * @param array<string, true> $reached
     * @param array<string, true> $leftOut
     * @return array{0: list<array{canonical_name: string, kind: string, path: string, line: ?int, no_inbound_edge: bool}>, 1: int}
     */
    private function untestedComponents(string $projectId, array $reached, array $leftOut, ?string $prefix): array
    {
        $kinds = "'" . implode("', '", self::LISTED_KINDS) . "'";
        $statement = $this->pdo->prepare(
            "SELECT n.id, n.canonical_name, n.kind, n.start_line, f.relative_path, EXISTS (SELECT 1 FROM edges e WHERE e.project_id = n.project_id AND e.target_id = n.id AND e.kind != 'contains') AS referenced "
            . "FROM nodes n JOIN files f ON f.id = n.file_id WHERE n.project_id = :project AND n.kind IN ({$kinds}) AND n.origin = 'ast' ORDER BY f.relative_path, n.start_line, n.canonical_name",
        );
        $statement->execute(['project' => $projectId]);
        $rows = $statement->fetchAll();
        $reached += $this->typesOfMembers($projectId, $reached);
        $leftOut += $this->bodiless($projectId) + NoTestNeeded::entryPoints($this->pdo, $projectId);
        $scope = 0;
        $untested = [];
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            $path = (string) $row['relative_path'];
            if (isset($leftOut[$id]) || ($prefix !== null && !str_starts_with($path, $prefix))) {
                continue;
            }
            ++$scope;
            if (isset($reached[$id])) {
                continue;
            }
            $untested[] = [
                'canonical_name' => (string) $row['canonical_name'],
                'kind' => (string) $row['kind'],
                'path' => $path,
                'line' => $row['start_line'] === null ? null : (int) $row['start_line'],
                'no_inbound_edge' => (int) $row['referenced'] === 0,
            ];
        }

        return [$untested, $scope];
    }

    /**
     * The types holding a reached member: a static call reaches the method
     * and constructs nothing, and a service only a composition root builds
     * is reached through the methods tests call on it. A member is what the
     * type `contains`, or names it as its parent (an imported bundle's
     * nodes may). Only a type is credited: an object literal's holder or an
     * enclosing function is not reached through what it holds.
     *
     * @param array<string, true> $reached
     * @return array<string, true>
     */
    private function typesOfMembers(string $projectId, array $reached): array
    {
        $kinds = "('class', 'interface', 'trait', 'enum')";
        $members = $this->pdo->prepare(
            "SELECT n.id, n.parent_id FROM nodes n JOIN nodes t ON t.id = n.parent_id WHERE n.project_id = ? AND t.kind IN {$kinds} UNION "
            . "SELECT e.target_id, e.source_id FROM edges e JOIN nodes t ON t.id = e.source_id WHERE e.project_id = ? AND e.kind = 'contains' AND t.kind IN {$kinds}",
        );
        $members->execute([$projectId, $projectId]);
        $types = [];
        foreach ($members->fetchAll(PDO::FETCH_NUM) as [$member, $type]) {
            if (isset($reached[(string) $member])) {
                $types[(string) $type] = true;
            }
        }

        return $types;
    }

    /**
     * The declarations without a body: an interface's methods, one marked
     * abstract, and whatever a TypeScript declaration file or `declare
     * module` / `declare global` block declares, which describes code that
     * lives elsewhere ({@see ReportableComponent::isTypeDeclaration()}).
     * Nothing in them runs, so no test could reach them; they stay in the
     * graph for usages, impact and dead code.
     *
     * @return array<string, true>
     */
    private function bodiless(string $projectId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT m.id FROM nodes m WHERE m.project_id = :project AND ((m.kind = 'method' AND (json_extract(m.attributes_json, '$.abstract') = 1 "
            . "OR EXISTS (SELECT 1 FROM edges e JOIN nodes i ON i.id = e.source_id WHERE e.project_id = m.project_id AND e.target_id = m.id AND e.kind = 'contains' AND i.kind = 'interface'))) "
            . 'OR ' . ReportableComponent::typeDeclarationSql('m') . ')',
        );
        $statement->execute(['project' => $projectId]);

        return array_fill_keys(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)), true);
    }
}
