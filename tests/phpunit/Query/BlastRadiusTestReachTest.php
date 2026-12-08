<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\BlastRadiusService;
use Knossos\Store\SqliteGraphRepository;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * Whether a ring's component is tested does not depend on how far out the
 * rings stop: a component at the edge of the search is reached by its test
 * however many hops the test stands beyond that edge.
 */
final class BlastRadiusTestReachTest extends KnossosTestCase
{
    /**
     * `App\Checkout` with a chain of dependents C1 (one hop) to C5, D2 (six
     * hops, the last ring hop) calling C5, D1 calling D2, and a test calling
     * D1: the test stands eight hops out, past the rings, yet it exercises
     * every component in them.
     */
    #[Group('query')]
    public function testAComponentWhoseTestStandsPastTheLastRingIsStillTested(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $owner = 'php:file:src/Checkout.php';
        $node = function (string $name, string $path, bool $test = false) use ($repository, $ids, $owner): string {
            $file = StableId::file($ids['project'], $path);
            $repository->saveFile($file, $ids['project'], $path, hash('sha256', $path), 20, 1, 'php', '0.1.0', $ids['scan']);
            $id = StableId::symbol($ids['project'], 'php', 'class', $name);
            $repository->saveNode($id, $ids['project'], 'php', 'class', $name, substr((string) strrchr('\\' . $name, '\\'), 1), null, $file, 1, 10, 'ast', 'certain', [], $owner, $ids['scan']);
            if ($test) {
                $repository->saveClassification(StableId::classification($ids['project'], $id, 'quality.test_module', 'core.test.modules.v1'), $ids['project'], $id, 'quality.test_module', 'derived', 'probable', 'core.test.modules.v1', $file, 1, 10, [], $ids['scan']);
            }
            return $id;
        };
        $calls = function (string $from, string $to, string $at) use ($repository, $ids, $owner): void {
            $repository->saveEdge(StableId::edge($ids['project'], 'calls', $from, $to, $at), $ids['project'], 'calls', $from, $to, null, 1, 1, 'ast', 'certain', [], $owner, $ids['scan']);
        };
        $previous = $ids['checkout'];
        foreach ([1, 2, 3, 4, 5] as $k) {
            $current = $node("App\\C{$k}", "src/C{$k}.php");
            $calls($current, $previous, "src/C{$k}.php:5");
            $previous = $current;
        }
        $d2 = $node('App\\D2', 'src/D2.php');
        $calls($d2, $previous, 'src/D2.php:5');
        $d1 = $node('App\\D1', 'src/D1.php');
        $calls($d1, $d2, 'src/D1.php:5');
        $test = $node('Tests\\ChainTest', 'tests/ChainTest.php', test: true);
        $calls($test, $d1, 'tests/ChainTest.php:5');
        $repository->completeScan($ids['project'], $ids['scan']);

        $rings = (new BlastRadiusService($pdo))->rings('/workspace/fixture-shop', 'App\\Checkout');

        assertSame('ok', $rings['status']);
        [$one, $two, $far] = $rings['rings'];
        assertSame([1, 1], [$one['count'], $one['tested']]);
        assertSame([1, 1], [$two['count'], $two['tested']]);
        // C3, C4, C5 and D2: D1 stands past the last ring hop and is no member.
        assertSame(['App\\C3', 'App\\C4', 'App\\C5', 'App\\D2'], array_column($far['items'], 'canonical_name'));
        assertSame(4, $far['tested']);
        assertSame([['path' => 'tests/ChainTest.php', 'hop' => 8]], $far['tests']['items']);
        // Truncated is the core's: a bound cut the walk. Stopping at the last ring is no cut, though D1 and the
        // test stand past it.
        assertSame([false, []], [$rings['truncated'], $rings['truncation_reasons']]);
    }

