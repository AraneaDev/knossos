<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Classification\PluginHooksEntryRule;
use Knossos\Scanner\Protocol\ConfidenceRank;
use Knossos\Scanner\Protocol\ErasedTypeEdge;
use Knossos\Store\ChunkedInQuery;
use PDO;

/**
 * The `register` of each hooks module a Claude Code plugin's manifest names
 * ({@see PluginHooksEntryRule}), with the tests that run it through the
 * engine's harness.
 *
 * A plugin's test imports `claude-code/testing`, never the module:
 * `claude plugin test` loads the plugin from its folder, runs each named
 * module's `register`, and the test drives the hooks it registered. So a test
 * module under the plugin's folder that imports the harness reaches the
 * `register` as directly as a call would. The graph records the package an
 * import names, not its subpath, so the harness reads as a run-time import
 * of `claude-code`: only the engine provides that package, so a test that
 * imports it at run time runs under the engine, and a type-only import
 * ({@see ErasedTypeEdge}) is erased before anything runs. A test outside the
 * plugin's folder, or a plugin whose manifest names no module, reaches nothing
 * this way.
 *
 * {@see UntestedQueryService} reads it forward from the tests,
 * {@see TestReachSearch} backward from a change, as each reads
 * {@see UnseenDispatch}. Each plugin's tests are read once for an instance.
 */
final class PluginHarness
{
    /** The engine's package, whose `testing` subpath is the harness. */
    private const PACKAGE = 'claude-code';

    /** Ids per seeded read, well under SQLite's 999-variable floor. */
    private const CHUNK = 500;

    /** @var array<string, array<string, array{string, string}>> project id => test module id => [path, name], for the tests importing the engine */
    private array $harnessTests = [];

    public function __construct(private readonly PDO $pdo) {}

    /**
     * The declaration path and display name of a returned harness test.
     * @return array{string, string}
     */
    public function details(string $projectId, string $test): array
    {
        return $this->harnessTests[$projectId][$test];
    }

    /**
     * Every hooks entry of the project that a harness test loads: for the
     * walk over the whole project.
     *
     * @return array<string, list<string>> entry id => the test module ids loading it
     */
    public function of(string $projectId): array
    {
        $statement = $this->pdo->prepare('SELECT node_id, attributes_json FROM classifications WHERE project_id = ? AND role = ?');
        $statement->execute([$projectId, PluginHooksEntryRule::ROLE]);

        return $this->loaded($projectId, $statement->fetchAll(PDO::FETCH_NUM));
    }

    /**
     * The same for the hooks entries among `$ids` only: for a walk that meets
     * a few nodes, which must not read the whole project for them. A harness
     * load is only possible, so stricter walks can skip the lookup entirely.
     *
     * @param list<string> $ids
     * @return array<string, list<string>> entry id => the test module ids loading it
     */
    public function ofEntries(string $projectId, array $ids, ?RequestBudget $budget = null, int $minimumRank = 1): array
    {
        if ($minimumRank > ConfidenceRank::NAMES['possible']) {
            return [];
        }

        $rows = ChunkedInQuery::rows(
            $this->pdo,
            'SELECT node_id, attributes_json FROM classifications INDEXED BY classifications_project_node_idx WHERE project_id = ? AND role = ? AND node_id IN (%s)',
            array_values(array_unique($ids)),
            [$projectId, PluginHooksEntryRule::ROLE],
            mode: PDO::FETCH_NUM,
            size: self::CHUNK,
            stopReason: $budget?->checkpoint(),
        );

        return $this->loaded($projectId, $rows, $budget);
    }

    /**
     * The entries among the classification rows that a harness test under
     * their plugin's folder loads.
     *
     * @param iterable<mixed> $rows [entry id, attributes json]
     * @return array<string, list<string>>
     */
    private function loaded(string $projectId, iterable $rows, ?RequestBudget $budget = null): array
    {
        $entries = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $attributes = json_decode((string) ($row[1] ?? ''), true);
            $root = is_array($attributes) ? ($attributes['plugin_root'] ?? null) : null;
            if (!is_string($root)) {
                continue;
            }
            $prefix = $root === '' ? '' : $root . '/';
            $tests = [];
            if ($budget !== null && $budget->stopReason() !== null) {
                break;
            }
            if (!isset($this->harnessTests[$projectId])) {
                $read = $this->readHarnessTests($projectId, $budget);
                if ($budget !== null && $budget->stopReason() !== null) {
                    break;
                }
                $this->harnessTests[$projectId] = $read;
            }
            foreach ($this->harnessTests[$projectId] as $test => [$path]) {
                if (str_starts_with($path, $prefix)) {
                    $tests[] = $test;
                }
            }
            if ($tests !== []) {
                $entries[(string) $row[0]] = $tests;
            }
        }
        ksort($entries, SORT_STRING);

        return $entries;
    }

    /**
     * The test modules that import the engine's package at run time, with
     * their paths, sorted by id. Sought from the package's one node.
     *
     * @return array<string, array{string, string}>
     */
    private function readHarnessTests(string $projectId, ?RequestBudget $budget): array
    {
        // The package's node first, then its importers by target: joined in one
        // statement, SQLite read every edge of the project by its target index.
        $package = $this->pdo->prepare("SELECT id FROM nodes INDEXED BY nodes_project_canonical_idx WHERE project_id = ? AND canonical_name = ? AND kind = 'package' ORDER BY id");
        $package->execute([$projectId, self::PACKAGE]);
        $importers = $this->pdo->prepare(
            'SELECT e.source_id, e.kind, e.attributes_json, f.relative_path, s.display_name FROM edges e INDEXED BY edges_project_target_idx '
            . 'JOIN nodes s ON s.id = e.source_id JOIN files f ON f.id = s.file_id '
            . 'WHERE e.project_id = ? AND e.target_id = ? AND e.kind = ? '
            . 'AND EXISTS (SELECT 1 FROM classifications c WHERE c.project_id = e.project_id AND c.node_id = e.source_id AND c.role = ?) '
            . 'ORDER BY e.source_id',
        );
        $tests = [];
        foreach ($package->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if ($budget !== null && $budget->stopReason() !== null) {
                break;
            }
            $importers->execute([$projectId, (string) $id, 'imports', ReportableComponent::TEST_ROLE]);
            foreach ($importers->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!ErasedTypeEdge::matches($row)) {
                    $tests[(string) $row['source_id']] = [(string) $row['relative_path'], (string) $row['display_name']];
                }
            }
        }
        ksort($tests, SORT_STRING);

        return $tests;
    }
}
