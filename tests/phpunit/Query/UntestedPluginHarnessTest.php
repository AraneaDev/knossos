<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\PluginHarness;
use Knossos\Query\TestReachSearch;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * A Claude Code plugin's tests import the engine's harness, never the hooks
 * module: `claude plugin test` loads the modules the plugin's
 * `hooks/hooks.json` names and runs their `register`, whose hooks the test
 * then drives. So a test under the plugin that imports the harness reaches
 * the `register` of each module the manifest names, and what it calls.
 */
final class UntestedPluginHarnessTest extends KnossosTestCase
{
    /**
     * Plugin `a` has a harness test; `b` has none of its own, only one at
     * the project root, outside its folder; `c`'s test imports the engine's
     * types and runs under vitest. `a`'s `spare.ts` declares a `register` the
     * manifest does not name.
     */
    private const FILES = [
        'package.json' => "{\"name\":\"fixture\",\"type\":\"module\"}\n",
        'tsconfig.json' => "{\"compilerOptions\":{\"strict\":true,\"lib\":[\"ES2022\"]},\"include\":[\"**/*.ts\"]}\n",
        'plugins/a/.claude-plugin/plugin.json' => "{\"name\":\"a\"}\n",
        'plugins/a/hooks/hooks.json' => "{\"hooks\":{},\"modules\":[\"./register.ts\"]}\n",
        'plugins/a/hooks/register.ts' => "import { helper } from './helper'\n"
            . "export function register(on: (name: string, hook: () => number) => void): void {\n  on('tool.call', () => helper())\n}\n",
        'plugins/a/hooks/helper.ts' => "export function helper(): number { return 1 }\n",
        'plugins/a/hooks/spare.ts' => "import { other } from './other'\nexport function register(): number { return other() }\n",
        'plugins/a/hooks/other.ts' => "export function other(): number { return 2 }\n",
        'plugins/a/hooks/register.test.ts' => "import { test } from 'claude-code/testing'\ntest('runs', async () => {})\n",
        'plugins/b/hooks/hooks.json' => "{\"modules\":[\"./register.ts\"]}\n",
        'plugins/b/hooks/register.ts' => "export function register(): number { return 3 }\n",
        'harness.test.ts' => "import { test } from 'claude-code/testing'\ntest('runs', async () => {})\n",
        'plugins/c/hooks/hooks.json' => "{\"modules\":[\"./register.ts\"]}\n",
        'plugins/c/hooks/register.ts' => "export function register(): number { return 4 }\n",
        'plugins/c/hooks/register.test.ts' => "import { test } from 'vitest'\nimport type { Register } from 'claude-code'\nconst seen: Register | null = null\ntest('runs', () => { void seen })\n",
    ];

