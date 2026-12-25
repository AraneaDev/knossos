<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Maintenance\DatabaseMaintenanceService;
use Knossos\Mcp\ResultEnricher;
use Knossos\Mcp\ToolService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\FileContextService;
use Knossos\Query\FileTestReach;
use Knossos\Query\RequestBudget;
use Knossos\Query\TestRelevance;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/** Only structural candidates compete, with history breaking comparable ties. */
#[Group('query')]
final class TestRelevanceTest extends KnossosTestCase
{
    public function testSameTopFiveAcrossSurfaces(): void
    {
        if (self::locateGit() === null) {
            self::markTestSkipped('Git unavailable.');
        }
        $root = self::scratchPath('test-ranking') . '/app';
        mkdir($root . '/tests', 0700, true);
        $git = fn(string ...$args) => $this->runFixtureCommand(['git', '-C', $root, '-c', 'user.name=Private', '-c', 'user.email=a@example.test', '-c', 'commit.gpgsign=false', ...$args]);
        $git('init', '-q');
        $git('commit', '--allow-empty', '-qm', 'boundary');
        [, $boundary] = $this->runFixtureCommandOutput(['git', '-C', $root, 'rev-parse', 'HEAD']);
        file_put_contents("$root/.git/shallow", $boundary);
        $write = static function (string $name, string $call, int $i) use ($root): void {
            file_put_contents("$root/tests/{$name}Test.php", "<?php class {$name}Test extends \\PHPUnit\\Framework\\TestCase {\n public function testIt(): void { $call; } const N = $i; }");
        };
        foreach ([1, 2, 3] as $i) {
            file_put_contents("$root/Target.php", "<?php class Target { static function go(): int { return $i; } }");
            file_put_contents("$root/More.php", "<?php class More { const N = $i; }");
            foreach (['Zulu', 'Yankee', 'Target', 'Hot'] as $name) {
                $write($name, in_array($name, ['Target', 'Hot'], true) ? 'strlen("noise")' : 'Target::go()', $i);
            }
            $git('add', '.');
            $git('commit', '-qm', 'Private subject');
        }
        foreach (['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo'] as $name) {
            $write($name, 'Target::go()', 1);
        }
        file_put_contents("$root/Register.php", '<?php class Register { static function boot() { return [new Target(), new More(), new A(), new B(), new C(), new D()]; } } class A {} class B {} class C {} class D {}');
        $write('App', 'Register::boot()', 1);
        $db = dirname($root) . '/graph.sqlite';
        $pdo = (new RuntimeFactory(self::repositoryRoot()))->database($db);
        $id = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root)->projectId;
        $index = RuntimeFactory::historyIndex($pdo, [$root]);
        $queries = ArchitectureQueryService::forDatabase($pdo, historyIndex: $index);
        $changes = $queries->services()->changeQueries;
        $before = $changes->testImpact($id, ['Target.php']);
        self::assertSame(['tests/AppTest.php'], array_column($before->data['test_files_via_wiring'], 'path'));
        self::assertCount(7, $before->data['test_files']);
        self::assertSame('tests/AlphaTest.php', $before->data['test_files'][0]['path']);
        $warning = 'Test ranking used path order for ties (history absent).';
        self::assertSame([TestRelevance::LIMITATION, $warning], $before->warnings);
        self::assertSame([TestRelevance::LIMITATION], $changes->testImpact($id, ['missing.php'])->warnings);
        self::assertSame([TestRelevance::LIMITATION], $changes->testImpact($id, ['More.php'])->warnings);
        self::assertSame($warning, FileTestReach::testsOf($changes, $id, ['Target.php'], 1)['test_ranking_warning']);
        $pane = (new FileContextService($pdo, services: $queries->services()))->pane("$root/Target.php");
        self::assertSame([$warning], $pane['warnings']);
        $tools = new ToolService(
            new ProjectScanService($pdo, self::repositoryRoot(), [$root]),
            $queries,
            new DatabaseMaintenanceService($pdo, $db),
            new ResultEnricher($queries->services()->stalenessProbe),
        );
        $minimal = $tools->call('test_impact', ['project_id' => $id, 'files' => ['Target.php'], 'response_profile' => 'minimal', 'limit' => 1]);
        self::assertContains($warning, $minimal->warnings);
        self::assertEquals($before->answer, $minimal->answer);
        $generation = $index->refresh($id, $root, RequestBudget::start(3000, static fn(): int => hrtime(true)));
        self::assertNotNull($generation->id);
        // Uncommitted tests tie structurally but have no eligible shared commits.
        $tied = array_slice($before->ranked['test_files'], 0, 2);
        $budget = RequestBudget::start(3000, static fn(): int => hrtime(true));
        self::assertSame([$tied, null, null], $changes->rankTests($id, $tied, ['Target.php'], $budget));
        $unavailable = ArchitectureQueryService::forDatabase($pdo)->services()->changeQueries;
        self::assertSame([$tied, null, 'Test ranking used path order for ties (history unavailable).'], $unavailable->rankTests($id, $tied, ['Target.php'], $budget));
        self::assertSame([$tied, null, null], $unavailable->rankTests($id, $tied, [], $budget));
        $expired = RequestBudget::start(1, static fn(): int => 2_000_000, 0);
        self::assertSame([$tied, null, 'Test ranking used path order for ties (history time_limit).'], $changes->rankTests($id, $tied, ['Target.php'], $expired));
        $expected = ['tests/YankeeTest.php', 'tests/ZuluTest.php', 'tests/AlphaTest.php', 'tests/BravoTest.php', 'tests/CharlieTest.php'];
        $impact = $changes->testImpact($id, ['Target.php'], limit: 5);
        self::assertSame($expected, array_column($impact->data['test_files'], 'path'));
        self::assertEquals($before->answer, $impact->answer);
        self::assertSame([TestRelevance::LIMITATION], $impact->warnings);
        self::assertSame($generation->id, $impact->historyGeneration);
        self::assertSame(7, $impact->presentation['test_files']['found']);
        self::assertSame(3, $impact->data['test_files'][0]['shared_commits']);
        self::assertContains('shallow', $impact->data['test_files'][0]['history_reasons'] ?? []);
        self::assertSame('structural', $impact->data['test_files'][0]['reason_code']);
        self::assertSame(2, $impact->data['test_files'][0]['start_line']);
        self::assertSame('wiring', $impact->ranked['test_files_via_wiring'][0]['reason_code']);
        $context = $queries->fileContext($id, 'Target.php');
        self::assertSame($generation->id, $context->historyGeneration);
        self::assertSame($expected, array_column($context->data['file']['tests']['items'], 'path'));
        self::assertSame(array_column($impact->ranked['test_files'], 'path'), array_column(array_slice($context->ranked['file.tests.items'], 0, 7), 'path'));
        self::assertSame($context->data['file']['tests']['items'], array_slice($context->ranked['file.tests.items'], 0, 5));
        self::assertArrayNotHasKey('via', $context->ranked['file.tests.items'][0]);
        $pane = (new FileContextService($pdo, services: $queries->services()))->pane("$root/Target.php");
        self::assertContains('shallow', $pane['file']['tests']['items'][0]['history_reasons']);
        self::assertSame($expected, array_column($pane['file']['tests']['items'], 'path'));
        $merged = FileTestReach::testsOf($changes, $id, ['Target.php', 'More.php'], 5);
        self::assertSame($expected, array_column($merged['tests'], 'path'));
        $this->withoutAmbientAllowedRoots(function () use ($root, $id, $db, $git): void {
            $call = function (string ...$args) use ($db): array {
                [$exit, $stdout, $stderr] = $this->runFixtureCommandOutput([
                    PHP_BINARY, self::repositoryRoot() . '/bin/knossos', ...$args, "--db=$db", '--json',
                ]);
                self::assertSame(0, $exit, $stderr);
                return json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            };
            [$exit, $text, $error] = $this->runFixtureCommandOutput([
                PHP_BINARY, self::repositoryRoot() . '/bin/knossos', 'test-impact', $root, 'Target.php', '--limit=1', "--db=$db",
            ]);
            self::assertSame(0, $exit, $error);
            self::assertStringContainsString('"tests/YankeeTest.php":2', $text);
            self::assertStringContainsString('3/3', $text);
            self::assertStringContainsString('shallow', $text);
            $denied = $call('test-impact', $id, 'Target.php', '--limit=1');
            self::assertSame('tests/AlphaTest.php', $denied['data']['test_files'][0]['path']);
            $preview = $call('test-impact', "$root/.", 'Target.php', '--limit=1');
            self::assertSame('tests/YankeeTest.php', $preview['data']['test_files'][0]['path']);
            $actions = array_column($preview['actions'], null, 'section');
            self::assertArrayHasKey('test_files', $actions, json_encode($preview, JSON_THROW_ON_ERROR));
            $args = $actions['test_files']['args'];
            self::assertSame("$root/.", $args['project_id']);
            $next = $call('continue-result', ...array_values($args));
            self::assertSame('tests/ZuluTest.php', $next['data']['rows'][0]['path']);
            self::assertSame(3, $next['data']['rows'][0]['shared_commits']);
            self::assertContains('shallow', $next['data']['rows'][0]['history_reasons']);
            foreach ([$id, $root] as $target) {
                if ($target === $root) {
                    $git('commit', '--allow-empty', '-qm', 'superseded');
                }
                [$exit, $stdout] = $this->runFixtureCommandOutput([
                    PHP_BINARY, self::repositoryRoot() . '/bin/knossos', 'continue-result', $target, $args['cursor'], "--db=$db", '--json',
                ]);
                self::assertSame(2, $exit);
                self::assertSame('inconclusive', json_decode($stdout, true, flags: JSON_THROW_ON_ERROR)['answer']['state']);
            }
            $warning = 'Test ranking used path order for ties (history stale).';
            self::assertContains($warning, $call('test-impact', $root, 'Target.php', '--limit=1')['warnings']);
            [$exit, $text, $error] = $this->runFixtureCommandOutput([
                PHP_BINARY, self::repositoryRoot() . '/bin/knossos', 'test-impact', $root, 'Target.php', '--limit=1', "--db=$db",
            ]);
            self::assertSame(0, $exit, $error);
            self::assertStringContainsString($warning, $text);
        });
        file_put_contents("$root/knossos.json", '{"version":1,"history":{"enabled":false}}');
        $disabled = $queries->fileContext($id, 'Target.php');
        self::assertSame([], $disabled->data['file']['commits']);
        self::assertNull($disabled->historyGeneration);
        self::assertContains('Test ranking used path order for ties (history disabled).', $disabled->warnings);
        self::assertSame('tests/AlphaTest.php', $disabled->data['file']['tests']['items'][0]['path']);
    }

    public function testOnlyResolvedDirectCallsDisplaceCertainIndirectPaths(): void
    {
        $call = ['distance' => 1, 'edge_kind' => 'calls', 'path_confidence' => 'probable', 'via' => ['test'], 'start_line' => 7, 'reason_code' => 'structural'];
        $rows = [
            ['path' => 'weak', 'path_confidence' => 'possible'] + $call,
            ['path' => 'import', 'edge_kind' => 'imports'] + $call,
            ['path' => 'indirect', 'distance' => 3, 'path_confidence' => 'certain'] + $call,
            ['path' => 'z-direct'] + $call,
            ['path' => 'z-direct', 'distance' => 3, 'path_confidence' => 'certain', 'start_line' => 12] + $call,
            ['path' => 'certain', 'path_confidence' => 'certain'] + $call,
            ['path' => 'self', 'distance' => 0, 'path_confidence' => 'certain'] + $call,
            ['path' => 'member', 'reason_code' => 'direct_changed_member', 'path_confidence' => 'possible'] + $call,
            ['path' => 'wiring', 'reason_code' => 'wiring', 'path_confidence' => 'certain'] + $call,
        ];
        foreach ([$rows, array_reverse($rows)] as $candidates) {
            $ranked = TestRelevance::rank($candidates, [], []);
            self::assertSame(['member', 'self', 'certain', 'z-direct', 'indirect', 'import', 'weak', 'wiring'], array_column($ranked, 'path'));
            self::assertSame(7, $ranked[3]['start_line']);
        }
    }

    public function testBestStructuralRouteAndEligibleSeedWin(): void
    {
        $row = ['path' => 'Z', 'distance' => 1, 'path_confidence' => 'possible', 'via' => ['weak'], 'start_line' => 1, 'reason_code' => 'structural'];
        $pair = ['path' => 'Z', 'seed_commits' => 4, 'related_commits' => 4, 'shared_commits' => 3, 'union_commits' => 5, 'score' => 0.6];
        $better = ['shared_commits' => 4, 'union_commits' => 4, 'score' => 1.0] + $pair;
        $ranked = TestRelevance::rank([
            $row,
            ['path_confidence' => 'certain', 'distance' => 2, 'start_line' => 7, 'via' => ['strong']] + $row,
            ['path' => 'A', 'path_confidence' => 'certain', 'distance' => 2] + $row,
            ['path' => 'B', 'path_confidence' => 'certain'] + $row,
            ['path' => 'C', 'reason_code' => 'direct_changed_member'] + $row,
            ['path' => 'D', 'reason_code' => 'wiring', 'path_confidence' => 'certain'] + $row,
        ], ['one', 'two'], ['one' => [$pair], 'two' => [$better], 'other' => [['path' => 'A'] + $better]]);
        self::assertSame(['C', 'B', 'Z', 'A', 'D'], array_column($ranked, 'path'));
        self::assertSame(7, $ranked[2]['start_line']);
        self::assertSame(['strong', 'weak'], $ranked[2]['via']);
        self::assertSame('two', $ranked[2]['seed_path']);
        self::assertSame(4, $ranked[2]['shared_commits']);
        self::assertArrayNotHasKey('score', $ranked[3]);
    }
}