    /**
     * A hub's dependents can fill the search before its tests are read: a
     * component whose test the cut-off left unread is still tested, and the
     * ring names that test. `App\Checkout` < C1 < C2 < the test, with room
     * for two dependents: C1 and C2 fit, the test does not.
     */
    #[Group('query')]
    public function testAComponentWhoseTestTheDependentsBoundCutOffIsStillTested(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $owner = 'php:file:src/Checkout.php';
        $node = function (string $name, string $path, bool $test = false) use ($repository, $ids, $owner): string {
            $file = StableId::file($ids['project'], $path);
            $repository->saveFile($file, $ids['project'], $path, hash('sha256', $path), 20, 1, 'php', '0.1.0', $ids['scan']);
            $id = StableId::symbol($ids['project'], 'php', 'class', $name);
            $repository->saveNode($id, $ids['project'], 'php', 'class', $name, substr((string) strrchr('\\' . $name, '\\'), 1), null, $file, 1, 10, 'ast', 'certain', [], $owner, $ids['scan']);
            if ($test) {
                $repository->saveClassification(StableId::classification($ids['project'], $id, 'quality.test_module', 'core.test.modules.v1'), $ids['project'], $id, 'quality.test_module', 'derived', 'probable', 'core.test.modules.v1', $file, 1, 10, [], $ids['scan']);
            }
            return $id;
        };
        $calls = function (string $from, string $to, string $at) use ($repository, $ids, $owner): void {
            $repository->saveEdge(StableId::edge($ids['project'], 'calls', $from, $to, $at), $ids['project'], 'calls', $from, $to, null, 1, 1, 'ast', 'certain', [], $owner, $ids['scan']);
        };
        $c1 = $node('App\\C1', 'src/C1.php');
        $calls($c1, $ids['checkout'], 'src/C1.php:5');
        $c2 = $node('App\\C2', 'src/C2.php');
        $calls($c2, $c1, 'src/C2.php:5');
        $test = $node('Tests\\ChainTest', 'tests/ChainTest.php', test: true);
        $calls($test, $c2, 'tests/ChainTest.php:5');
        $repository->completeScan($ids['project'], $ids['scan']);

        $rings = (new BlastRadiusService($pdo, dependents: 2))->rings('/workspace/fixture-shop', 'App\\Checkout');

        assertSame(true, $rings['truncated']);
        [$one, $two] = $rings['rings'];
        assertSame([1, 1], [$one['count'], $one['tested']]);
        assertSame([1, 1], [$two['count'], $two['tested']]);
        assertSame([true], array_column($two['items'], 'tested'));
        assertSame([['path' => 'tests/ChainTest.php', 'hop' => 3]], $two['tests']['items']);
    }

    /**
     * A test past the last ring reaches only the rings the component it uses
     * depends on. `App\Checkout` < `Tests\Helper` (a test, one hop) < E2 <
     * ... < E6 < `Tests\FarTest` (eight hops), and `App\Direct` one hop out
     * on its own: the far test reaches rings two and three through the
     * helper's chain, never `App\Direct` in ring one.
     */
    #[Group('query')]
    public function testATestPastTheLastRingCountsOnlyForTheRingsItReaches(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $owner = 'php:file:src/Checkout.php';
        $node = function (string $name, string $path, bool $test = false) use ($repository, $ids, $owner): string {
            $file = StableId::file($ids['project'], $path);
            $repository->saveFile($file, $ids['project'], $path, hash('sha256', $path), 20, 1, 'php', '0.1.0', $ids['scan']);
            $id = StableId::symbol($ids['project'], 'php', 'class', $name);
            $repository->saveNode($id, $ids['project'], 'php', 'class', $name, substr((string) strrchr('\\' . $name, '\\'), 1), null, $file, 1, 10, 'ast', 'certain', [], $owner, $ids['scan']);
            if ($test) {
                $repository->saveClassification(StableId::classification($ids['project'], $id, 'quality.test_module', 'core.test.modules.v1'), $ids['project'], $id, 'quality.test_module', 'derived', 'probable', 'core.test.modules.v1', $file, 1, 10, [], $ids['scan']);
            }
            return $id;
        };
        $calls = function (string $from, string $to, string $at) use ($repository, $ids, $owner): void {
            $repository->saveEdge(StableId::edge($ids['project'], 'calls', $from, $to, $at), $ids['project'], 'calls', $from, $to, null, 1, 1, 'ast', 'certain', [], $owner, $ids['scan']);
        };
        $calls($node('App\\Direct', 'src/Direct.php'), $ids['checkout'], 'src/Direct.php:5');
        $previous = $node('Tests\\Helper', 'tests/Helper.php', test: true);
        $calls($previous, $ids['checkout'], 'tests/Helper.php:5');
        foreach ([2, 3, 4, 5, 6] as $k) {
            $current = $node("App\\E{$k}", "src/E{$k}.php");
            $calls($current, $previous, "src/E{$k}.php:5");
            $previous = $current;
        }
        $mid = $node('App\\E7', 'src/E7.php');
        $calls($mid, $previous, 'src/E7.php:5');
        $calls($node('Tests\\FarTest', 'tests/FarTest.php', test: true), $mid, 'tests/FarTest.php:5');
        $repository->completeScan($ids['project'], $ids['scan']);

        $rings = (new BlastRadiusService($pdo))->rings('/workspace/fixture-shop', 'App\\Checkout');

        [$one, $two, $far] = $rings['rings'];
        assertSame(['App\\Direct'], array_column($one['items'], 'canonical_name'));
        assertSame([0, []], [$one['tested'], $one['tests']['items']]);
        assertSame([['path' => 'tests/FarTest.php', 'hop' => 8]], $two['tests']['items']);
        assertSame([['path' => 'tests/FarTest.php', 'hop' => 8]], $far['tests']['items']);
    }

