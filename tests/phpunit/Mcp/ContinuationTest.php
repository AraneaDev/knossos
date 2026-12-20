<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Mcp;

use Knossos\Mcp\JsonRpc;
use Knossos\Mcp\McpServerAssembly;
use Knossos\Mcp\ToolService;
use Knossos\Result\Answer;
use Knossos\Result\PageScope;
use Knossos\Roots\AllowedRoots;
use Knossos\Roots\RootException;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

#[Group('mcp')]
final class ContinuationTest extends KnossosTestCase
{
    private string $dir;
    private string $root;
    private string $db;
    private PDO $pdo;
    private string $id;
    private ToolService $tools;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = self::scratchPath('knossos-stale-pages');
        $this->root = $this->dir . '/app';
        mkdir($this->root . '/tests', 0700, true);
        file_put_contents($this->root . '/Demo.php', '<?php class Demo {public function go(): void {}}');
        for ($i = 0; $i < 65; ++$i) {
            file_put_contents($this->root . "/tests/Demo{$i}Test.php", "<?php class Demo{$i}Test {public function testPrice(Demo \$d): void {\$d->go();}}");
        }
        $this->db = $this->dir . '/graph.sqlite';
        $this->pdo = (new RuntimeFactory(self::repositoryRoot()))->database($this->db);
        $this->id = (new ProjectScanService($this->pdo, self::repositoryRoot(), [$this->root]))->scan($this->root)->projectId;
        (new ProjectScanService($this->pdo, self::repositoryRoot(), [$this->root]))->scan($this->root, new \Knossos\Scan\ScanOptions(snapshotRetention: 2));
        $this->tools = $this->server($this->root);
    }

    protected function tearDown(): void
    {
        $this->removeTempTree($this->dir);
        parent::tearDown();
    }

    private function server(string $root): ToolService
    {
        return (new McpServerAssembly($this->pdo, self::repositoryRoot(), $this->db, new AllowedRoots([$root])))->tools;
    }

    /** @return array<string, mixed> */
    private function query(int $limit, string $profile = 'standard'): array
    {
        return $this->tools->call('test_impact', ['project_id' => $this->id, 'files' => ['Demo.php'], 'limit' => $limit, 'response_profile' => $profile, 'refresh_if_stale' => false])->jsonSerialize();
    }

    /** @param array<string, mixed> $result */
    private function cursor(array $result, string $section = 'test_files'): string
    {
        foreach ($result['actions'] as $action) {
            if (($action['section'] ?? '') === $section && ($action['tool'] ?? '') === 'continue_result') {
                return $action['args']['cursor'];
            }
        }
        self::fail("Missing page for $section");
    }

    public function testPageUnionMatchesRankedRows(): void
    {
        $reference = $this->query(100, 'full');
        $expected = $reference['data']['test_files'];
        self::assertCount(65, $expected);
        $queries = [$this->query(5), $this->query(100)];
        // Destroy the traversable graph but leave snapshot and file metadata intact.
        $this->pdo->exec('DELETE FROM edges');
        foreach ($queries as $page) {
            $found = $page['data']['test_files'];
            self::assertLessThan(65, count($found));
            while (count($found) < 65) {
                $cursor = $this->cursor($page);
                [$status, $out, $error] = $this->runFixtureCommandOutput([PHP_BINARY, self::repositoryRoot() . '/bin/knossos', 'continue-result', $this->root, $cursor, '--db=' . $this->db, '--json', '--max-bytes=2000']);
                self::assertSame(0, $status, $error);
                $page = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
                $replay = $this->tools->call('continue_result', ['max_bytes' => 2000, 'project_id' => $this->id, 'cursor' => $cursor]);
                self::assertSame($page['data'], $replay->data);
                self::assertSame($page['actions'], $replay->nextSteps);
                self::assertSame($reference['answer'], $page['answer']);
                self::assertSame($reference['snapshot_id'], $page['snapshot_id']);
                self::assertNotEmpty($page['data']['rows']);
                self::assertSame(strlen(json_encode($replay, JsonRpc::WIRE_FLAGS)), $replay->meta['result_bytes']);
                self::assertLessThanOrEqual(2000, $replay->meta['result_bytes']);
                array_push($found, ...$page['data']['rows']);
            }
            self::assertSame($expected, $found);
            self::assertNotContains('continue_result', array_column($page['actions'], 'tool'));
        }
    }

    public function testFileContextRetainsTheNestedTestRanking(): void
    {
        $full = $this->query(100, 'full');
        $expected = array_map(static fn(array $test): array => ['path' => $test['path'], 'distance' => $test['distance']], $full['data']['test_files']);
        $context = $this->tools->call('file_context', ['project_id' => $this->id, 'path' => 'Demo.php', 'response_profile' => 'full'])->jsonSerialize();
        $cursor = $this->cursor($context, 'file.tests.items');
        $page = $this->tools->call('continue_result', ['project_id' => $this->id, 'cursor' => $cursor, 'response_profile' => 'full']);
        self::assertSame($context['data']['sections']['tests'], $page->data['section_answer']);
        self::assertSame($expected, [...$context['data']['file']['tests']['items'], ...$page->data['rows']]);
    }

    public function testZeroProgressLeavesTheCursorAvailableForALargerPage(): void
    {
        $scan = $this->pdo->query('SELECT active_scan_id FROM projects')->fetchColumn();
        $generation = PageScope::digest('archives', $this->pdo->query('SELECT scan_id FROM scan_snapshots ORDER BY scan_id')->fetchAll(PDO::FETCH_COLUMN));
        $scope = new PageScope($this->root, $this->id, $scan, PageScope::digest('file_metrics', []), 'files', Answer::complete(), $generation, 'file_metrics');
        $rows = [['path' => str_repeat('a', 3000)], ['path' => 'next']];
        $cursor = RuntimeFactory::pageStore($this->pdo)->put($scope, $rows, 0);
        self::assertNotNull($cursor);
        $args = ['project_id' => $this->id, 'cursor' => $cursor];
        $small = $this->tools->call('continue_result', $args + ['max_bytes' => 2000]);
        self::assertSame(['response_budget'], $small->answer?->reasons);
        self::assertNotContains('continue_result', array_column($small->nextSteps, 'tool'));
        self::assertSame($rows, $this->tools->call('continue_result', $args + ['response_profile' => 'full'])->data['rows']);
    }

    public function testSectionsKeepIndependentCursorsAndVerdicts(): void
    {
        $scope = ['project_id' => $this->id, 'refresh_if_stale' => false, 'response_profile' => 'full'];
        $reference = $this->tools->call('architecture_summary', $scope);
        $first = $this->tools->call('architecture_summary', $scope + ['limit' => 1]);
        foreach (['node_kinds', 'edge_kinds'] as $name) {
            $cursor = $this->cursor($first->jsonSerialize(), $name);
            $page = $this->tools->call('continue_result', ['project_id' => $this->id, 'cursor' => $cursor]);
            self::assertSame($name, $page->data['section']);
            self::assertSame($reference->data[$name], [...$first->data[$name], ...$page->data['rows']]);
        }
        $first = $this->tools->call('architecture_health', $scope + ['include_tests' => true, 'limit' => 1]);
        foreach (['hubs', 'static_hotspots'] as $name) {
            $cursor = $this->cursor($first->jsonSerialize(), $name);
            $page = $this->tools->call('continue_result', ['project_id' => $this->id, 'cursor' => $cursor]);
            self::assertSame($first->data['sections'][$name], $page->data['section_answer']);
            self::assertSame($first->answer?->jsonSerialize(), $page->answer?->jsonSerialize());
            self::assertSame(1, $page->data['offset']);
            self::assertNotEmpty($page->data['rows']);
        }
    }

    public function testStoppedWalkResumesOnlyItsObservedOverflow(): void
    {
        $first = $this->tools->call('impact_analysis', ['project_id' => $this->id, 'symbol' => 'Demo', 'limit' => 2, 'refresh_if_stale' => false]);
        self::assertSame('partial', $first->answer?->state);
        $cursor = $this->cursor($first->jsonSerialize(), 'dependants');
        $page = $this->tools->call('continue_result', ['project_id' => $this->id, 'cursor' => $cursor]);
        self::assertSame($first->answer->jsonSerialize(), $page->answer?->jsonSerialize());
        self::assertCount(1, $page->data['rows']);
        self::assertSame([], $page->nextSteps);
        self::assertStringContainsString('new query', $page->summary);
    }

    public function testCacheUnavailableStillReturnsFirstAnswerAndRerun(): void
    {
        mkdir($this->db . '.pages.sqlite');
        $first = $this->query(5);
        self::assertSame('complete', $first['answer']['state']);
        self::assertCount(5, $first['data']['test_files']);
        self::assertSame('guidance', $first['actions'][0]['kind']);
        self::assertStringContainsString('Bounded rerun', $first['actions'][0]['why']);
    }

    public function testRechecksScopeAndDrift(): void
    {
        $first = $this->query(5);
        $args = ['project_id' => $this->id, 'cursor' => $this->cursor($first)];
        assertThrows(fn() => $this->server('/nonexistent-allowed-root')->call('continue_result', $args), RootException::class);
        file_put_contents($this->root . '/Demo.php', '<?php class Changed {}');
        $page = $this->tools->call('continue_result', $args);
        self::assertSame('stale', $page->staleness['state']);
        self::assertSame($first['snapshot_id'], $page->snapshotId);
        self::assertStringContainsString('Snapshot only', $page->jsonSerialize()['summary']);
        $this->restart(['cursor' => str_repeat('0', 64)] + $args);
        $this->restart(['project_id' => 'project_other'] + $args);
        $this->pdo->exec('DELETE FROM scan_snapshots');
        $this->restart($args);
    }

    public function testReplacedScanAndCacheMissRequireRestart(): void
    {
        $args = ['project_id' => $this->id, 'cursor' => $this->cursor($this->query(5))];
        (new ProjectScanService($this->pdo, self::repositoryRoot(), [$this->root]))->scan($this->root);
        $this->restart($args);
        $args['cursor'] = $this->cursor($this->query(5));
        rename($this->db . '.pages.sqlite', $this->dir . '/old.sqlite');
        $this->restart($args);
    }

    /** @param array<string, string> $args */
    private function restart(array $args): void
    {
        $result = $this->tools->call('continue_result', $args);
        self::assertSame('inconclusive', $result->answer?->state);
        self::assertSame([], $result->data);
        self::assertStringContainsString('Restart', $result->nextSteps[0]['why']);
    }
}
