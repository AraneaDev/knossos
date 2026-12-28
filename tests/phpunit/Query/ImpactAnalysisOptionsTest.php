<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use InvalidArgumentException;
use Knossos\Maintenance\DatabaseMaintenanceService;
use Knossos\Mcp\NextStepPlanner;
use Knossos\Mcp\ResultEnricher;
use Knossos\Mcp\ToolService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\ImpactAnalysisQuery;
use Knossos\Query\StalenessProbe;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\PaneAgreementGraph;
use Knossos\Tests\Phpunit\Support\QueryCountingStatement;

use function PHPUnit\Framework\assertArrayNotHasKey;
use function PHPUnit\Framework\assertContains;
use function PHPUnit\Framework\assertNotContains;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * The options the pane's rings needed, on the core query the agent uses:
 * seeding the walk with a class's members, lifting framework hooks, ring
 * counts, the edges the walk read, and bounds the caller sets.
 */
#[Group('query')]
final class ImpactAnalysisOptionsTest extends KnossosTestCase
{
    use PaneAgreementGraph;

    public function testAClassReachedOnlyThroughAStaticMethodListsTheCallerViaThatMember(): void
    {
        [$pdo, , $projectId] = $this->paneAgreementGraph();

        $rows = self::byName(ArchitectureQueryService::forDatabase($pdo)->impactAnalysis($projectId, 'App\\Target', byFile: false)->data['dependants']);

        assertSame('App\\Target::make', $rows['App\\StaticCaller']['via_member'] ?? null);
        assertSame(1, $rows['App\\StaticCaller']['distance']);
        assertArrayNotHasKey('via_member', $rows['App\\User']);
    }

    public function testWithoutMemberSeedingTheStaticCallerIsNoDependant(): void
    {
        [$pdo, , $projectId] = $this->paneAgreementGraph();

        $rows = self::byName(ArchitectureQueryService::forDatabase($pdo)->impactAnalysis($projectId, 'App\\Target', seedMembers: false, byFile: false)->data['dependants']);

        assertArrayNotHasKey('App\\StaticCaller', $rows);
        assertContains('App\\User', array_keys($rows));
    }

    public function testTheMcpToolSwitchesMemberSeedingOff(): void
    {
        [$pdo, , $projectId] = $this->paneAgreementGraph();
        $tools = new ToolService(
            new ProjectScanService($pdo, self::repositoryRoot(), []),
            ArchitectureQueryService::forDatabase($pdo),
            new DatabaseMaintenanceService($pdo, ':memory:'),
            new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner()),
        );

        $on = $tools->call('impact_analysis', ['project_id' => $projectId, 'symbol' => 'App\\Target', 'by_file' => false]);
        $off = $tools->call('impact_analysis', ['project_id' => $projectId, 'symbol' => 'App\\Target', 'by_file' => false, 'seed_members' => false]);