    /**
     * When the tests' own searches run out of time, a member they never
     * reached is not known to be untested: the rings say the tests were
     * searched only in part. The chain of the first case, with no time for
     * those searches; given time, they are searched in full.
     */
    #[Group('query')]
    public function testRingsSayTheTestsWereSearchedInPartWhenTheirSearchRanOutOfTime(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $owner = 'php:file:src/Checkout.php';
        $node = function (string $name, string $path, bool $test = false) use ($repository, $ids, $owner): string {
            $file = StableId::file($ids['project'], $path);
            $repository->saveFile($file, $ids['project'], $path, hash('sha256', $path), 20, 1, 'php', '0.1.0', $ids['scan']);
            $id = StableId::symbol($ids['project'], 'php', 'class', $name);
            $repository->saveNode($id, $ids['project'], 'php', 'class', $name, substr((string) strrchr('\\' . $name, '\\'), 1), null, $file, 1, 10, 'ast', 'certain', [], $owner, $ids['scan']);
            if ($test) {
                $repository->saveClassification(StableId::classification($ids['project'], $id, 'quality.test_module', 'core.test.modules.v1'), $ids['project'], $id, 'quality.test_module', 'derived', 'probable', 'core.test.modules.v1', $file, 1, 10, [], $ids['scan']);
            }
            return $id;
        };
        $calls = function (string $from, string $to, string $at) use ($repository, $ids, $owner): void {
            $repository->saveEdge(StableId::edge($ids['project'], 'calls', $from, $to, $at), $ids['project'], 'calls', $from, $to, null, 1, 1, 'ast', 'certain', [], $owner, $ids['scan']);
        };
        $previous = $ids['checkout'];
        foreach ([1, 2, 3, 4, 5, 6] as $k) {
            $current = $node("App\\C{$k}", "src/C{$k}.php");
            $calls($current, $previous, "src/C{$k}.php:5");
            $previous = $current;
        }
        $far = $node('App\\D1', 'src/D1.php');
        $calls($far, $previous, 'src/D1.php:5');
        $calls($node('Tests\\ChainTest', 'tests/ChainTest.php', test: true), $far, 'tests/ChainTest.php:5');
        $repository->completeScan($ids['project'], $ids['scan']);

        $hurried = (new BlastRadiusService($pdo, testSearchMs: 0))->rings('/workspace/fixture-shop', 'App\\Checkout');
        $patient = (new BlastRadiusService($pdo))->rings('/workspace/fixture-shop', 'App\\Checkout');

        assertSame([false, true], [$hurried['truncated'], $hurried['tests_partial']]);
        assertSame([0, 0, 0], array_column($hurried['rings'], 'tested'));
        assertSame([false, [1, 1, 4]], [$patient['tests_partial'], array_column($patient['rings'], 'tested')]);
    }

