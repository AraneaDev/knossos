<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Mcp;

use Knossos\Mcp\JsonRpc;
use Knossos\Mcp\McpServerAssembly;
use Knossos\Mcp\ResultEnricher;
use Knossos\Mcp\ToolService;
use Knossos\Query\ContinuationService;
use Knossos\Query\RequestBudget;
use Knossos\Query\StalenessProbe;
use Knossos\Query\StalenessSnapshot;
use Knossos\Result\Answer;
use Knossos\Result\BudgetedResult;
use Knossos\Result\PageScope;
use Knossos\Result\Presentation;
use Knossos\Result\ResultEnvelope;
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

    /** @return array<string, mixed> */
    private function usages(string $profile): array
    {
        $code = '<?php interface Store { public function save(): void; } class SqlStore implements Store { public function save(): void {} }';
        foreach (range(1, 20) as $i) {
            $code .= "\nclass Writer$i { public function run(Store \$store): void { \$store->save(); } }";
        }
        file_put_contents($this->root . '/Writer.php', $code);
        (new ProjectScanService($this->pdo, self::repositoryRoot(), [$this->root]))->scan($this->root);
        return $this->tools->call('list_usages', ['project_id' => $this->id, 'symbol' => 'SqlStore::save', 'limit' => 15, 'response_profile' => $profile, 'refresh_if_stale' => false])->jsonSerialize();
    }

    public function testUsagesRetainSupertypeQualificationThroughOverflow(): void
    {
        $first = $this->usages('full');
        $cursor = $this->cursor($first, 'usages');
        $page = $this->tools->call('continue_result', ['project_id' => $this->id, 'cursor' => $cursor]);
        self::assertSame(15, $page->data['offset']);
        self::assertSame(16, $page->data['total']);
        foreach ([...$first['data']['usages'], ...$page->data['rows']] as $row) {
            self::assertSame('probable', $row['confidence']);
            self::assertSame('Store::save', $row['via_supertype']);
        }
    }

    public function testUsageSummaryReflectsFinalRowsAndSearchLimit(): void
    {
        $first = $this->usages('minimal');
        $shown = count($first['data']['usages']);
        self::assertSame(20, $first['presentation']['usages']['found']);
        self::assertSame($shown, $first['presentation']['usages']['shown']);
        self::assertSame($shown, $first['data']['bounds']['total_shown']);
        self::assertStringContainsString("showing $shown.", $first['summary']);
        self::assertStringContainsString('16 observed', $first['summary']);
        self::assertStringContainsString('rerun', $first['summary']);
        $cursor = $this->cursor($first, 'usages');
        $page = $this->tools->call('continue_result', ['project_id' => $this->id, 'cursor' => $cursor, 'response_profile' => 'full']);
        self::assertSame($shown, $page->data['offset']);
        self::assertSame('probable', $page->data['rows'][0]['confidence']);
        self::assertSame('Store::save', $page->data['rows'][0]['via_supertype']);
    }

    public function testOversizedCycleOffersRerunInsteadOfUnusableCursor(): void
    {
        // Over several files: a worker's answer for one file has a ceiling of its own.
        $head = '<?php namespace Application;';
        $code = array_fill(0, 4, $head);
        for ($i = 0; $i < 3600; ++$i) {
            $code[$i % 4] .= sprintf("\nfunction function_with_a_long_name_%d(){ function_with_a_long_name_%d(); }", $i, ($i + 1) % 3600);
        }
        $code[] = $head . ' function first(){second();} function second(){first();}';
        foreach ($code as $part => $contents) {
            file_put_contents($this->root . "/Cycle{$part}.php", $contents);
        }
        (new ProjectScanService($this->pdo, self::repositoryRoot(), [$this->root]))->scan($this->root);
        foreach ([2400, 3800] as $bytes) {
            // Exercise the byte ceiling after the walk and cursor check finish under coverage.
            $first = $this->tools->call('dependency_cycles', ['project_id' => $this->id, 'max_bytes' => $bytes, 'edge_kinds' => ['calls'], 'refresh_if_stale' => false, 'timeout_ms' => 5000]);
            self::assertSame(2, $first->presentation['cycles']['found']);
            self::assertNotContains('cycles', array_column($first->nextSteps, 'section'));
            self::assertStringContainsString('Bounded rerun', implode(' ', array_column($first->nextSteps, 'why')));
            self::assertLessThanOrEqual($bytes, strlen(json_encode($first, JsonRpc::WIRE_FLAGS)));
        }
    }

    /**
     * @param array<string,mixed> $result
     * @return list<array<string,mixed>>
     */
    private static function preview(array $result): array
    {
        return array_map(static fn(array $row): array => array_diff_key($row, ['target_id' => true, 'via' => true]), $result['data']['test_files']);
    }

    public function testPageUnionMatchesRankedRows(): void
    {
        $reference = $this->query(100, 'full');
        $expected = self::preview($reference);
        self::assertCount(65, $expected);
        $queries = [$this->query(5), $this->query(100)];
        // Destroy the traversable graph but leave snapshot and file metadata intact.
        $this->pdo->exec('DELETE FROM edges');
        foreach ($queries as $page) {
            // The first page states ordinary values once; later pages carry them on each row.
            $found = array_map(static fn(array $row): array => $row + $page['data']['row_defaults'], $page['data']['test_files']);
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
            self::assertEquals($expected, $found);
            self::assertNotContains('continue_result', array_column($page['actions'], 'tool'));
        }
    }

    public function testNestedActionsLeaveRoomForTheirParents(): void
    {
        $scan = $this->pdo->query('SELECT active_scan_id FROM projects')->fetchColumn();
        $ranked = $data = $presentation = [];
        foreach (['test_files', 'test_files_via_wiring'] as $name) {
            $presentation[$name] = Presentation::list(30, 30);
            for ($i = 0; $i < 30; ++$i) {
                $row = ['path' => "tests/Example$i.php", 'distance' => 1, 'via' => array_fill(0, 6, 'via')];
                $ranked[$name][] = $row;
                $row['via'] = array_slice($row['via'], 0, 3);
                $data[$name][] = $row;
                $presentation["$name.$i.via"] = Presentation::list(6, 3);
            }
        }
        $original = new ResultEnvelope($this->id, $scan, 'Test files', $data, answer: Answer::complete(), presentation: $presentation, ranked: $ranked);
        $fit = static fn(ResultEnvelope $input): ResultEnvelope => BudgetedResult::fit($input, 6000, 'standard');
        $page = (new ContinuationService($this->pdo))->retain('test_impact', [], $original, $original, $fit($original), $fit, 6000);
        self::assertGreaterThan(5000, $page->meta['result_bytes']);
        foreach (array_keys($data) as $name) {
            self::assertNotEmpty($page->data[$name]);
            $cursor = $this->cursor($page->jsonSerialize(), $name);
            $next = $this->tools->call('continue_result', ['project_id' => $this->id, 'cursor' => $cursor]);
            self::assertSame(count($page->data[$name]), $next->data['offset']);
        }
        foreach ($page->nextSteps as $step) {
            self::assertTrue($page->presentation[$step['section']]['more']);
        }
    }

    public function testChangeAndReviewCitationsIncludeTheEntireObservedRanking(): void
    {
        $methods = array_map(static fn(int $i): string => "public function m$i(): void {}\n", range(1, 142));
        file_put_contents($this->root . '/Large.php', '<?php class Large {' . implode('', $methods) . '}');
        (new ProjectScanService($this->pdo, self::repositoryRoot(), [$this->root]))->scan($this->root);
        $expected = $this->pdo->query("SELECT n.id AS component_id, f.relative_path AS path, n.start_line, n.end_line FROM nodes n JOIN files f ON f.id=n.file_id WHERE f.relative_path='Large.php' AND n.kind IN ('class','method') ORDER BY n.canonical_name,n.id")->fetchAll(PDO::FETCH_ASSOC);
        self::assertGreaterThan(100, count($expected));
        foreach (['changed_files_impact', 'review_diff'] as $tool) {
            $first = $this->tools->call($tool, ['project_id' => $this->id, 'files' => ['Large.php'], 'max_depth' => 1, 'limit' => 2, 'response_profile' => 'full', 'refresh_if_stale' => false])->jsonSerialize();
            self::assertSame(count($expected), $first['presentation']['evidence']['found']);
            $rows = $first['evidence'];
            $page = $first;
            while (count($rows) < count($expected)) {
                $cursor = $this->cursor($page, 'evidence');
                $page = $this->tools->call('continue_result', ['project_id' => $this->id, 'cursor' => $cursor])->jsonSerialize();
                self::assertSame(count($rows), $page['data']['offset']);
                self::assertSame($first['answer'], $page['answer']);
                array_push($rows, ...$page['data']['rows']);
            }
            self::assertSame($expected, $rows);
        }
    }

    public function testDeadlineStopsCacheProjectionAndInsertionWithoutLosingFirstAnswer(): void
    {
        $scan = $this->pdo->query('SELECT active_scan_id FROM projects')->fetchColumn();
        $ranked = array_fill(0, 500, ['path' => 'example.php']);
        $original = new ResultEnvelope($this->id, $scan, 'Files', ['files' => [$ranked[0]]], answer: Answer::complete(), presentation: ['files' => Presentation::list(500, 1)], ranked: ['files' => $ranked]);
        $enricher = new ResultEnricher(new StalenessProbe($this->pdo));
        $probed = new StalenessSnapshot($this->id, ['state' => 'fresh'], $scan);
        // The first deadline lands during projection, the second inside the insert transaction.
        foreach ([25, 650] as $at) {
            $ticks = 0;
            $budget = RequestBudget::start(1000, static function () use (&$ticks, $at): int {
                return ++$ticks >= $at ? 1_000_000_000 : 0;
            });
            $page = $enricher->enrich($original, 'file_metrics', 'standard', 6000, $probed, budget: $budget);
            self::assertSame($original->data, $page->data);
            self::assertSame($original->answer, $page->answer);
            self::assertSame([], $page->nextSteps);
            self::assertSame($at === 650, is_file($this->db . '.pages.sqlite'));
            self::assertGreaterThanOrEqual($at, $ticks);
            self::assertLessThan($at + 5, $ticks);
        }
        $sidecar = new PDO('sqlite:' . $this->db . '.pages.sqlite');
        self::assertSame(0, (int) $sidecar->query("SELECT count(*) FROM sqlite_master WHERE name='lists'")->fetchColumn());
    }

    public function testFileContextRetainsTheNestedTestRanking(): void
    {
        $full = $this->query(100, 'full');
        $expected = self::preview($full);
        $context = $this->tools->call('file_context', ['project_id' => $this->id, 'path' => 'Demo.php', 'response_profile' => 'full'])->jsonSerialize();
        $cursor = $this->cursor($context, 'file.tests.items');
        $page = $this->tools->call('continue_result', ['project_id' => $this->id, 'cursor' => $cursor, 'response_profile' => 'full']);
        self::assertSame($context['data']['sections']['tests'], $page->data['section_answer']);
        self::assertSame($expected, [...$context['data']['file']['tests']['items'], ...$page->data['rows']]);
    }

    public function testMinimalImpactRetainsAnObservedDepthHorizon(): void
    {
        file_put_contents($this->root . '/tests/WrapperTest.php', '<?php class WrapperTest { public function testIt(Demo0Test $test, $d) { $test->testPrice($d); } }');
        (new ProjectScanService($this->pdo, self::repositoryRoot(), [$this->root]))->scan($this->root);
        $args = ['project_id' => $this->id, 'files' => ['Demo.php'], 'max_depth' => 1, 'refresh_if_stale' => false];
        $minimal = $this->tools->call('test_impact', $args + ['response_profile' => 'minimal'])->jsonSerialize();
        self::assertSame(['depth_horizon'], $minimal['answer']['reasons']);
        self::assertSame(65, $minimal['presentation']['test_files']['found']);
        self::assertLessThanOrEqual(2000, $minimal['meta']['result_bytes']);
        $this->cursor($minimal);
    }

    public function testLargeDeclarationListsHaveTheirOwnPages(): void
    {
        $body = '';
        for ($i = 0; $i < 700; ++$i) {
            $name = 'test' . str_repeat('LongMember', 11) . $i;
            $body .= "public function $name(Demo \$d): void {\$d->go();}\n";
        }
        file_put_contents($this->root . '/tests/ZTest.php', "<?php class ZTest { $body }");
        (new ProjectScanService($this->pdo, self::repositoryRoot(), [$this->root]))->scan($this->root);
        $standard = $this->query(5);
        self::assertCount(5, $standard['data']['test_files']);
        self::assertArrayNotHasKey('via', $standard['data']['test_files'][0]);
        self::assertArrayNotHasKey('target_id', $standard['data']['test_files'][0]);
        $this->cursor($standard);
        $declarations = $this->cursor($standard, 'test_declarations');
        $names = [];
        do {
            $page = $this->tools->call('continue_result', ['project_id' => $this->id, 'cursor' => $declarations, 'response_profile' => 'full']);
            array_push($names, ...array_column($page->data['rows'], 'test'));
            $declarations = $page->nextSteps[0]['args']['cursor'] ?? null;
        } while ($declarations !== null);
        self::assertCount(700, array_unique($names));
        $context = $this->tools->call('file_context', ['project_id' => $this->id, 'path' => 'Demo.php', 'response_profile' => 'full'])->jsonSerialize();
        $cursor = $this->cursor($context, 'file.tests.items');
        $page = $this->tools->call('continue_result', ['project_id' => $this->id, 'cursor' => $cursor, 'response_profile' => 'full']);
        $last = $page->data['rows'][array_key_last($page->data['rows'])];
        self::assertSame('tests/ZTest.php', $last['path']);
        self::assertSame(700, $last['declaration_count']);
        self::assertArrayNotHasKey('via', $last);
        self::assertNotEmpty($last['test']);
    }

    public function testZeroProgressLeavesTheCursorAvailableForALargerPage(): void
    {
        $scan = $this->pdo->query('SELECT active_scan_id FROM projects')->fetchColumn();
        $generation = PageScope::digest('archives', $this->pdo->query('SELECT scan_id FROM scan_snapshots ORDER BY scan_id')->fetchAll(PDO::FETCH_COLUMN));
        $scope = new PageScope($this->root, $this->id, $scan, PageScope::digest('file_metrics', []), 'files', Answer::complete(), operation: 'file_metrics', archiveGeneration: $generation);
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
        $first = $this->tools->call('impact_analysis', ['project_id' => $this->id, 'symbol' => 'Demo', 'limit' => 2, 'by_file' => false, 'refresh_if_stale' => false]);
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
