<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query\GodClasses;

use Knossos\Query\ArchitectureHealthQuery;
use Knossos\Query\DashboardService;
use Knossos\Query\DeadCodeCandidates;
use Knossos\Query\GodClasses\GodClassReport;
use Knossos\Query\RequestBudget;
use Knossos\Scan\ProjectScanService;
use Knossos\Scan\ScanOptions;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\Scratch;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** The `god_classes` of a scanned project, as `architecture_health` lists them. */
#[Group('query')]
final class GodClassHealthTest extends KnossosTestCase
{
    private PDO $pdo;

    private const LIMITS = ['lines' => 9, 'methods' => 3, 'fan_out' => 2];

    /**
     * The same class in each language: three methods, two classes used.
     *
     * @return iterable<string, array{array<string, string>, string, int}>
     */
    public static function languages(): iterable
    {
        yield 'php' => [['src/Big.php' => "<?php\nnamespace App;\nclass Big\n{\n    public function one(): void { new A(); }\n    public function two(): void { new B(); }\n    public function three(): void {}\n}\n",
            'src/A.php' => "<?php\nnamespace App;\nclass A {}\n", 'src/B.php' => "<?php\nnamespace App;\nclass B {}\n"], 'App\Big', 6];
        yield 'python' => [['app/__init__.py' => '', 'app/big.py' => "class A:\n    pass\n\n\nclass B:\n    pass\n\n\nclass Big:\n    def one(self):\n        return A()\n\n    def two(self):\n        return B()\n\n    def three(self):\n        return 1\n"], 'app.big.Big', 9];
        yield 'typescript' => [['tsconfig.json' => '{}', 'src/big.ts' => "class A {}\nclass B {}\nexport class Big {\n  one() { return new A() }\n  two() { return new B() }\n  three() { return 1 }\n}\n"], 'src/big.ts#Big', 5];
        yield 'rust' => [['Cargo.toml' => "[package]\nname = \"big\"\nversion = \"0.1.0\"\n", 'src/main.rs' => "mod other;\n\npub struct A;\npub struct B;\n\npub struct Big {\n    a: A,\n}\n\nimpl Big {\n    fn one(&self) -> A {\n        A\n    }\n    fn two(&self) -> B {\n        B\n    }\n}\n\nfn main() {}\n",
            'src/other.rs' => "use super::Big;\n\nimpl Big {\n    pub fn three(&self) -> u8 {\n        1\n    }\n}\n"], 'Big', 12];
    }

    /** @param array<string, string> $files */
    #[DataProvider('languages')]
    public function testEachLanguageIsMeasured(array $files, string $name, int $lines): void
    {
        if (isset($files['Cargo.toml']) && !is_file(self::rustWorkerBinary())) {
            self::markTestSkipped('The Rust worker binary is not built.');
        }
        [$data] = $this->health($files, ['god_class_limits' => ['lines' => 1, 'methods' => 3, 'fan_out' => 2, 'reached' => 3]]);

        self::assertCount(1, $data['god_classes'], json_encode($data['god_classes'], JSON_THROW_ON_ERROR));
        [$found] = $data['god_classes'];
        self::assertStringEndsWith($name, $found['component']);
        self::assertSame([$lines, 3, 2], [$found['lines'], $found['methods'], $found['fan_out']]);
        self::assertArrayNotHasKey('unmeasured', $data['bounds']['god_classes']);
    }

    public function testTheListIsPagedAndSaysWhatItLeavesOut(): void
    {
        $class = static fn(string $name, int $methods): string => "<?php\nnamespace App;\nclass $name\n{\n" . implode('', array_map(static fn(int $i): string => "    public function m$i(): void {}\n", range(1, $methods))) . "}\n";
        $files = ['src/Large.php' => $class('Large', 12), 'src/Larger.php' => $class('Larger', 20), 'src/Accepted.php' => $class('Accepted', 30), 'src/Small.php' => $class('Small', 2),
            'tests/BigTest.php' => $class('BigTest', 40), 'examples/Demo.php' => $class('Demo', 40)];
        $settings = ['god_class_limits' => self::LIMITS, 'god_class_suppressions' => [['component' => 'App\Accep*', 'reason' => 'a table of operations']]];

        [$first, $presentation, $query, $projectId, $summary] = $this->health($files, $settings, limit: 1);

        self::assertSame(['App\Larger'], array_column($first['god_classes'], 'component'));
        self::assertSame(['src/Larger.php', 3], [$first['god_classes'][0]['path'], $first['god_classes'][0]['line']]);
        self::assertSame([2, 1, true], [$presentation['god_classes']['found'], $presentation['god_classes']['shown'], $presentation['god_classes']['more']]);
        self::assertSame([1, 1, self::LIMITS + ['reached' => 2]], [$first['bounds']['god_classes']['suppressed'], $first['bounds']['god_classes']['next_offset'], $first['bounds']['god_classes']['limits']]);
        self::assertStringContainsString('2 god classes.', $summary);

        $second = $query->architectureHealth($projectId, limit: 1, godClassOffset: 1)->data;
        self::assertSame(['App\Large'], array_column($second['god_classes'], 'component'));
        self::assertArrayNotHasKey('next_offset', $second['bounds']['god_classes']);
    }

