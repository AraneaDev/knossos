<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Scan\ProjectScanService;
use Knossos\Scan\ScanOptions;
use Knossos\Store\GraphRepository;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * On #558 the quality gate failed with `new_cycles 1` while
 * `dependency_cycles` on the same database reported no cycle at all, and the
 * gate said only the count. The gate kept every edge a module and its
 * ancestor import each other by, which `dependency_cycles` leaves out as a
 * re-export facade. Both now read one definition ({@see \Knossos\Query\ReExportFacades}):
 * a facade is a module that declares nothing of its own, so a parent that
 * declares a type its child implements, and uses a type from that child, is
 * in a cycle with it in both, and the gate names the members.
 */
final class GateCycleAgreementTest extends KnossosTestCase
{
    /** The #558 shape, scanned by the Rust worker: both tools find the cycle, and the gate names it. */
    #[Group('query')]
    public function testTheParentAndChildModuleCycleOf558IsOneCycleInBothAndNamed(): void
    {
        if (!is_file(self::rustWorkerBinary())) {
            self::markTestSkipped('The Rust worker binary is not built.');
        }
        $root = self::scratchPath('knossos-stale-gate-cycle-558');
        mkdir($root . '/src/visit/declarations', 0o700, true);
        file_put_contents($root . '/Cargo.toml', "[package]\nname = \"gatecycle\"\nversion = \"0.1.0\"\n");
        file_put_contents($root . '/src/main.rs', "mod visit;\n\nfn main() {\n    visit::declarations::Declarations::default().record();\n}\n");
        file_put_contents($root . '/src/visit.rs', "pub mod declarations;\n");
        $parent = "mod closures;\n\n%s\n#[derive(Default)]\npub struct Declarations {\n    pub closures: ClosureInputs,\n}\n";
        $child = "use super::{%s};\n\n%s\nimpl Declarations {\n    pub fn record(&self) {}\n}\n";
        $alias = "pub type ClosureInputs = Vec<usize>;\n";
        // The baseline: the alias declared in the parent, as e997b4d9 left it.
        file_put_contents($root . '/src/visit/declarations.rs', sprintf($parent, $alias));
        file_put_contents($root . '/src/visit/declarations/closures.rs', sprintf($child, 'ClosureInputs, Declarations', ''));
        $pdo = $this->freshTestDatabase();
        try {
            $scans = new ProjectScanService($pdo, self::repositoryRoot(), [$root]);
            $baseline = $scans->scan($root, new ScanOptions(mode: 'full'))->snapshotId;
            // The cycling shape: the parent re-exports and uses the child's alias.
            file_put_contents($root . '/src/visit/declarations.rs', sprintf($parent, "pub use closures::{ClosureInputs};\n"));
            file_put_contents($root . '/src/visit/declarations/closures.rs', sprintf($child, 'Declarations', $alias));
            $projectId = $scans->scan($root, new ScanOptions(mode: 'full'))->projectId;
            $services = ArchitectureQueryService::forDatabase($pdo)->services();

            $gate = $services->gateQueries->qualityGate($projectId, $baseline, ['new_cycles' => 0])->data;
            $cycles = $services->cycleQueries->dependencyCycles($projectId)->data['cycles'];

            $expected = ['crate::visit::declarations', 'crate::visit::declarations::closures'];
            self::assertSame(1, $gate['metrics']['new_cycles']);
            self::assertSame([$expected], self::gateNames($gate));
            self::assertSame([$expected], self::cycleNames($cycles), 'dependency_cycles lists the cycle the gate counts.');
        } finally {
            unset($pdo, $scans);
            $this->removeTempTree($root);
        }
    }

    /**
     * A parent that declares nothing of its own, only re-exporting its
     * children while they import shared items back through it, is the
     * idiomatic facade: no cycle in either tool. A parent that declares an
     * item of its own is no facade, and its import cycle with a child is one
     * cycle in both.
     */
    #[Group('query')]
    public function testBothToolsAgreeOnWhichModuleIsAFacade(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $next = $this->nextScan($repository, $ids);
        $this->modulePair($repository, $ids, $next, 'crate::facade', 'crate::facade::child', ownItem: false);
        $this->modulePair($repository, $ids, $next, 'crate::owner', 'crate::owner::child', ownItem: true);
        $repository->completeScan($ids['project'], $next);
        $services = ArchitectureQueryService::forDatabase($pdo)->services();

        $gate = $services->gateQueries->qualityGate($ids['project'], $ids['scan'], ['new_cycles' => 0])->data;
        $cycles = $services->cycleQueries->dependencyCycles($ids['project'])->data;

        self::assertSame([['crate::owner', 'crate::owner::child']], self::gateNames($gate));
        self::assertSame(self::gateNames($gate), self::cycleNames($cycles['cycles']));
        self::assertSame(2, $cycles['bounds']['facade_edges_ignored'], 'Only the pure facade\'s two imports are left out.');
    }