        // A compact answer names each dependant by its component_legend key.
        assertContains('App\\StaticCaller', array_column($on->data['dependants'], 'node'));
        assertNotContains('App\\StaticCaller', array_column($off->data['dependants'], 'node'));
    }

    /**
     * The ring counts, tests apart: `App\Maybe`, `App\StaticCaller` and
     * `App\User` one hop out, `App\Maybe` on a probable edge; `App\Chain1`
     * and the test two hops out; the rest of the chain further.
     */
    public function testRingsCountTheDependantsByDistanceWithTestsApart(): void
    {
        [$pdo, , $projectId] = $this->paneAgreementGraph();

        $rings = ArchitectureQueryService::forDatabase($pdo)->impactAnalysis($projectId, 'App\\Target', rings: true, byFile: false)->data['rings'];

        assertSame([
            ['hop' => 1, 'count' => 3, 'tests' => 0, 'by_confidence' => ['certain' => 2, 'probable' => 1, 'possible' => 0]],
            ['hop' => 2, 'count' => 1, 'tests' => 1, 'by_confidence' => ['certain' => 1, 'probable' => 0, 'possible' => 0]],
            ['hop' => 3, 'count' => 2, 'tests' => 0, 'by_confidence' => ['certain' => 2, 'probable' => 0, 'possible' => 0]],
        ], $rings);
    }

    public function testRingsAndLinksAreOnlyThereWhenAskedFor(): void
    {
        [$pdo, , $projectId] = $this->paneAgreementGraph();

        $data = ArchitectureQueryService::forDatabase($pdo)->impactAnalysis($projectId, 'App\\Target', byFile: false)->data;

        assertArrayNotHasKey('rings', $data);
        assertArrayNotHasKey('links', $data);
    }

    /**
     * Every edge the walk read, a rediscovery included: the test's edge into
     * `App\User` is there although the test is reached once.
     */
    public function testLinksHoldEveryEdgeTheWalkRead(): void
    {
        [$pdo, , $projectId] = $this->paneAgreementGraph();

        $data = (new ImpactAnalysisQuery($pdo))->impactAnalysis($projectId, 'App\\Target', links: true, byFile: false)->data;
        $names = [];
        foreach ($pdo->query('SELECT id, canonical_name FROM nodes')->fetchAll(\PDO::FETCH_NUM) as [$id, $name]) {
            $names[(string) $id] = (string) $name;
        }
        $links = array_map(static fn(array $link): string => $names[$link[0]] . ' > ' . $names[$link[1]], $data['links']);
        sort($links);

        assertSame([
            'App\\Chain1 > App\\User',
            'App\\Chain2 > App\\Chain1',
            'App\\Chain3 > App\\Chain2',
            'App\\Maybe > App\\Target',
            'App\\StaticCaller > App\\Target::make',
            'App\\User > App\\Target',
            'Tests\\TargetTest > App\\User',
        ], $links);
    }

    public function testTheCallerSetsTheBoundsAndTheyAreReported(): void
    {
        [$pdo, , $projectId] = $this->paneAgreementGraph();

        $bounds = (new ImpactAnalysisQuery($pdo))->impactAnalysis($projectId, 'App\\Target', 6, 1500, timeoutMs: 2000, byFile: false)->data['bounds'];

        assertSame([1500, 2000], [$bounds['limit'], $bounds['timeout_ms']]);
    }

    public function testALimitPastTheQuerysOwnBoundIsRefused(): void
    {
        [$pdo, , $projectId] = $this->paneAgreementGraph();

        $this->expectException(InvalidArgumentException::class);
        (new ImpactAnalysisQuery($pdo))->impactAnalysis($projectId, 'App\\Target', 6, ImpactAnalysisQuery::MAX_LIMIT + 1, byFile: false);
    }

    /**
     * A model's `newFactory` is called by the framework whenever the model
     * is used: what uses `Order` depends on `OrderFactory` through it. With
     * the lift switched off, nothing names `newFactory`'s callers.
     */
    public function testAFrameworkHookIsDependedOnByWhatUsesItsClass(): void
    {
        $root = self::scratchPath('knossos-stale-impact-hook');
        $files = [
            'app/Models/Order.php' => '<?php namespace App\\Models; use Database\\Factories\\OrderFactory; use Illuminate\\Database\\Eloquent\\Model;'
                . ' final class Order extends Model { protected static function newFactory(): OrderFactory { return OrderFactory::new(); } public function total(): int { return 0; } }',
            'database/factories/OrderFactory.php' => '<?php namespace Database\\Factories; final class OrderFactory { public static function new(): self { return new self(); } }',
            'app/Services/Checkout.php' => '<?php namespace App\\Services; use App\\Models\\Order; final class Checkout { public function pay(Order $order): int { return $order->total(); } }',
        ];
        foreach ($files as $relative => $contents) {
            @mkdir(dirname($root . '/' . $relative), 0o777, true);
            file_put_contents($root . '/' . $relative, $contents);
        }

        try {
            $pdo = $this->freshTestDatabase();
            $projectId = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root)->projectId;
            $query = new ImpactAnalysisQuery($pdo);

            $lifted = self::byName($query->impactAnalysis($projectId, 'Database\\Factories\\OrderFactory', byFile: false)->data['dependants']);
            $plain = self::byName($query->impactAnalysis($projectId, 'Database\\Factories\\OrderFactory', frameworkHooks: false, byFile: false)->data['dependants']);

            assertContains('App\\Models\\Order::newFactory', array_keys($plain));
            assertNotContains('App\\Services\\Checkout::pay', array_keys($plain));
            assertSame('probable', $lifted['App\\Services\\Checkout::pay']['path_confidence'] ?? null);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * Only a method named like a framework hook can be one: a walk through
     * `App\\Target::make` never asks which class declares it or what that
     * class inherits.
     */
    public function testAWalkThroughNoMethodNamedLikeAHookNeverLooksForHooks(): void
    {
        [$pdo, , $projectId] = $this->paneAgreementGraph();
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [QueryCountingStatement::class, []]);
        QueryCountingStatement::reset();

        (new ImpactAnalysisQuery($pdo))->impactAnalysis($projectId, 'App\\Target', byFile: false);

        assertSame(0, QueryCountingStatement::count("e.kind = 'contains' AND n.kind = 'method'"));
    }

    /**
     * syn's default `Visit` methods dispatch to a type's overriding hooks,
     * which leaves no edge to them: what depends on a helper only a hook
     * calls goes on through the hook's type, to what constructs that type.
     */
    public function testAHelperOnlyAnExternalTraitHookCallsIsDependedOnThroughTheHooksType(): void
    {
        [$pdo, $projectId, $root] = $this->scanRustVisitors('let _ = crate::calls::Calls::new();');
        try {
            $rows = self::byName((new ImpactAnalysisQuery($pdo))->impactAnalysis($projectId, 'crate::helper::helper', byFile: false)->data['dependants']);

            assertContains('crate::calls::Calls::<impl Visit<\'_>>::visit_expr_call', array_keys($rows));
            assertContains('crate::calls::Calls', array_keys($rows));
            assertContains('crate::user::make', array_keys($rows));
            assertSame('probable', $rows['crate::user::make']['path_confidence']);
            assertNotContains('crate::other::Other', array_keys($rows));
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * The crossing from a hook to its type stands in for the calls the
     * trait's default methods make, so a walk that leaves out `calls` does
     * not take it: the type is listed only when calls are selected.
     */
    public function testTheHookCrossingIsTakenOnlyWhenCallsAreSelected(): void
    {
        [$pdo, $projectId, $root] = $this->scanRustVisitors('let _ = crate::calls::Calls::new();');
        try {
            $query = new ImpactAnalysisQuery($pdo);
            $hook = 'crate::calls::Calls::<impl Visit<\'_>>::visit_expr_call';
            $withCalls = array_keys(self::byName($query->impactAnalysis($projectId, $hook, edgeKinds: ['calls', 'references'], byFile: false)->data['dependants']));
            $withoutCalls = array_keys(self::byName($query->impactAnalysis($projectId, $hook, edgeKinds: ['references'], byFile: false)->data['dependants']));

            assertContains('crate::calls::Calls', $withCalls);
            assertNotContains('crate::calls::Calls', $withoutCalls);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A hook's type that nothing uses is still listed, the hook running
     * whenever the type is visited with, but no other type's hooks are, nor
     * what uses that other type.
     */
    public function testAHookOfATypeNothingUsesListsTheTypeAndNoUnrelatedType(): void
    {
        [$pdo, $projectId, $root] = $this->scanRustVisitors('let _ = crate::other::Other::new();');
        try {
            $names = array_keys(self::byName((new ImpactAnalysisQuery($pdo))->impactAnalysis($projectId, 'crate::helper::helper', byFile: false)->data['dependants']));

            assertContains('crate::calls::Calls', $names);
            assertNotContains('crate::other::Other', $names);
            assertNotContains('crate::other::Other::new', $names);
            assertNotContains('crate::other::Other::<impl Visit<\'_>>::visit_expr_call', $names);
            assertNotContains('crate::user::make', $names);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A crate where `Calls` and `Other` each visit through an impl of syn's
     * `Visit`, only `Calls`'s hook calling the helper, and `user::make`
     * doing `$make`.
     *
     * @return array{0: \PDO, 1: string, 2: string}
     */
    private function scanRustVisitors(string $make): array
    {
        if (!is_file(self::rustWorkerBinary())) {
            self::markTestSkipped('The Rust worker binary is not built.');
        }
        $visitor = static fn(string $type, string $call): string => "pub struct {$type};\n\nimpl {$type} {\n    pub fn new() -> Self {\n        {$type}\n    }\n}\n\n"
            . "impl syn::visit::Visit<'_> for {$type} {\n    fn visit_expr_call(&mut self, node: &syn::ExprCall) {\n        {$call};\n        syn::visit::visit_expr_call(self, node);\n    }\n}\n";
        $files = [
            'Cargo.toml' => "[package]\nname = \"fixture\"\nversion = \"0.1.0\"\n",
            'src/lib.rs' => "pub mod calls;\npub mod helper;\npub mod other;\npub mod user;\n",
            'src/calls.rs' => $visitor('Calls', 'crate::helper::helper()'),
            'src/other.rs' => $visitor('Other', 'crate::helper::unrelated()'),
            'src/helper.rs' => "pub fn helper() {}\n\npub fn unrelated() {}\n",
            'src/user.rs' => "pub fn make() {\n    {$make}\n}\n",
        ];
        $root = self::scratchPath('knossos-stale-impact-visit');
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

    /**
     * @param list<array<string, mixed>> $dependants
     * @return array<string, array<string, mixed>>
     */
    private static function byName(array $dependants): array
    {
        $rows = [];
        foreach ($dependants as $row) {
            $rows[(string) $row['node']['canonical_name']] = $row;
        }

        return $rows;
    }
}
