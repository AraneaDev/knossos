<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The quick list of files and components no test reaches through the graph:
 * where a change would go out with nothing checking it.
 */
final class UntestedQueryTest extends KnossosTestCase
{
    /** @var array<string, string> */
    private const FILES = [
        'src/Cart.php' => "<?php\nnamespace App;\nfinal class Cart\n{\n    public function total(): int { return (new Tax())->rate() + (new Rounder(2))->round(); }\n    public function forgotten(): void {}\n}\n",
        'src/Tax.php' => "<?php\nnamespace App;\nfinal class Tax\n{\n    public function rate(): int { return 21; }\n}\n",
        'src/Rounder.php' => "<?php\nnamespace App;\nfinal class Rounder\n{\n    public function __construct(private int \$digits) {}\n    public function round(): int { return \$this->digits; }\n}\n",
        'src/Shipping.php' => "<?php\nnamespace App;\ninterface Shipping\n{\n    public function cost(): int;\n}\n",
        'src/PostNL.php' => "<?php\nnamespace App;\nfinal class PostNL implements Shipping\n{\n    public function cost(): int { return 7; }\n}\n",
        'src/Quote.php' => "<?php\nnamespace App;\nfinal class Quote\n{\n    public function shipping(Shipping \$shipping): int { return \$shipping->cost(); }\n}\n",
        'src/Report.php' => "<?php\nnamespace App;\nfinal class Report\n{\n    public function build(): string { return (new Mailer())->send(); }\n}\n",
        'src/Mailer.php' => "<?php\nnamespace App;\nfinal class Mailer\n{\n    public function send(): string { return 'sent'; }\n}\n",
        'src/Kernel.php' => "<?php\nnamespace App;\nfinal class Kernel\n{\n    public function boot(): array { return [new S1(), new S2(), new S3(), new S4(), new S5(), new S6()]; }\n}\n",
        'src/Services.php' => "<?php\nnamespace App;\nfinal class S1 { public function run(): void {} }\nfinal class S2 {}\nfinal class S3 {}\nfinal class S4 {}\nfinal class S5 {}\nfinal class S6 {}\n",
        // Run by its tool, and declarations only: neither is source a test would reach.
        'vite.config.js' => "export default { build: { outDir: 'dist' } }\n",
        'src/types.d.ts' => "export interface Money { amount: number }\n",
        'tests/CartTest.php' => "<?php\nnamespace App\\Tests;\nuse App\\Cart;\nuse App\\Kernel;\nuse App\\PostNL;\nuse App\\Quote;\nuse PHPUnit\\Framework\\TestCase;\nfinal class CartTest extends TestCase\n{\n    public function testTotal(): void { self::assertSame(23, (new Cart())->total()); }\n    public function testShipping(): void { self::assertSame(7, (new Quote())->shipping(new PostNL())); }\n    public function testBoot(): void { self::assertCount(6, (new Kernel())->boot()); }\n}\n",
    ];

    /** @return iterable<array{string,int|string,string}> */
    public static function invalidBounds(): iterable
    {
        yield ['granularity', 'file', 'granularity must be files or components.'];
        foreach ([
            'offset' => [[-1, 100001], 'Offset must be between 0 and 100000.'],
            'maxNodes' => [[0, 200001], 'max_nodes must be between 1 and 200000.'],
            'timeoutMs' => [[0, 60001], 'timeout_ms must be between 1 and 60000.'],
        ] as $option => [$values, $message]) {
            foreach ($values as $value) {
                yield [$option, $value, $message];
            }
        }
    }

    #[Group('query')]
    #[DataProvider('invalidBounds')]
    public function testInvalidWalkBoundsAreRejectedBeforeResolvingAProject(string $option, int|string $value, string $message): void
    {
        $queries = $this->queries($this->freshTestDatabase());
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $queries->untested('missing', ...[$option => $value]);
    }