    /** A cycle the baseline already had is not new, and the gate names no member. */
    #[Group('query')]
    public function testACycleTheBaselineHadIsNotNew(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $this->modulePair($repository, $ids, $ids['scan'], 'crate::owner', 'crate::owner::child', ownItem: true);
        $next = $this->nextScan($repository, $ids);
        $repository->completeScan($ids['project'], $next);
        $services = ArchitectureQueryService::forDatabase($pdo)->services();

        $gate = $services->gateQueries->qualityGate($ids['project'], $ids['scan'], ['new_cycles' => 0])->data;

        self::assertSame([0, true, []], [$gate['metrics']['new_cycles'], $gate['passed'], $gate['new_cycle_members']]);
        self::assertSame([['crate::owner', 'crate::owner::child']], self::cycleNames($services->cycleQueries->dependencyCycles($ids['project'])->data['cycles']));
    }

    /** A self-loop and a recursion inside one type stay out of both. */
    #[Group('query')]
    public function testASelfLoopAndAOneTypeRecursionStayOutOfBoth(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $next = $this->nextScan($repository, $ids);
        $project = $ids['project'];
        $node = function (string $kind, string $name) use ($repository, $ids, $next, $project): string {
            $id = StableId::symbol($project, 'php', $kind, $name);
            $repository->saveNode($id, $project, 'php', $kind, $name, $name, null, $ids['file'], 1, 9, 'ast', 'certain', [], 'php:file:src/Walk.php', $next);

            return $id;
        };
        $walk = $node('class', 'App\\Walk');
        $item = $node('method', 'App\\Walk::item');
        $items = $node('method', 'App\\Walk::items');
        $recurse = $node('function', 'App\\recurse');
        $this->edge($repository, $ids, $next, 'contains', $walk, $item);
        $this->edge($repository, $ids, $next, 'contains', $walk, $items);
        $this->edge($repository, $ids, $next, 'calls', $item, $items);
        $this->edge($repository, $ids, $next, 'calls', $items, $item);
        $this->edge($repository, $ids, $next, 'calls', $recurse, $recurse);
        $repository->completeScan($project, $next);
        $services = ArchitectureQueryService::forDatabase($pdo)->services();

        $gate = $services->gateQueries->qualityGate($project, $ids['scan'], ['new_cycles' => 0])->data;

        self::assertSame([0, []], [$gate['metrics']['new_cycles'], $gate['new_cycle_members']]);
        self::assertSame([], $services->cycleQueries->dependencyCycles($project)->data['cycles']);
    }

    /**
     * Two modules importing each other, the child contained by the parent;
     * with `$ownItem`, the parent also declares a struct of its own.
     *
     * @param array<string, string> $ids
     * @return array<string, string>
     */
    private function modulePair(GraphRepository $repository, array $ids, string $scan, string $parent, string $child, bool $ownItem): array
    {
        $project = $ids['project'];
        $n = [];
        foreach ([$parent, $child] as $name) {
            $n[$name] = StableId::symbol($project, 'rust', 'module', $name);
            $repository->saveNode($n[$name], $project, 'rust', 'module', $name, $name, null, $ids['file'], 1, 1, 'ast', 'certain', [], 'rust:file:' . $name, $scan);
        }
        $this->edge($repository, $ids, $scan, 'contains', $n[$parent], $n[$child]);
        if ($ownItem) {
            $n['item'] = StableId::symbol($project, 'rust', 'class', $parent . '::Owned');
            $repository->saveNode($n['item'], $project, 'rust', 'class', $parent . '::Owned', 'Owned', null, $ids['file'], 2, 4, 'ast', 'certain', [], 'rust:file:' . $parent, $scan);
            $this->edge($repository, $ids, $scan, 'contains', $n[$parent], $n['item']);
        }
        $this->edge($repository, $ids, $scan, 'imports', $n[$parent], $n[$child]);
        $this->edge($repository, $ids, $scan, 'imports', $n[$child], $n[$parent]);

        return $n;
    }

    /** @param array<string, string> $ids */
    private function edge(GraphRepository $repository, array $ids, string $scan, string $kind, string $source, string $target): void
    {
        $repository->saveEdge(StableId::edge($ids['project'], $kind, $source, $target, 'agree'), $ids['project'], $kind, $source, $target, $ids['file'], 1, 1, 'ast', 'certain', [], 'php:file:src/Cycle.php', $scan);
    }

    /**
     * Complete and archive the fixture's scan as the baseline, and open the next one.
     *
     * @param array<string, string> $ids
     */
    private function nextScan(GraphRepository $repository, array $ids): string
    {
        $repository->completeScan($ids['project'], $ids['scan']);
        $repository->archiveActiveSnapshot($ids['project'], hash('sha256', '{}'), 5);
        $next = StableId::scan($ids['project'], 'scan-2');
        $repository->createScan($next, $ids['project'], 'incremental', hash('sha256', 'scanner-set'));

        return $next;
    }

    /**
     * Each new cycle the gate names, by its members' canonical names.
     *
     * @param array<string, mixed> $gate
     * @return list<list<string>>
     */
    private static function gateNames(array $gate): array
    {
        return array_map(static fn(array $cycle): array => array_column($cycle['members'], 'canonical_name'), $gate['new_cycle_members'] ?? []);
    }

    /**
     * Each cycle dependency_cycles lists, by its members' canonical names, sorted.
     *
     * @param list<array<string, mixed>> $cycles
     * @return list<list<string>>
     */
    private static function cycleNames(array $cycles): array
    {
        return array_map(static function (array $cycle): array {
            $names = array_column($cycle['members'], 'canonical_name');
            sort($names);

            return $names;
        }, $cycles);
    }
}
