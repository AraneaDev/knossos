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
 * re-export facade. Both now read one definition ({@see \Knossos\Query\ReExportFacades}),
 * dependency_cycles' own: a parent and its child are never one cycle by
 * their imports of each other, and a cycle between siblings still is. The
 * gate names each new cycle's members.
 */
final class GateCycleAgreementTest extends KnossosTestCase
{
    /**
     * The #558 shape, scanned by the Rust worker: a parent that re-exports
     * and uses its child's alias while the child imports the parent's type.
     * Both tools agree it is no cycle; kept facades, it is one.
     */
    #[Group('query')]
    public function testTheParentAndChildModulesOf558AreNoCycleInEither(): void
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
            // The #558 shape: the parent re-exports and uses the child's alias.
            file_put_contents($root . '/src/visit/declarations.rs', sprintf($parent, "pub use closures::{ClosureInputs};\n"));
            file_put_contents($root . '/src/visit/declarations/closures.rs', sprintf($child, 'Declarations', $alias));
            $projectId = $scans->scan($root, new ScanOptions(mode: 'full'))->projectId;
            $services = ArchitectureQueryService::forDatabase($pdo)->services();

            $gate = $services->gateQueries->qualityGate($projectId, $baseline, ['new_cycles' => 0])->data;

            self::assertSame([0, []], [$gate['metrics']['new_cycles'], $gate['new_cycle_members']]);
            self::assertSame([], $services->cycleQueries->dependencyCycles($projectId)->data['cycles']);
            self::assertSame(
                [['crate::visit::declarations', 'crate::visit::declarations::closures']],
                self::cycleNames($services->cycleQueries->dependencyCycles($projectId, includeFacades: true)->data['cycles']),
                'The two imports are there; they are what the definition leaves out.',
            );
        } finally {
            unset($pdo, $scans);
            $this->removeTempTree($root);
        }
    }

    /**
     * The common idiom, scanned by the Rust worker: a parent with an item of
     * its own re-exports one child (`pub use a::X;`) while a child imports a
     * sibling and the parent's item through `super`. No cycle in either. Once
     * the siblings import each other, that cycle is listed, on its own, by
     * both, and the gate names it.
     */
    #[Group('query')]
    public function testAParentWithItsOwnItemsIsAFacadeAndASiblingCycleStandsAlone(): void
    {
        if (!is_file(self::rustWorkerBinary())) {
            self::markTestSkipped('The Rust worker binary is not built.');
        }
        $root = self::scratchPath('knossos-stale-gate-cycle-idiom');
        mkdir($root . '/src/engine', 0o700, true);
        file_put_contents($root . '/Cargo.toml', "[package]\nname = \"idiom\"\nversion = \"0.1.0\"\n");
        file_put_contents($root . '/src/main.rs', "mod engine;\n\nfn main() {\n    let _ = engine::X;\n    let _ = engine::Own;\n}\n");
        file_put_contents($root . '/src/engine.rs', "mod a;\nmod b;\n\npub use a::X;\n\npub struct Own;\n");
        file_put_contents($root . '/src/engine/b.rs', "use super::Own;\n\npub struct Y;\n\npub fn own() -> Own {\n    Own\n}\n");
        $a = "use super::b::Y;\n\npub struct X;\n\npub fn y() -> Y {\n    Y\n}\n";
        file_put_contents($root . '/src/engine/a.rs', $a);
        $pdo = $this->freshTestDatabase();
        try {
            $scans = new ProjectScanService($pdo, self::repositoryRoot(), [$root]);
            $baseline = $scans->scan($root, new ScanOptions(mode: 'full'));
            $services = ArchitectureQueryService::forDatabase($pdo)->services();
            self::assertSame([], $services->cycleQueries->dependencyCycles($baseline->projectId)->data['cycles'], 'The idiom is no cycle.');

            file_put_contents($root . '/src/engine/b.rs', "use super::Own;\nuse super::a::X;\n\npub struct Y;\n\npub fn own() -> (Own, X) {\n    (Own, X)\n}\n");
            $scans->scan($root, new ScanOptions(mode: 'full'));
            $gate = $services->gateQueries->qualityGate($baseline->projectId, $baseline->snapshotId, ['new_cycles' => 0])->data;
            $cycles = $services->cycleQueries->dependencyCycles($baseline->projectId)->data['cycles'];

            $siblings = [['crate::engine::a', 'crate::engine::b']];
            self::assertSame(1, $gate['metrics']['new_cycles']);
            self::assertSame($siblings, self::gateNames($gate));
            self::assertSame($siblings, self::cycleNames($cycles), 'dependency_cycles lists the cycle the gate counts, and only it.');
        } finally {
            unset($pdo, $scans);
            $this->removeTempTree($root);
        }
    }

    /**
     * Two Python modules that import each other, one of them only inside a
     * function: that import runs when the function is called, not when the
     * module loads, so there is no load-time cycle. Neither tool counts one;
     * asked to keep deferred imports, dependency_cycles lists it.
     */
    #[Group('query')]
    public function testAPythonCycleClosedOnlyByAFunctionScopedImportIsNoCycleInEither(): void
    {
        $root = self::scratchPath('knossos-stale-gate-cycle-deferred');
        mkdir($root . '/app', 0o700, true);
        file_put_contents($root . '/app/__init__.py', '');
        file_put_contents($root . '/app/a.py', "def run():\n    return 1\n");
        file_put_contents($root . '/app/b.py', "from app import a\n\n\ndef go():\n    return a.run()\n");
        $pdo = $this->freshTestDatabase();
        try {
            $scans = new ProjectScanService($pdo, self::repositoryRoot(), [$root]);
            $baseline = $scans->scan($root, new ScanOptions(mode: 'full'));
            file_put_contents($root . '/app/a.py', "def run():\n    from app import b\n\n    return b\n");
            $scans->scan($root, new ScanOptions(mode: 'full'));
            $services = ArchitectureQueryService::forDatabase($pdo)->services();

            $gate = $services->gateQueries->qualityGate($baseline->projectId, $baseline->snapshotId, ['new_cycles' => 0])->data;
            $default = $services->cycleQueries->dependencyCycles($baseline->projectId, edgeKinds: ['imports'])->data;

            self::assertSame([0, []], [$gate['metrics']['new_cycles'], $gate['new_cycle_members']]);
            self::assertSame([[], 1], [$default['cycles'], $default['bounds']['deferred_imports_ignored']]);
            $kept = $services->cycleQueries->dependencyCycles($baseline->projectId, edgeKinds: ['imports'], includeDeferredImports: true)->data;
            self::assertSame([['app.a', 'app.b']], self::cycleNames($kept['cycles']));
            self::assertSame(0, $kept['bounds']['deferred_imports_ignored']);
        } finally {
            unset($pdo, $scans);
            $this->removeTempTree($root);
        }
    }

    /**
     * A string that happens to spell a method's name is only a guess that
     * something resolves it at runtime, so `is_ready` comparing with
     * `"ready"` does not depend on `Checks.ready`, which calls it.
     */
    #[Group('query')]
    public function testACycleClosedOnlyByAStringSpellingANameIsNoCycleInEither(): void
    {
        $root = self::scratchPath('knossos-stale-gate-cycle-name-string');
        mkdir($root . '/app', 0o700, true);
        file_put_contents($root . '/app/__init__.py', '');
        $module = "class Checks:\n    def ready(self, word):\n        return is_ready(word)\n\n\ndef is_ready(word):\n    return %s\n";
        file_put_contents($root . '/app/checks.py', sprintf($module, 'bool(word)'));
        $pdo = $this->freshTestDatabase();
        try {
            $scans = new ProjectScanService($pdo, self::repositoryRoot(), [$root]);
            $baseline = $scans->scan($root, new ScanOptions(mode: 'full'));
            $services = ArchitectureQueryService::forDatabase($pdo)->services();
            $newCycles = static fn(): int => $services->gateQueries->qualityGate($baseline->projectId, $baseline->snapshotId, ['new_cycles' => 0])->data['metrics']['new_cycles'];

            file_put_contents($root . '/app/checks.py', sprintf($module, 'word == "ready"'));
            $scans->scan($root, new ScanOptions(mode: 'full'));
            self::assertSame(1, (int) $pdo->query("SELECT count(*) FROM edges WHERE attributes_json LIKE '%name_string%'")->fetchColumn());
            self::assertSame([], $services->cycleQueries->dependencyCycles($baseline->projectId)->data['cycles']);
            self::assertSame(0, $newCycles());

            // A real use beside the string makes the dependency, and the cycle, real.
            file_put_contents($root . '/app/checks.py', sprintf($module, 'word == "ready" or Checks.ready'));
            $scans->scan($root, new ScanOptions(mode: 'full'));
            self::assertCount(1, $services->cycleQueries->dependencyCycles($baseline->projectId)->data['cycles']);
            self::assertSame(1, $newCycles());
        } finally {
            unset($pdo, $scans);
            $this->removeTempTree($root);
        }
    }

    /** A cycle the baseline already had is not new, and the gate names no member. */
    #[Group('query')]
    public function testACycleTheBaselineHadIsNotNew(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $this->siblingPair($repository, $ids, $ids['scan']);
        $next = $this->nextScan($repository, $ids);
        $repository->completeScan($ids['project'], $next);
        $services = ArchitectureQueryService::forDatabase($pdo)->services();

        $gate = $services->gateQueries->qualityGate($ids['project'], $ids['scan'], ['new_cycles' => 0])->data;

        self::assertSame([0, true, []], [$gate['metrics']['new_cycles'], $gate['passed'], $gate['new_cycle_members']]);
        self::assertSame([['crate::engine::a', 'crate::engine::b']], self::cycleNames($services->cycleQueries->dependencyCycles($ids['project'])->data['cycles']));
    }

    /** Without --json, a failed gate names each new cycle under its one-line summary. */
    #[Group('cli')]
    public function testTheCliTextNamesEachNewCycle(): void
    {
        $path = self::scratchPath('knossos-gate-cycle-text') . '.sqlite';
        $budgets = self::scratchPath('knossos-gate-cycle-budgets') . '.json';
        file_put_contents($budgets, '{"new_cycles": 0}');
        try {
            $pdo = \Knossos\Store\SqliteConnection::open($path);
            (new \Knossos\Store\MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();
            [, $repository, $ids] = $this->storeFixture(pdo: $pdo);
            $next = $this->nextScan($repository, $ids);
            $this->siblingPair($repository, $ids, $next);
            $repository->completeScan($ids['project'], $next);
            unset($pdo, $repository);
            $context = new \Knossos\Cli\CliCommandContext(new \Knossos\Cli\CliOptionParser(), new \Knossos\Cli\CliInputLoader(), new \Knossos\Runtime\RuntimeFactory(self::repositoryRoot()), $path);

            ob_start();
            try {
                $status = (new \Knossos\Cli\Command\QueryCommand())->run('quality-gate', [$ids['project'], $ids['scan']], ['budgets' => [$budgets]], $context);
            } finally {
                $output = (string) ob_get_clean();
            }

            self::assertNotSame(0, $status);
            self::assertStringStartsWith('Snapshot only (unverified). Architecture quality budgets failed.', $output);
            self::assertStringContainsString("New cycle of 2: crate::engine::a (src/Checkout.php:1), crate::engine::b (src/Checkout.php:1)\n", $output);
        } finally {
            @unlink($path);
            @unlink($budgets);
        }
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
     * Sibling modules `crate::engine::a` and `crate::engine::b` importing each
     * other, under a parent that declares an item of its own and imports both.
     *
     * @param array<string, string> $ids
     */
    private function siblingPair(GraphRepository $repository, array $ids, string $scan): void
    {
        $project = $ids['project'];
        $n = [];
        foreach (['crate::engine', 'crate::engine::a', 'crate::engine::b'] as $name) {
            $n[$name] = StableId::symbol($project, 'rust', 'module', $name);
            $repository->saveNode($n[$name], $project, 'rust', 'module', $name, $name, null, $ids['file'], 1, 1, 'ast', 'certain', [], 'rust:file:' . $name, $scan);
        }
        $own = StableId::symbol($project, 'rust', 'class', 'crate::engine::Own');
        $repository->saveNode($own, $project, 'rust', 'class', 'crate::engine::Own', 'Own', null, $ids['file'], 2, 4, 'ast', 'certain', [], 'rust:file:crate::engine', $scan);
        $this->edge($repository, $ids, $scan, 'contains', $n['crate::engine'], $own);
        foreach (['crate::engine::a', 'crate::engine::b'] as $child) {
            $this->edge($repository, $ids, $scan, 'contains', $n['crate::engine'], $n[$child]);
            $this->edge($repository, $ids, $scan, 'imports', $n['crate::engine'], $n[$child]);
            $this->edge($repository, $ids, $scan, 'imports', $n[$child], $n['crate::engine']);
        }
        $this->edge($repository, $ids, $scan, 'imports', $n['crate::engine::a'], $n['crate::engine::b']);
        $this->edge($repository, $ids, $scan, 'imports', $n['crate::engine::b'], $n['crate::engine::a']);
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