    /**
     * `a`'s `register` and what its hooks call are reached; `spare.ts`'s
     * `register`, which the manifest does not name, stays listed with what
     * only it calls, and so do `b`'s and `c`'s, which no harness test under
     * their plugin loads.
     */
    #[Group('query')]
    public function testAHarnessTestReachesTheRegisterOfTheModulesItsPluginNames(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles(self::FILES);
        try {
            $names = $this->untestedNames($pdo, $projectId);
            foreach (['plugins/a/hooks/register.ts#register', 'plugins/a/hooks/helper.ts#helper'] as $tested) {
                self::assertNodeExists($pdo, $projectId, $tested);
                self::assertNotContains($tested, $names);
            }
            foreach (['plugins/a/hooks/spare.ts#register', 'plugins/a/hooks/other.ts#other', 'plugins/b/hooks/register.ts#register', 'plugins/c/hooks/register.ts#register'] as $untested) {
                self::assertContains($untested, $names);
            }
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * test_impact reads it backward: a change to what `a`'s hooks call has
     * `a`'s harness test, and one to `b`'s `register` none, the root's
     * harness test sitting outside `b`. A walk cut a level before the
     * harness test says a test may lie past its horizon.
     */
    #[Group('query')]
    public function testAChangeToWhatTheHooksCallHasTheHarnessTest(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles(self::FILES);
        try {
            self::assertSame(['plugins/a/hooks/register.test.ts'], self::testFiles($pdo, self::testsReaching($pdo, $projectId, 'plugins/a/hooks/helper.ts#helper')));
            self::assertSame([], self::testsReaching($pdo, $projectId, 'plugins/a/hooks/other.ts#other'));
            self::assertSame([], self::testsReaching($pdo, $projectId, 'plugins/b/hooks/register.ts#register'));
            self::assertSame([], self::testsReaching($pdo, $projectId, 'plugins/c/hooks/register.ts#register'));
            // Cut one level short of the test, the walk says a test may lie past it.
            $search = (new TestReachSearch($pdo))->search($projectId, [self::idOf($pdo, $projectId, 'plugins/a/hooks/helper.ts#helper')], 1, ['calls'], 1, PHP_INT_MAX);
            self::assertSame([], $search['tests']);
            self::assertTrue($search['depth_horizon']);

            $entry = self::idOf($pdo, $projectId, 'plugins/a/hooks/register.ts#register');
            $reach = new TestReachSearch($pdo);
            foreach ([2, 3] as $minimumRank) {
                self::assertFalse($reach->search($projectId, [$entry], 0, ['calls'], $minimumRank, PHP_INT_MAX)['depth_horizon']);
                self::assertSame([], $reach->search($projectId, [$entry], 1, ['calls'], $minimumRank, PHP_INT_MAX)['tests']);
            }
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testHarnessSupportDoesNotBorrowACompositionRootEdge(): void
    {
        [$pdo, $project, $root] = $this->scanFiles(self::FILES);
        try {
            $entry = self::idOf($pdo, $project, 'plugins/a/hooks/register.ts#register');
            $helper = self::idOf($pdo, $project, 'plugins/a/hooks/helper.ts#helper');
            $wire = self::idOf($pdo, $project, 'plugins/a/hooks/spare.ts#register');
            $test = (new PluginHarness($pdo))->of($project)[$entry][0];
            $add = $pdo->prepare("INSERT INTO edges (id, project_id, source_id, target_id, kind, file_id, start_line, origin, confidence, owner_key, last_scan_id) SELECT ?, project_id, id, ?, ?, file_id, 42, 'ast', 'certain', owner_key, last_scan_id FROM nodes WHERE id=?");
            $add->execute(['wire-helper', $helper, 'calls', $wire]);
            $add->execute(['test-wire', $wire, 'calls', $test]);
            foreach ($pdo->query("SELECT id FROM nodes WHERE origin != 'derived' ORDER BY id LIMIT 6")->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $add->execute(['construct-' . $id, $id, 'constructs', $wire]);
            }
            $search = (new TestReachSearch($pdo))->search($project, [$helper], 2, ['calls'], 1, PHP_INT_MAX);
            self::assertArrayNotHasKey($test, $search['wired']);
            self::assertSame('possible', $search['support'][$test]['path_confidence']);
            self::assertNull($search['support'][$test]['start_line']);
            self::assertArrayNotHasKey('target_id', $search['support'][$test]);
            self::assertArrayNotHasKey('edge_kind', $search['support'][$test]);

            // A stricter minimum leaves only the certain path through the composition root.
            foreach ([2, 3] as $minimumRank) {
                $strict = (new TestReachSearch($pdo))->search($project, [$helper], 2, ['calls'], $minimumRank, PHP_INT_MAX);
                self::assertSame('certain', $strict['support'][$test]['path_confidence']);
                self::assertTrue($strict['wired'][$test]);
                self::assertSame($wire, $strict['support'][$test]['target_id']);
            }
        } finally {
            $this->removeTempTree($root);
        }
    }

    private static function assertNodeExists(PDO $pdo, string $projectId, string $name): void
    {
        $statement = $pdo->prepare('SELECT COUNT(*) FROM nodes WHERE project_id = ? AND canonical_name = ?');
        $statement->execute([$projectId, $name]);
        self::assertGreaterThan(0, (int) $statement->fetchColumn(), $name);
    }

    /** @return list<string> */
    private function untestedNames(PDO $pdo, string $projectId): array
    {
        $result = ArchitectureQueryService::forDatabase($pdo)->services()->untestedQueries->untested($projectId, granularity: 'components', limit: 100);

        return array_column($result->data['components'], 'canonical_name');
    }

    /**
     * The test nodes reaching a component over every impact edge kind.
     *
     * @return list<string>
     */
    private static function testsReaching(PDO $pdo, string $projectId, string $component): array
    {
        return array_map('strval', array_keys((new TestReachSearch($pdo))->search($projectId, [self::idOf($pdo, $projectId, $component)], 6, ['calls', 'imports', 'references'], 1, PHP_INT_MAX)['tests']));
    }

    private static function idOf(PDO $pdo, string $projectId, string $component): string
    {
        $idOf = $pdo->prepare('SELECT id FROM nodes WHERE project_id = ? AND canonical_name = ?');
        $idOf->execute([$projectId, $component]);
        $id = $idOf->fetchColumn();
        self::assertIsString($id, $component);

        return $id;
    }

    /**
     * The files of some nodes, each once, sorted.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    private static function testFiles(PDO $pdo, array $ids): array
    {
        $statement = $pdo->prepare('SELECT f.relative_path FROM nodes n JOIN files f ON f.id = n.file_id WHERE n.id = ?');
        $paths = [];
        foreach ($ids as $id) {
            $statement->execute([$id]);
            $paths[] = (string) $statement->fetchColumn();
        }
        $paths = array_values(array_unique($paths));
        sort($paths);

        return $paths;
    }

    /**
     * @param array<string, string> $files
     * @return array{0: PDO, 1: string, 2: string}
     */
    private function scanFiles(array $files): array
    {
        $root = self::scratchPath('knossos-stale-plugin-harness');
        foreach ($files as $path => $contents) {
            @mkdir(dirname($root . '/' . $path), 0o777, true);
            file_put_contents($root . '/' . $path, $contents);
        }
        $pdo = $this->freshTestDatabase();
        try {
            $result = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);
        } catch (\Throwable $error) {
            $this->removeTempTree($root);
            throw $error;
        }

        return [$pdo, $result->projectId, $root];
    }
}