    /**
     * A test calls what a module holds, never the module: a module is
     * tested when something it contains is. `App\Orders` (a module) imports
     * `App\Checkout` and contains `App\Orders\Place`, which calls it and
     * which a test calls; `App\Idle`, a module that imports it too, holds
     * nothing a test reaches.
     */
    #[Group('query')]
    public function testAModuleIsTestedWhenSomethingItContainsIs(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $owner = 'php:file:src/Checkout.php';
        $node = function (string $name, string $path, string $kind = 'class', bool $test = false) use ($repository, $ids, $owner): string {
            $file = StableId::file($ids['project'], $path);
            $repository->saveFile($file, $ids['project'], $path, hash('sha256', $path), 20, 1, 'php', '0.1.0', $ids['scan']);
            $id = StableId::symbol($ids['project'], 'php', $kind, $name);
            $repository->saveNode($id, $ids['project'], 'php', $kind, $name, substr((string) strrchr('\\' . $name, '\\'), 1), null, $file, 1, 10, 'ast', 'certain', [], $owner, $ids['scan']);
            if ($test) {
                $repository->saveClassification(StableId::classification($ids['project'], $id, 'quality.test_module', 'core.test.modules.v1'), $ids['project'], $id, 'quality.test_module', 'derived', 'probable', 'core.test.modules.v1', $file, 1, 10, [], $ids['scan']);
            }
            return $id;
        };
        $edge = function (string $kind, string $from, string $to, string $at) use ($repository, $ids, $owner): void {
            $repository->saveEdge(StableId::edge($ids['project'], $kind, $from, $to, $at), $ids['project'], $kind, $from, $to, null, 1, 1, 'ast', 'certain', [], $owner, $ids['scan']);
        };
        $orders = $node('App\\Orders', 'src/Orders.php', 'module');
        $edge('imports', $orders, $ids['checkout'], 'src/Orders.php:3');
        $place = $node('App\\Orders\\Place', 'src/Orders.php');
        $edge('contains', $orders, $place, 'src/Orders.php:5');
        $edge('calls', $place, $ids['checkout'], 'src/Orders.php:7');
        $edge('calls', $node('Tests\\PlaceTest', 'tests/PlaceTest.php', test: true), $place, 'tests/PlaceTest.php:5');
        $edge('imports', $node('App\\Idle', 'src/Idle.php', 'module'), $ids['checkout'], 'src/Idle.php:3');
        $repository->completeScan($ids['project'], $ids['scan']);

        $rings = (new BlastRadiusService($pdo))->rings('/workspace/fixture-shop', 'App\\Checkout');

        [$one] = $rings['rings'];
        assertSame([3, 2], [$one['count'], $one['tested']]);
        assertSame(['App\\Idle' => false, 'App\\Orders' => true, 'App\\Orders\\Place' => true], array_column($one['items'], 'tested', 'canonical_name'));
    }

    /**
     * A module is tested through a module it contains: `App\Shop` holds
     * `App\Shop\Orders`, which holds the tested `App\Shop\Orders\Place`, and
     * both modules import `App\Checkout`, so both stand in ring one.
     */
    #[Group('query')]
    public function testAModuleIsTestedThroughAModuleItContains(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        [$node, $edge] = $this->builders($repository, $ids);
        $shop = $node('App\\Shop', 'src/Shop.php', 'module');
        $orders = $node('App\\Shop\\Orders', 'src/Shop/Orders.php', 'module');
        $place = $node('App\\Shop\\Orders\\Place', 'src/Shop/Orders.php');
        $edge('contains', $shop, $orders, 'src/Shop.php:3');
        $edge('contains', $orders, $place, 'src/Shop/Orders.php:5');
        $edge('imports', $shop, $ids['checkout'], 'src/Shop.php:2');
        $edge('imports', $orders, $ids['checkout'], 'src/Shop/Orders.php:2');
        $edge('calls', $place, $ids['checkout'], 'src/Shop/Orders.php:7');
        $edge('calls', $node('Tests\\PlaceTest', 'tests/PlaceTest.php', 'class', true), $place, 'tests/PlaceTest.php:5');
        $repository->completeScan($ids['project'], $ids['scan']);

        [$one] = (new BlastRadiusService($pdo))->rings('/workspace/fixture-shop', 'App\\Checkout')['rings'];

        assertSame([3, 3], [$one['count'], $one['tested']]);
    }