    /**
     * A file is untested when no test reaches any of its components, through
     * any number of production hops. Test files, tool configs and declaration
     * files are never listed, and a
     * test that only builds the application (a composition root constructing
     * the services) reaches none of them.
     */
    #[Group('query')]
    public function testFilesNoTestReachesAreListed(): void
    {
        [$pdo, $projectId, $root] = $this->scan();
        try {
            $result = $this->queries($pdo)->untested($projectId);

            self::assertSame(['src/Mailer.php', 'src/Report.php', 'src/Services.php'], self::sorted(array_column($result->data['files'], 'path')));
            self::assertSame(3, $result->data['total']);
            self::assertStringContainsString('3 of 10 source files', $result->summary);
            // A program the tests run as a process is reached only when they name it.
            self::assertStringContainsString('CARGO_BIN_EXE_', $result->warnings[0] ?? '');
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A component is untested when no test reaches it: a method of a tested
     * class the tests never call is listed, an implementation a test reaches
     * through its interface is not, and neither is a constructor whose class a
     * test constructs. One nothing references at all says so.
     */
    #[Group('query')]
    public function testComponentsNoTestReachesAreListed(): void
    {
        [$pdo, $projectId, $root] = $this->scan();
        try {
            $result = $this->queries($pdo)->untested($projectId, granularity: 'components', limit: 100);
            $names = array_column($result->data['components'], 'canonical_name');

            foreach (['App\\Cart::forgotten', 'App\\Report', 'App\\Report::build', 'App\\Mailer::send', 'App\\S1::run'] as $untested) {
                self::assertContains($untested, $names);
            }
            foreach (['App\\Cart', 'App\\Cart::total', 'App\\Tax::rate', 'App\\Rounder::__construct', 'App\\PostNL::cost', 'App\\Shipping::cost', 'App\\Kernel::boot'] as $tested) {
                self::assertNotContains($tested, $names);
            }
            $byName = array_column($result->data['components'], null, 'canonical_name');
            self::assertTrue($byName['App\\Cart::forgotten']['no_inbound_edge']);
            self::assertFalse($byName['App\\Mailer::send']['no_inbound_edge']);
            self::assertSame('src/Mailer.php', $byName['App\\Mailer::send']['path']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** A path prefix narrows the list, and the total is the narrowed one. */
    #[Group('query')]
    public function testAPathPrefixNarrowsTheList(): void
    {
        [$pdo, $projectId, $root] = $this->scan();
        try {
            $result = $this->queries($pdo)->untested($projectId, pathPrefix: 'src/M');

            self::assertSame(['src/Mailer.php'], array_column($result->data['files'], 'path'));
            self::assertSame(1, $result->data['total']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** A walk cut short by its bounds says so: a partial reach would list tested code as untested. */
    #[Group('query')]
    public function testATruncatedWalkSaysSo(): void
    {
        [$pdo, $projectId, $root] = $this->scan();
        try {
            $result = $this->queries($pdo)->untested($projectId, maxNodes: 2);

            self::assertContains('visit_limit', $result->data['bounds']['truncation_reasons']);
            self::assertTrue($result->truncated);
            self::assertStringContainsString('truncated', $result->summary);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * syn's default `Visit` methods dispatch to a type's overriding hooks,
     * which leaves no edge to them: a test that reaches the type reaches its
     * impl of the external trait, and what only those hooks call. Its impl
     * of a project trait is still reached only through that trait.
     */
    #[Group('query')]
    public function testAReachedRustTypeReachesItsImplOfAnExternalTrait(): void
    {
        [$pdo, $projectId, $root] = $this->scanRust('let _ = fixture::Calls::new();');
        try {
            $files = array_column($this->queries($pdo)->untested($projectId)->data['files'], 'path');

            self::assertNotContains('src/helper.rs', $files);
            self::assertNotContains('src/calls.rs', $files);
            // A project trait's impl is reached through the trait's method, which no test reaches.
            self::assertContains('src/lonely.rs', $files);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** A visitor impl on a type no test reaches stays unreached, and so does what only it calls. */
    #[Group('query')]
    public function testAnUnreachedRustTypesImplOfAnExternalTraitStaysUnreached(): void
    {
        [$pdo, $projectId, $root] = $this->scanRust('fixture::other::touch();');
        try {
            $files = array_column($this->queries($pdo)->untested($projectId)->data['files'], 'path');

            self::assertContains('src/helper.rs', $files);
            self::assertContains('src/calls.rs', $files);
            self::assertNotContains('src/other.rs', $files);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A crate root of only `mod` declarations and crate attributes holds no
     * code a test could reach, so it is out of scope; an untested module
     * beside it is still listed.
     */
    #[Group('query')]
    public function testACrateRootOfModDeclarationsIsNotListed(): void
    {
        if (!is_file(self::rustWorkerBinary())) {
            self::markTestSkipped('The Rust worker binary is not built.');
        }
        [$pdo, $projectId, $root] = $this->scanFiles([
            'Cargo.toml' => "[package]\nname = \"fixture\"\nversion = \"0.1.0\"\n",
            'src/lib.rs' => "//! The crate.\n\n#![warn(missing_docs)]\n\npub mod a;\nmod b;\n",
            'src/a.rs' => "pub fn a() {}\n",
            'src/b.rs' => "pub fn b() {}\n",
            'tests/a.rs' => "#[test]\nfn reaches() {\n    fixture::a::a();\n}\n",
        ]);
        try {
            $result = $this->queries($pdo)->untested($projectId);

            self::assertSame(['src/b.rs'], array_column($result->data['files'], 'path'));
            self::assertSame(2, $result->data['scope']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A file a vitest config aliases a module to is the suite's own support,
     * out of scope with its components. One that production code also
     * imports is not only the suite's, and is still listed, as is an
     * untested file beside them.
     */
    #[Group('query')]
    public function testAFileOnlyATestRunnerConfigNamesIsNotListed(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles([
            'package.json' => "{\"name\":\"fixture\",\"type\":\"module\"}\n",
            'vitest.config.mjs' => "import { fileURLToPath } from 'node:url';\nimport { defineConfig } from 'vitest/config';\n"
                . "const stub = fileURLToPath(new URL('./tools/stub.mjs', import.meta.url));\n"
                . "const shared = fileURLToPath(new URL('./tools/shared.mjs', import.meta.url));\n"
                . "export default defineConfig({ resolve: { alias: { 'react/jsx-runtime': stub } }, test: { setupFiles: [shared] } });\n",
            'tools/stub.mjs' => "export function jsx(type, props) { return { type, props }; }\n",
            'tools/shared.mjs' => "export function shared() { return 1; }\n",
            'tools/other.mjs' => "export function other() { return 2; }\n",
            'src/app.mjs' => "import { shared } from '../tools/shared.mjs';\nexport function app() { return shared(); }\n",
        ]);
        try {
            $files = array_column($this->queries($pdo)->untested($projectId)->data['files'], 'path');

            self::assertNotContains('tools/stub.mjs', $files);
            self::assertContains('tools/shared.mjs', $files);
            self::assertContains('tools/other.mjs', $files);
            $names = array_column($this->queries($pdo)->untested($projectId, granularity: 'components', limit: 100)->data['components'], 'canonical_name');
            self::assertNotContains('tools/stub.mjs#jsx', $names);
            self::assertContains('tools/other.mjs#other', $names);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A shell script under the tests directory is a test like any test module,
     * so a program it runs by path is reached, and one nothing runs is not.
     */
    #[Group('query')]
    public function testAProgramATestShellScriptRunsIsReached(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles([
            'tools/x.mjs' => "export function x() { return 1; }\n",
            'tools/y.mjs' => "export function y() { return 2; }\n",
            'tests/shell/check.sh' => "#!/bin/sh\nset -e\nnode tools/x.mjs\n",
        ]);
        try {
            $files = array_column($this->queries($pdo)->untested($projectId)->data['files'], 'path');

            self::assertNotContains('tools/x.mjs', $files);
            self::assertContains('tools/y.mjs', $files);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** @return array{0: PDO, 1: string, 2: string} */
    private function scan(): array
    {
        return $this->scanFiles(self::FILES);
    }

    /**
     * A Rust crate whose `Calls` visits through an impl of syn's `Visit`, the
     * hook calling a helper nothing else calls, and implements the project's
     * `Hook` the same way, with one test doing `$test`.
     * The test names `Calls` through the crate's re-export: a path through
     * `calls` itself would reach that module, and its import of the helper.
     *
     * @return array{0: PDO, 1: string, 2: string}
     */
    private function scanRust(string $test): array
    {
        if (!is_file(self::rustWorkerBinary())) {
            self::markTestSkipped('The Rust worker binary is not built.');
        }

        return $this->scanFiles([
            'Cargo.toml' => "[package]\nname = \"fixture\"\nversion = \"0.1.0\"\n",
            'src/lib.rs' => "pub mod calls;\npub mod helper;\npub mod hook;\npub mod lonely;\npub mod other;\n\npub use calls::Calls;\n",
            'src/calls.rs' => "pub struct Calls;\n\nimpl Calls {\n    pub fn new() -> Self {\n        Calls\n    }\n}\n\n"
                . "impl syn::visit::Visit<'_> for Calls {\n    fn visit_expr_call(&mut self, node: &syn::ExprCall) {\n        crate::helper::helper();\n        syn::visit::visit_expr_call(self, node);\n    }\n}\n\n"
                . "impl crate::hook::Hook for Calls {\n    fn hook(&self) {\n        crate::lonely::lonely();\n    }\n}\n",
            'src/helper.rs' => "pub fn helper() {}\n",
            'src/hook.rs' => "pub trait Hook {\n    fn hook(&self);\n}\n",
            'src/lonely.rs' => "pub fn lonely() {}\n",
            'src/other.rs' => "pub fn touch() {}\n",
            'tests/visit.rs' => "#[test]\nfn visits() {\n    {$test}\n}\n",
        ]);
    }

    /**
     * A spec module that builds six built-ins is no wiring: its edges are the
     * union of its tests' bodies, so the helper it imports and calls is reached.
     * An app bootstrap constructing six project services still is wiring, and
     * reaches none of them.
     */
    #[Group('query')]
    public function testASpecModuleOfBuiltInsIsNoCompositionRoot(): void
    {
        $services = '';
        $built = [];
        foreach (range(1, 6) as $n) {
            $services .= "export class Service{$n} { run() { return {$n}; } }\n";
            $built[] = "new Service{$n}()";
        }
        [$pdo, $projectId, $root] = $this->scanFiles([
            'package.json' => "{\"name\":\"fixture\",\"type\":\"module\"}\n",
            'src/helper.mjs' => "export function helper() { return 1; }\n",
            'src/services.mjs' => $services,
            'src/boot.mjs' => 'import { ' . implode(', ', array_map(static fn(int $n): string => "Service{$n}", range(1, 6))) . " } from './services.mjs';\nexport function boot() { return [" . implode(', ', $built) . "]; }\n",
            'src/app.spec.mjs' => "import { test } from 'vitest';\nimport { helper } from './helper.mjs';\nimport { boot } from './boot.mjs';\n"
                . "test('builds', () => {\n  helper();\n  boot();\n  return [new URL('http://x'), new Date(), new RegExp('a'), new Set(), new Map(), new Error('e')];\n});\n",
        ]);
        try {
            $files = array_column($this->queries($pdo)->untested($projectId)->data['files'], 'path');

            self::assertNotContains('src/helper.mjs', $files);
            self::assertNotContains('src/boot.mjs', $files);
            // The bootstrap is reached, and what it builds is not walked into.
            $names = array_column($this->queries($pdo)->untested($projectId, granularity: 'components', limit: 100)->data['components'], 'canonical_name');
            self::assertContains('src/services.mjs#Service1::run', $names);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A call to an abstract method may run the implementation a subclass takes
     * from a trait: a test reaching the call reaches that trait method, and
     * impact on the trait method lists the caller.
     */
    #[Group('query')]
    public function testATraitMethodImplementingAnAbstractOneIsReachedThroughIt(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles([
            'src/Rule.php' => "<?php\nnamespace App;\nabstract class Rule\n{\n    abstract public function confidence(): string;\n}\n",
            'src/Certain.php' => "<?php\nnamespace App;\ntrait Certain\n{\n    public function confidence(): string { return 'certain'; }\n}\n",
            'src/PythonRule.php' => "<?php\nnamespace App;\nfinal class PythonRule extends Rule\n{\n    use Certain;\n}\n",
            'src/Judge.php' => "<?php\nnamespace App;\nfinal class Judge\n{\n    public function judge(Rule \$rule): string { return \$rule->confidence(); }\n}\n",
            'tests/JudgeTest.php' => "<?php\nnamespace App\\Tests;\nuse App\\Judge;\nuse App\\PythonRule;\nuse PHPUnit\\Framework\\TestCase;\nfinal class JudgeTest extends TestCase\n{\n    public function testJudge(): void { self::assertSame('certain', (new Judge())->judge(new PythonRule())); }\n}\n",
        ]);
        try {
            $names = array_column($this->queries($pdo)->untested($projectId, granularity: 'components', limit: 100)->data['components'], 'canonical_name');
            self::assertNotContains('App\\Certain::confidence', $names);

            $impact = ArchitectureQueryService::forDatabase($pdo)->impactAnalysis($projectId, 'App\\Certain::confidence', byFile: false);
            $dependants = array_map(static fn(array $row): string => $row['node']['canonical_name'], $impact->data['dependants']);
            self::assertContains('App\\Judge::judge', $dependants);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * PHP runs a magic method no code calls by name: a class a test
     * constructs reaches its destructor and its string cast, and what they
     * call, and so does a subclass it constructs for the destructor it
     * inherits. A class no test reaches leaves its magic methods untested.
     */
    #[Group('query')]
    public function testAReachedClassReachesItsMagicMethods(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles([
            'src/Handle.php' => "<?php\nnamespace App;\nfinal class Handle\n{\n    public function value(): int { return 1; }\n"
                . "    public function __destruct() { (new Closer())->close(); }\n    public function __toString(): string { return 'handle'; }\n}\n",
            'src/Closer.php' => "<?php\nnamespace App;\nfinal class Closer\n{\n    public function close(): void {}\n}\n",
            'src/Orphan.php' => "<?php\nnamespace App;\nfinal class Orphan\n{\n    public function __destruct() {}\n    public function __toString(): string { return 'orphan'; }\n}\n",
            'src/Lease.php' => "<?php\nnamespace App;\nclass Lease\n{\n    public function __destruct() {}\n}\nfinal class TimedLease extends Lease {}\n",
            'tests/HandleTest.php' => "<?php\nnamespace App\\Tests;\nuse App\\Handle;\nuse App\\TimedLease;\nuse PHPUnit\\Framework\\TestCase;\nfinal class HandleTest extends TestCase\n{\n"
                . "    public function testValue(): void { self::assertSame(1, (new Handle())->value()); }\n    public function testLease(): void { self::assertIsObject(new TimedLease()); }\n}\n",
        ]);
        try {
            $names = array_column($this->queries($pdo)->untested($projectId, granularity: 'components', limit: 100)->data['components'], 'canonical_name');

            foreach (['App\\Handle::__destruct', 'App\\Handle::__toString', 'App\\Closer::close', 'App\\Lease::__destruct'] as $tested) {
                self::assertNotContains($tested, $names);
            }
            foreach (['App\\Orphan', 'App\\Orphan::__destruct', 'App\\Orphan::__toString'] as $untested) {
                self::assertContains($untested, $names);
            }
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * Reading a class constant makes no instance, so it credits no magic
     * method that needs one: a class a test reaches only through its
     * constant keeps its destructor listed, with what it calls, and its
     * ordinary methods too. `__callStatic`, which PHP runs on the class, is
     * reached with it.
     */
    #[Group('query')]
    public function testAClassReachedOnlyThroughAConstantKeepsItsMethodsListed(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles([
            'src/Limits.php' => "<?php\nnamespace App;\nfinal class Limits\n{\n    public const MAX = 3;\n    public function check(): bool { return true; }\n"
                . "    public function __destruct() { (new Closer())->close(); }\n"
                . "    public static function __callStatic(string \$name, array \$arguments): int { return 0; }\n}\n",
            'src/Closer.php' => "<?php\nnamespace App;\nfinal class Closer\n{\n    public function close(): void {}\n}\n",
            'tests/LimitsTest.php' => "<?php\nnamespace App\\Tests;\nuse App\\Limits;\nuse PHPUnit\\Framework\\TestCase;\nfinal class LimitsTest extends TestCase\n{\n    public function testMax(): void { self::assertSame(3, Limits::MAX); }\n}\n",
        ]);
        try {
            $names = array_column($this->queries($pdo)->untested($projectId, granularity: 'components', limit: 100)->data['components'], 'canonical_name');

            self::assertNotContains('App\\Limits::MAX', $names);
            // PHP runs __callStatic on the class: no instance needed.
            self::assertNotContains('App\\Limits::__callStatic', $names);
            foreach (['App\\Limits::__destruct', 'App\\Limits::check', 'App\\Closer::close'] as $untested) {
                self::assertContains($untested, $names);
            }
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A node may name its type as its parent, as an imported bundle's do:
     * a type is reached through a reached child, an enclosing method is not.
     */
    #[Group('query')]
    public function testAParentIsReachedThroughAChildOnlyWhenItIsAType(): void
    {
        [$pdo, $projectId, $root] = $this->scan();
        try {
            $reparent = $pdo->prepare('UPDATE nodes SET parent_id = (SELECT id FROM nodes WHERE project_id = :project AND canonical_name = :parent) WHERE project_id = :project AND canonical_name = :child');
            $reparent->execute(['project' => $projectId, 'parent' => 'App\\Report', 'child' => 'App\\Tax::rate']);
            $reparent->execute(['project' => $projectId, 'parent' => 'App\\Mailer::send', 'child' => 'App\\Cart::total']);
            $names = array_column($this->queries($pdo)->untested($projectId, granularity: 'components', limit: 100)->data['components'], 'canonical_name');

            self::assertNotContains('App\\Report', $names);
            self::assertContains('App\\Mailer::send', $names);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A method declared without a body, in an interface or as abstract, has
     * no code a test could run, so it is out of scope; an implementation no
     * test reaches is still listed, and so is the interface itself.
     */
    #[Group('query')]
    public function testABodilessDeclarationIsNotListed(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles([
            'src/Store.php' => "<?php\nnamespace App;\ninterface Store\n{\n    public function save(): void;\n}\n",
            'src/DiskStore.php' => "<?php\nnamespace App;\nfinal class DiskStore implements Store\n{\n    public function save(): void {}\n}\n",
            'src/Job.php' => "<?php\nnamespace App;\nabstract class Job\n{\n    abstract public function run(): void;\n    public function name(): string { return 'job'; }\n}\n",
        ]);
        try {
            $result = $this->queries($pdo)->untested($projectId, granularity: 'components', limit: 100);
            $names = array_column($result->data['components'], 'canonical_name');

            self::assertNotContains('App\\Store::save', $names);
            self::assertNotContains('App\\Job::run', $names);
            foreach (['App\\Store', 'App\\DiskStore::save', 'App\\Job::name'] as $untested) {
                self::assertContains($untested, $names);
            }
            self::assertSame(count($names), $result->data['scope']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A service only a composition root builds is reached when a test calls
     * one of its methods through a typed property: the class is reached
     * through its member. A service none of whose members a test reaches is
     * still listed.
     */
    #[Group('query')]
    public function testAClassIsReachedThroughAReachedMember(): void
    {
        $files = self::FILES;
        $files['src/Kernel.php'] = "<?php\nnamespace App;\nfinal class Kernel\n{\n    public S1 \$s1;\n    public array \$rest = [];\n"
            . "    public function boot(): self { \$this->s1 = new S1(); \$this->rest = [new S2(), new S3(), new S4(), new S5(), new S6()]; return \$this; }\n}\n";
        $files['tests/ServiceTest.php'] = "<?php\nnamespace App\\Tests;\nuse App\\Kernel;\nuse PHPUnit\\Framework\\TestCase;\nfinal class ServiceTest extends TestCase\n{\n"
            . "    public function testRun(): void { (new Kernel())->boot()->s1->run(); self::assertTrue(true); }\n}\n";
        [$pdo, $projectId, $root] = $this->scanFiles($files);
        try {
            $names = array_column($this->queries($pdo)->untested($projectId, granularity: 'components', limit: 100)->data['components'], 'canonical_name');

            self::assertNotContains('App\\S1::run', $names);
            self::assertNotContains('App\\S1', $names);
            self::assertContains('App\\S2', $names);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * @param array<string, string> $files
     * @return array{0: PDO, 1: string, 2: string}
     */
    private function scanFiles(array $files): array
    {
        $root = self::scratchPath('knossos-stale-untested');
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

    private function queries(PDO $pdo): \Knossos\Query\UntestedQueryService
    {
        return ArchitectureQueryService::forDatabase($pdo)->services()->untestedQueries;
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values, SORT_STRING);

        return $values;
    }
}