    /** The pane lists the same classes, with how many there are and whether the search was complete. */
    public function testThePaneListsThemWithTheirCountAndVerdict(): void
    {
        $methods = implode('', array_map(static fn(int $i): string => "    public function m$i(): void {}\n", range(1, 6)));
        [, , , , , $root] = $this->health(['src/Big.php' => "<?php\nnamespace App;\nclass Big\n{\n{$methods}}\n"], ['god_class_limits' => self::LIMITS]);

        $pane = (new DashboardService($this->pdo))->dashboard($root);

        self::assertSame([['App\Big', 9, 6]], array_map(static fn(array $class): array => [$class['component'], $class['lines'], $class['methods']], $pane['god_classes']));
        self::assertSame(['found' => 1, 'shown' => 1, 'more' => false], $pane['presentation']['god_classes']);
        self::assertSame('complete', $pane['sections']['god_classes']['state']);
    }

    /** Settings that cannot be read fall back on the defaults, and the answer says the list is not to be relied on. */
    public function testAnInvalidConfigurationIsSaid(): void
    {
        [, , $query, $projectId, , $root] = $this->health(['src/A.php' => "<?php\nclass A {}\n"], []);
        file_put_contents($root . '/knossos.json', '{"version":1,"god_class_limits":{"lines":0}}');

        $envelope = $query->architectureHealth($projectId);

        self::assertSame(['inconclusive', ['configuration_invalid']], [$envelope->data['sections']['god_classes']['state'], $envelope->data['sections']['god_classes']['reasons']]);
        self::assertStringContainsString('god_class_limits.lines', $envelope->data['bounds']['god_classes']['configuration_invalid']);
    }

    /** Half a graph would measure a class too small, so a search out of time lists nothing and says why. */
    public function testASearchOutOfTimeIsInconclusive(): void
    {
        [, , , $projectId] = $this->health(['src/A.php' => "<?php\nclass A {}\n"], []);
        $project = $this->pdo->query("SELECT id, root_realpath FROM projects WHERE id = '$projectId'")->fetch(PDO::FETCH_ASSOC);

        $page = (new GodClassReport($this->pdo))->page($project, 20, 0, static fn(): bool => true);

        self::assertSame(['inconclusive', ['time_limit'], []], [$page['answer']->state, $page['answer']->reasons, $page['items']]);
    }

    /** The parts of the answer share one window, and a dead-code search that uses all of it leaves this list whole. */
    public function testADeadCodeSearchThatTakesAllTheTimeLeavesTheListWhole(): void
    {
        $methods = implode('', array_map(static fn(int $i): string => "    public function m$i(): void {}\n", range(1, 12)));
        [, , , $projectId] = $this->health(['src/Big.php' => "<?php\nnamespace App;\nclass Big\n{\n{$methods}}\n"], ['god_class_limits' => self::LIMITS]);
        $now = 0;
        $clock = static function () use (&$now): int {
            return $now;
        };
        // The dead-code search's first look at the clock finds the whole window gone.
        $slow = new DeadCodeCandidates($this->pdo, static function () use (&$now): int {
            return $now = 60_000_000_000;
        });

        $data = (new ArchitectureHealthQuery($this->pdo, $clock, null, $slow, RequestBudget::start(5000, $clock)))->architectureHealth($projectId)->data;

        self::assertSame(['time_limit'], $data['sections']['dead_code_candidates']['reasons']);
        self::assertSame('complete', $data['sections']['god_classes']['state']);
        self::assertSame(['App\Big'], array_column($data['god_classes'], 'component'));
    }

    /** The graph outlives the checkout; its classes are then judged by the default limits. */
    public function testAProjectWhoseRootIsGoneIsStillJudged(): void
    {
        [, , $query, $projectId, , $root] = $this->health(['src/A.php' => "<?php\nclass A {}\n"], ['god_class_limits' => self::LIMITS]);
        Scratch::remove($root);

        $data = $query->architectureHealth($projectId)->data;

        self::assertSame('complete', $data['sections']['god_classes']['state']);
        self::assertSame(500, $data['bounds']['god_classes']['limits']['lines']);
    }

    /**
     * @param array<string, string> $files
     * @param array<string, mixed> $settings
     * @return array{array<string, mixed>, array<string, mixed>, ArchitectureHealthQuery, string, string, string}
     */
    private function health(array $files, array $settings, int $limit = 20): array
    {
        $root = self::scratchPath('knossos-god-classes');
        foreach ($files + ['knossos.json' => json_encode(['version' => 1] + $settings, JSON_THROW_ON_ERROR)] as $path => $content) {
            if (!is_dir(dirname($root . '/' . $path))) {
                mkdir(dirname($root . '/' . $path), 0o700, true);
            }
            file_put_contents($root . '/' . $path, $content);
        }
        $pdo = $this->pdo = $this->freshTestDatabase();
        $projectId = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(mode: 'full'))->projectId;
        $query = new ArchitectureHealthQuery($pdo);
        $envelope = $query->architectureHealth($projectId, limit: $limit);

        return [$envelope->data, $envelope->presentation, $query, $projectId, $envelope->summary, $root];
    }
}