    /**
     * A ring that holds a module tested through what it contains names the
     * test that makes it so. `App\Orders` imports `App\Rates`, which calls
     * `App\Checkout`, so it stands two hops out; it contains
     * `App\Orders\Place`, one hop out, which a test calls.
     */
    #[Group('query')]
    public function testARingNamesTheTestOfWhatItsModuleContains(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        [$node, $edge] = $this->builders($repository, $ids);
        $rates = $node('App\\Rates', 'src/Rates.php');
        $edge('calls', $rates, $ids['checkout'], 'src/Rates.php:5');
        $orders = $node('App\\Orders', 'src/Orders.php', 'module');
        $edge('imports', $orders, $rates, 'src/Orders.php:3');
        $place = $node('App\\Orders\\Place', 'src/Orders.php');
        $edge('contains', $orders, $place, 'src/Orders.php:5');
        $edge('calls', $place, $ids['checkout'], 'src/Orders.php:7');
        $edge('calls', $node('Tests\\PlaceTest', 'tests/PlaceTest.php', 'class', true), $place, 'tests/PlaceTest.php:5');
        $repository->completeScan($ids['project'], $ids['scan']);

        [, $two] = (new BlastRadiusService($pdo))->rings('/workspace/fixture-shop', 'App\\Checkout')['rings'];

        assertSame(['App\\Orders'], array_column($two['items'], 'canonical_name'));
        assertSame(1, $two['tested']);
        assertSame([['path' => 'tests/PlaceTest.php', 'hop' => 2]], $two['tests']['items']);
    }

    /**
     * A module tested through what it holds outside the walk: `App\Orders`
     * imports `App\Checkout`, and holds `App\Orders\Refund`, which does not
     * depend on it and which a test calls. The ring names that test.
     */
    #[Group('query')]
    public function testAModuleIsTestedThroughWhatItHoldsOutsideTheWalk(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        [$node, $edge] = $this->builders($repository, $ids);
        $orders = $node('App\\Orders', 'src/Orders.php', 'module');
        $edge('imports', $orders, $ids['checkout'], 'src/Orders.php:3');
        $refund = $node('App\\Orders\\Refund', 'src/Orders.php');
        $edge('contains', $orders, $refund, 'src/Orders.php:5');
        $edge('calls', $node('Tests\\RefundTest', 'tests/RefundTest.php', 'class', true), $refund, 'tests/RefundTest.php:5');
        $repository->completeScan($ids['project'], $ids['scan']);

        $rings = (new BlastRadiusService($pdo))->rings('/workspace/fixture-shop', 'App\\Checkout');

        [$one] = $rings['rings'];
        assertSame([1, 1], [$one['count'], $one['tested']]);
        assertSame([['path' => 'tests/RefundTest.php', 'hop' => 2]], $one['tests']['items']);
        assertSame(false, $rings['tests_partial']);
    }

    /**
     * The node and edge builders the module cases share: a node of a kind in
     * its own file, a test when asked, and an edge of a kind between two.
     *
     * @param array<string, string> $ids
     * @return array{0: \Closure(string, string, string=, bool=): string, 1: \Closure(string, string, string, string): void}
     */
    private function builders(SqliteGraphRepository $repository, array $ids): array
    {
        $owner = 'php:file:src/Checkout.php';
        $node = function (string $name, string $path, string $kind = 'class', bool $test = false) use ($repository, $ids, $owner): string {
            $file = StableId::file($ids['project'], $path);
            $repository->saveFile($file, $ids['project'], $path, hash('sha256', $path), 20, 1, 'php', '0.1.0', $ids['scan']);
            $id = StableId::symbol($ids['project'], 'php', $kind, $name);
            $repository->saveNode($id, $ids['project'], 'php', $kind, $name, substr((string) strrchr('\\' . $name, '\\'), 1), null, $file, 1, 10, 'ast', 'certain', [], $owner, $ids['scan']);
            if ($test) {
                $repository->saveClassification(StableId::classification($ids['project'], $id, 'quality.test_module', 'core.test.modules.v1'), $ids['project'], $id, 'quality.test_module', 'derived', 'probable', 'core.test.modules.v1', $file, 1, 10, [], $ids['scan']);
            }
            return $id;
        };
        $edge = function (string $kind, string $from, string $to, string $at) use ($repository, $ids, $owner): void {
            $repository->saveEdge(StableId::edge($ids['project'], $kind, $from, $to, $at), $ids['project'], $kind, $from, $to, null, 1, 1, 'ast', 'certain', [], $owner, $ids['scan']);
        };

        return [$node, $edge];
    }
}
