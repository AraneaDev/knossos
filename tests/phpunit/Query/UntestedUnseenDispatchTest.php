<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\TestReachSearch;
use Knossos\Query\UnseenDispatch;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * Code that runs although no code in the graph names it: the methods of an
 * object literal handed out as a declared type, an anonymous PHP class's
 * overrides of a vendor supertype, PHP's magic methods, and Rust's `fn main`; and declarations
 * with no code in them to run, in a `.d.ts` or a `declare module` block.
 */
final class UntestedUnseenDispatchTest extends KnossosTestCase
{
    /** Literals of declared types: built by a test, untyped, and built by code no test reaches. */
    private const LITERALS = [
        'package.json' => "{\"name\":\"fixture\",\"type\":\"module\"}\n",
        'tsconfig.json' => "{\"compilerOptions\":{\"strict\":true,\"lib\":[\"ES2022\"]},\"include\":[\"src/**/*.ts\"]}\n",
        'src/types.ts' => "export type Client = { input(chunk: string): void; close(): void }\nexport interface Ending { exit(code: number): void; write(text: string): void }\n",
        'src/helper.ts' => "export function helper(): number { return 1 }\n",
        'src/other.ts' => "export function other(): number { return 2 }\n",
        'src/client.ts' => "import type { Client, Ending } from './types'\nimport { helper } from './helper'\nimport { other } from './other'\n"
            . "export function start(): Client {\n  return { input(chunk) { void chunk; helper() }, close() {}, extra() {} }\n}\n"
            . "export function loose() {\n  return { input(chunk: string) { void chunk } }\n}\n"
            . "export function orphan(): Client {\n  return { input(chunk) { void chunk; other() }, close() {} }\n}\n"
            . "export function ending(o: Ending): number { o.exit(0); return 0 }\n"
            . "export function run(): number {\n  return ending({ exit(code) { void code }, write(text) { void text } })\n}\n",
        'src/client.spec.ts' => "import { test } from 'vitest'\nimport { start, loose, run } from './client'\n"
            . "test('starts', () => { start().close(); loose(); run() })\n",
    ];

    /**
     * An object literal returned from a function that declares its return
     * type, or passed at a parameter that declares its type, is called
     * through that type, which leaves no edge to its methods: they are
     * reached when the literal is built, with what they call. An interface's
     * member is a node calls reach, so a literal's method of an interface is
     * reached through that member instead: `write`, which nothing calls, stays
     * listed. A method the type does not declare, a literal an untyped
     * function returns and one built by code no test reaches stay listed.
     */
    #[Group('query')]
    public function testAnObjectLiteralOfADeclaredTypeIsReachedWhereItIsBuilt(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles(self::LITERALS);
        try {
            $names = $this->untestedNames($pdo, $projectId);
            $tested = ['src/client.ts#start.{object}@5:10::input', 'src/client.ts#start.{object}@5:10::close', 'src/helper.ts#helper', 'src/client.ts#run.{object}@15:17::exit'];
            self::assertNodesExist($pdo, $projectId, $tested);
            foreach ($tested as $name) {
                self::assertNotContains($name, $names);
            }
            foreach (['src/client.ts#start.{object}@5:10::extra', 'src/client.ts#loose.{object}@8:10::input', 'src/client.ts#orphan.{object}@11:10::input', 'src/other.ts#other', 'src/client.ts#run.{object}@15:17::write'] as $untested) {
                self::assertContains($untested, $names);
            }
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A literal typed by an interface that extends another is reached through
     * the members it inherits too: `exit`, which `Ending` takes from `Base`
     * and a caller calls, is reached; `flush`, which nothing calls, stays
     * listed.
     */
    #[Group('query')]
    public function testAnInheritedInterfaceMemberCreditsTheLiteralsMethod(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles([
            'package.json' => self::LITERALS['package.json'],
            'tsconfig.json' => self::LITERALS['tsconfig.json'],
            'src/types.ts' => "export interface Base { exit(code: number): void; flush(): void }\nexport interface Ending extends Base { write(text: string): void }\n",
            'src/client.ts' => "import type { Ending } from './types'\n"
                . "export function ending(o: Ending): number { o.exit(0); return 0 }\n"
                . "export function run(): number {\n  return ending({ exit(code) { void code }, flush() {}, write(text) { void text } })\n}\n",
            'src/client.spec.ts' => "import { test } from 'vitest'\nimport { run } from './client'\ntest('runs', () => { run() })\n",
        ]);
        try {
            $names = $this->untestedNames($pdo, $projectId);
            self::assertNodesExist($pdo, $projectId, ['src/client.ts#run.{object}@4:17::exit']);
            self::assertNotContains('src/client.ts#run.{object}@4:17::exit', $names);
            self::assertContains('src/client.ts#run.{object}@4:17::flush', $names);
            self::assertContains('src/client.ts#run.{object}@4:17::write', $names);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * The members come through any number of hops: `Ending` extends `Mid`
     * extends `Base`, and the `exit` of `Base` is reached through the literal,
     * while the `flush` of `Base` and the `pause` of `Mid` stay listed.
     */
    #[Group('query')]
    public function testAMemberTwoExtendsHopsAwayCreditsTheLiteralsMethod(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles([
            'package.json' => self::LITERALS['package.json'],
            'tsconfig.json' => self::LITERALS['tsconfig.json'],
            'src/types.ts' => "export interface Base { exit(code: number): void; flush(): void }\nexport interface Mid extends Base { pause(): void }\nexport interface Ending extends Mid { write(text: string): void }\n",
            'src/client.ts' => "import type { Ending } from './types'\n"
                . "export function ending(o: Ending): number { o.exit(0); return 0 }\n"
                . "export function run(): number {\n  return ending({ exit(code) { void code }, flush() {}, pause() {}, write(text) { void text } })\n}\n",
            'src/client.spec.ts' => "import { test } from 'vitest'\nimport { run } from './client'\ntest('runs', () => { run() })\n",
        ]);
        try {
            $names = $this->untestedNames($pdo, $projectId);
            self::assertNodesExist($pdo, $projectId, ['src/client.ts#run.{object}@4:17::exit']);
            self::assertNotContains('src/client.ts#run.{object}@4:17::exit', $names);
            self::assertContains('src/client.ts#run.{object}@4:17::flush', $names);
            self::assertContains('src/client.ts#run.{object}@4:17::pause', $names);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A diamond (`Ending` extends `Left` and `Right`, both extend `Base`) in a
     * cycle (`Base` extends `Ending`) ends, and the inherited member is still
     * reached.
     */
    #[Group('query')]
    public function testADiamondOrCyclicExtendsEndsAndStillCreditsTheMember(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles([
            'package.json' => self::LITERALS['package.json'],
            'tsconfig.json' => self::LITERALS['tsconfig.json'],
            'src/types.ts' => "export interface Base extends Ending { exit(code: number): void }\nexport interface Left extends Base { left(): void }\nexport interface Right extends Base { right(): void }\nexport interface Ending extends Left, Right { write(text: string): void }\n",
            'src/client.ts' => "import type { Ending } from './types'\n"
                . "export function ending(o: Ending): number { o.exit(0); return 0 }\n"
                . "export function run(): number {\n  return ending({ exit(code) { void code }, left() {}, right() {}, write(text) { void text } })\n}\n",
            'src/client.spec.ts' => "import { test } from 'vitest'\nimport { run } from './client'\ntest('runs', () => { run() })\n",
        ]);
        try {
            $names = $this->untestedNames($pdo, $projectId);
            self::assertNodesExist($pdo, $projectId, ['src/client.ts#run.{object}@4:17::exit']);
            self::assertNotContains('src/client.ts#run.{object}@4:17::exit', $names);
            self::assertContains('src/client.ts#run.{object}@4:17::write', $names);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * The search behind test_impact reads the same stand-in backward: what
     * only a literal's method calls is reached by the test that builds the
     * literal, and what only an unbuilt literal calls by none. Over calls
     * alone, so the modules' imports do not reach it first.
     */
    #[Group('query')]
    public function testAChangeOnlyAnObjectLiteralsMethodReachesHasTheTestsThatBuildIt(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles(self::LITERALS);
        try {
            self::assertNotSame([], self::testsReaching($pdo, $projectId, 'src/helper.ts#helper', ['calls']));
            self::assertSame([], self::testsReaching($pdo, $projectId, 'src/other.ts#other', ['calls']));
            // An interface's literal is reached through the member its callers call.
            self::assertNotSame([], self::testsReaching($pdo, $projectId, 'src/client.ts#run.{object}@15:17::exit', ['calls']));
            self::assertSame([], self::testsReaching($pdo, $projectId, 'src/client.ts#run.{object}@15:17::write', ['calls']));
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A function declared in a `.d.ts` or a `declare module` block has no
     * code a test could run, so it is out of scope; a function with a body
     * beside it is still listed.
     */
    #[Group('query')]
    public function testAnAmbientDeclarationIsNotListed(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles([
            'package.json' => "{\"name\":\"fixture\",\"type\":\"module\"}\n",
            'tsconfig.json' => "{\"compilerOptions\":{\"strict\":true,\"lib\":[\"ES2022\"]},\"include\":[\"src/**/*.ts\"]}\n",
            'src/engine.d.ts' => "declare module 'engine' {\n  export function read(key: string): number\n}\nexport declare class Store { save(): void }\n",
            'src/globals.ts' => "declare global {\n  function announce(text: string): void\n}\nexport function spoken(): number { return 1 }\n",
        ]);
        try {
            $names = $this->untestedNames($pdo, $projectId);

            self::assertSame([], array_values(array_filter($names, static fn(string $name): bool => str_starts_with($name, 'src/engine.d.ts'))));
            self::assertContains('src/globals.ts#spoken', $names);
            self::assertSame(['src/globals.ts#spoken'], array_values(array_filter($names, static fn(string $name): bool => str_starts_with($name, 'src/globals.ts'))));
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A file declaring only types, a `.d.ts`, `.d.mts` or `.pyi`, is no
     * source file to test, nor is one the scan takes no node from;
     * a file with code beside an ambient block is.
     */
    #[Group('query')]
    public function testADeclarationFileIsNotListedAsAFile(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles([
            'package.json' => "{\"name\":\"fixture\",\"type\":\"module\"}\n",
            'tsconfig.json' => "{\"compilerOptions\":{\"strict\":true,\"lib\":[\"ES2022\"]},\"include\":[\"src/**/*.ts\", \"src/**/*.mts\"]}\n",
            'src/engine.d.ts' => "export declare function read(key: string): number\n",
            'src/tokens.d.mts' => "export declare const lees: number\n",
            'src/stub.pyi' => "def measure(value: int) -> int: ...\n",
            // Unparsable, so no node: known by its name alone.
            'src/broken.pyi' => "def (:\n",
            'src/globals.ts' => "declare global {\n  function announce(text: string): void\n}\nexport function spoken(): number { return 1 }\n",
        ]);
        try {
            $result = ArchitectureQueryService::forDatabase($pdo)->services()->untestedQueries->untested($projectId);

            self::assertSame(['src/globals.ts'], array_column($result->data['files'], 'path'));
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * An anonymous class is declared where it is constructed: what reaches
     * that construction reaches its overrides of a vendor supertype's
     * members, which the vendor's code calls unseen, and what they call. A
     * method overriding nothing, an override of a project supertype's member
     * (reached through that member, beside a vendor parent or not) and an
     * anonymous class built by code no test reaches stay listed.
     */
    #[Group('query')]
    public function testAnAnonymousClassReachesItsVendorOverridesWhereItIsBuilt(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles(self::anonymousClasses());
        try {
            $names = $this->untestedNames($pdo, $projectId);
            $anonymous = array_values(array_filter($names, static fn(string $name): bool => str_starts_with($name, '{anonymous}@src/Collector.php')));

            self::assertNodesExist($pdo, $projectId, ['App\\Helper::help', '{anonymous}@src/Collector.php:7::enterNode']);
            self::assertNotContains('App\\Helper::help', $names);
            self::assertNotContains('{anonymous}@src/Collector.php:7::enterNode', $names);
            self::assertContains('App\\Helper::other', $names);
            self::assertEqualsCanonicalizing([
                '{anonymous}@src/Collector.php:7::extra',
                '{anonymous}@src/Collector.php:11::go',
                '{anonymous}@src/Collector.php:14::run',
                '{anonymous}@src/Collector.php:22',
                '{anonymous}@src/Collector.php:22::enterNode',
                '{anonymous}@src/Collector.php:22::extra',
            ], $anonymous);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * The search behind test_impact reads the anonymous-class stand-in
     * backward: what only a vendor override calls is reached by the test
     * that constructs the class, and what only an unbuilt one calls by none.
     */
    #[Group('query')]
    public function testAChangeOnlyAnAnonymousClassOverrideReachesHasTheTestsThatBuildIt(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles(self::anonymousClasses());
        try {
            self::assertSame(['tests/CollectorTest.php'], self::testFiles($pdo, self::testsReaching($pdo, $projectId, 'App\\Helper::help', ['calls', 'constructs'])));
            self::assertSame([], self::testsReaching($pdo, $projectId, 'App\\Helper::other', ['calls', 'constructs']));
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * The search behind test_impact reads the magic-method stand-in
     * backward: a change to a destructor, or to what only it calls, has the
     * test that constructs its class; one of a class no test reaches, or one
     * a test only reads a constant of, has none.
     */
    #[Group('query')]
    public function testAChangeToAMagicMethodHasTheTestsThatBuildItsClass(): void
    {
        [$pdo, $projectId, $root] = $this->scanFiles([
            'src/Handle.php' => "<?php\nnamespace App;\nfinal class Handle\n{\n    public function value(): int { return 1; }\n"
                . "    public function __destruct() { (new Closer())->close(); }\n}\n",
            'src/Closer.php' => "<?php\nnamespace App;\nfinal class Closer\n{\n    public function close(): void {}\n}\n",
            'src/Limits.php' => "<?php\nnamespace App;\nfinal class Limits\n{\n    public const MAX = 3;\n    public function __destruct() {}\n}\n",
            'src/Orphan.php' => "<?php\nnamespace App;\nfinal class Orphan\n{\n    public function __destruct() {}\n}\n",
            'tests/HandleTest.php' => "<?php\nnamespace App\\Tests;\nuse App\\Handle;\nuse App\\Limits;\nuse PHPUnit\\Framework\\TestCase;\nfinal class HandleTest extends TestCase\n{\n"
                . "    public function testValue(): void { self::assertSame(1, (new Handle())->value()); }\n"
                . "    public function testMax(): void { self::assertSame(3, Limits::MAX); }\n}\n",
        ]);
        try {
            $kinds = ['calls', 'constructs'];
            self::assertSame(['tests/HandleTest.php'], self::testFiles($pdo, self::testsReaching($pdo, $projectId, 'App\\Handle::__destruct', $kinds)));
            self::assertSame(['tests/HandleTest.php'], self::testFiles($pdo, self::testsReaching($pdo, $projectId, 'App\\Closer::close', $kinds)));
            self::assertSame([], self::testsReaching($pdo, $projectId, 'App\\Orphan::__destruct', $kinds));
            self::assertSame([], self::testsReaching($pdo, $projectId, 'App\\Limits::__destruct', $kinds));
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * The search behind test_impact asks only for the nodes it meets, each
     * read from its own edges: for every method that is the whole project's
     * answer, which untested_code reads.
     */
    #[Group('query')]
    public function testTheSeededReadAgreesWithTheWholeProjectRead(): void
    {
        $files = self::LITERALS + self::anonymousClasses() + [
            'src/Handle.php' => "<?php\nnamespace App;\nclass Handle\n{\n    public function value(): int { return 1; }\n    public function __destruct() {}\n"
                . "    public static function __callStatic(string \$name, array \$arguments): int { return 0; }\n}\nfinal class Child extends Handle {}\n",
            'src/Make.php' => "<?php\nnamespace App;\nfinal class Make\n{\n    public function make(): Child { return new Child(); }\n}\n",
        ];
        [$pdo, $projectId, $root] = $this->scanFiles($files);
        try {
            $statement = $pdo->prepare("SELECT id FROM nodes WHERE project_id = ? AND kind = 'method'");
            $statement->execute([$projectId]);
            $ids = array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
            $whole = (new UnseenDispatch($pdo))->of($projectId);
            $seeded = (new UnseenDispatch($pdo))->ofMethods($projectId, $ids);

            self::assertGreaterThanOrEqual(6, count($whole));
            ksort($whole);
            ksort($seeded);
            self::assertSame(array_map(self::sorted(...), $whole), array_map(self::sorted(...), $seeded));
        } finally {
            $this->removeTempTree($root);
        }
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

    /**
     * A project with three anonymous classes a test constructs (a vendor
     * visitor, one over a project abstract class, one over a vendor class
     * and a project interface) and the visitor again in a method no test reaches.
     *
     * @return array<string, string>
     */
    private static function anonymousClasses(): array
    {
        $visitor = static fn(string $call): string => "new class extends \\PhpParser\\NodeVisitorAbstract {\n"
            . "            #[\\Override]\n            public function enterNode(\\PhpParser\\Node \$node): ?int { {$call}; return null; }\n"
            . "            public function extra(): void {}\n        }";

        return [
            'src/Helper.php' => "<?php\nnamespace App;\nfinal class Helper\n{\n    public static function help(): void {}\n    public static function other(): void {}\n}\n",
            'src/Base.php' => "<?php\nnamespace App;\nabstract class Base\n{\n    abstract public function go(): void;\n}\n",
            'src/Runner.php' => "<?php\nnamespace App;\ninterface Runner\n{\n    public function run(): void;\n}\n",
            'src/Collector.php' => "<?php\nnamespace App;\nfinal class Collector\n{\n"
                . "    public function collect(): array\n    {\n        return [" . $visitor('Helper::help()') . ", new class extends Base {\n"
                . "            #[\\Override]\n            public function go(): void {}\n        }, new class extends \\Vendor\\Task implements Runner {\n"
                . "            #[\\Override]\n            public function run(): void {}\n        }];\n    }\n\n"
                . "    public function unused(): object\n    {\n        return " . $visitor('Helper::other()') . ";\n    }\n}\n",
            'tests/CollectorTest.php' => "<?php\nnamespace App\\Tests;\nuse App\\Collector;\nuse PHPUnit\\Framework\\TestCase;\n"
                . "final class CollectorTest extends TestCase\n{\n    public function testCollect(): void { self::assertCount(2, (new Collector())->collect()); }\n}\n",
        ];
    }

    /**
     * The test nodes the search behind test_impact finds from one component, over `$kinds`.
     *
     * @param list<string> $kinds
     * @return list<string>
     */
    private static function testsReaching(PDO $pdo, string $projectId, string $component, array $kinds): array
    {
        $idOf = $pdo->prepare('SELECT id FROM nodes WHERE project_id = ? AND canonical_name = ?');
        $idOf->execute([$projectId, $component]);
        $id = $idOf->fetchColumn();
        self::assertIsString($id, $component);

        return array_map('strval', array_keys((new TestReachSearch($pdo))->search($projectId, [$id], 6, $kinds, 1, PHP_INT_MAX)['tests']));
    }

    /**
     * The files of some nodes.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    private static function testFiles(PDO $pdo, array $ids): array
    {
        $paths = [];
        foreach ($ids as $id) {
            $statement = $pdo->prepare('SELECT f.relative_path FROM nodes n JOIN files f ON f.id = n.file_id WHERE n.id = ?');
            $statement->execute([$id]);
            $paths[] = (string) $statement->fetchColumn();
        }
        $paths = array_values(array_unique($paths));
        sort($paths);

        return $paths;
    }

    /**
     * A binary's `fn main` and a build script's are run by Cargo, never by a
     * test: they are entry points, out of scope. What main calls is not
     * reached through it, and a `main` in a library module is still listed,
     * one in a module named `build.rs` among them.
     */
    #[Group('query')]
    public function testARustEntryPointIsNotListed(): void
    {
        if (!is_file(self::rustWorkerBinary())) {
            self::markTestSkipped('The Rust worker binary is not built.');
        }
        [$pdo, $projectId, $root] = $this->scanFiles([
            'Cargo.toml' => "[package]\nname = \"fixture\"\nversion = \"0.1.0\"\n",
            'build.rs' => "fn main() {\n    println!(\"cargo:rerun-if-changed=build.rs\");\n}\n",
            'src/main.rs' => "fn main() {\n    fixture::run();\n}\n",
            'src/bin/tool.rs' => "fn main() {}\n",
            'src/lib.rs' => "pub mod build;\npub mod other;\n\npub fn run() {}\n",
            // Named like a build script, but a module of the crate: no package root holds it.
            'src/build.rs' => "pub fn main() {}\n",
            'src/other.rs' => "pub struct Other;\n\nimpl Other {\n    pub fn main(&self) {}\n}\n\npub fn main() {}\n",
        ]);
        try {
            $names = $this->untestedNames($pdo, $projectId);
            $mains = array_values(array_filter($names, static fn(string $name): bool => str_ends_with($name, '::main')));

            self::assertSame(['crate::build::main', 'crate::other::Other::main', 'crate::other::main'], $mains);
            self::assertContains('crate::run', $names);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A `[[bin]]` the manifest points at a custom path is as much an entry
     * point as `src/main.rs`; a `fn main` in a file no manifest names stays
     * listed.
     */
    #[Group('query')]
    public function testAManifestNamedRustBinaryIsNotListed(): void
    {
        if (!is_file(self::rustWorkerBinary())) {
            self::markTestSkipped('The Rust worker binary is not built.');
        }
        [$pdo, $projectId, $root] = $this->scanFiles([
            'Cargo.toml' => "[package]\nname = \"fixture\"\nversion = \"0.1.0\"\n\n[[bin]]\nname = \"tool\"\npath = \"tools/tool.rs\"\n",
            'src/main.rs' => "fn main() {}\n",
            'tools/tool.rs' => "fn main() {\n    println!(\"tool\");\n}\n",
            'tools/stray.rs' => "fn main() {\n    println!(\"stray\");\n}\n",
        ]);
        try {
            $paths = $pdo->prepare("SELECT f.relative_path FROM nodes n JOIN files f ON f.id = n.file_id WHERE n.project_id = ? AND n.kind = 'function' AND n.display_name = 'main'");
            $paths->execute([$projectId]);
            self::assertEqualsCanonicalizing(['src/main.rs', 'tools/stray.rs', 'tools/tool.rs'], $paths->fetchAll(PDO::FETCH_COLUMN));

            $listed = [];
            foreach ($this->untestedNames($pdo, $projectId) as $name) {
                if (str_ends_with($name, '::main')) {
                    $listed[] = $name;
                }
            }
            self::assertCount(1, $listed, implode(',', $listed));
            self::assertStringContainsString('stray', $listed[0]);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * An example's or a benchmark's `fn main` is Cargo's to run, declared
     * by hand at a custom path or discovered under `examples/` and
     * `benches/`; a `fn main` in a file no target is stays listed, and so
     * does a helper beside a target's `main`, which is called like any other
     * function.
     */
    #[Group('query')]
    public function testARustExampleOrBenchmarkMainIsNotListed(): void
    {
        if (!is_file(self::rustWorkerBinary())) {
            self::markTestSkipped('The Rust worker binary is not built.');
        }
        [$pdo, $projectId, $root] = $this->scanFiles([
            'Cargo.toml' => "[package]\nname = \"fixture\"\nversion = \"0.1.0\"\nedition = \"2021\"\n\n[[example]]\nname = \"custom\"\npath = \"demos/custom.rs\"\n",
            'src/lib.rs' => "pub fn run() {}\n",
            'examples/tour.rs' => "fn main() {\n    fixture::run();\n}\n",
            'examples/multi/main.rs' => "fn main() {}\n",
            'benches/speed.rs' => "fn measure() {}\nfn main() {\n    measure();\n}\n",
            'demos/custom.rs' => "fn main() {}\n",
            'demos/stray.rs' => "fn main() {}\n",
        ]);
        try {
            $names = $this->untestedNames($pdo, $projectId);
            $mains = array_values(array_filter($names, static fn(string $name): bool => str_ends_with($name, '::main')));

            self::assertCount(1, $mains, implode(',', $mains));
            self::assertStringContainsString('stray', $mains[0]);
            self::assertContains('benches::speed::measure', $names, implode(',', $names));
            $entryPoints = $pdo->prepare("SELECT n.canonical_name FROM classifications c JOIN nodes n ON n.id = c.node_id WHERE c.project_id = :project AND c.role = 'application.entry_point' AND n.kind = 'function' ORDER BY n.canonical_name");
            $entryPoints->execute(['project' => $projectId]);
            $tagged = $entryPoints->fetchAll(PDO::FETCH_COLUMN);
            self::assertNotContains('benches::speed::measure', $tagged, implode(',', $tagged));
            self::assertContains('benches::speed::main', $tagged, implode(',', $tagged));
            self::assertContains('examples::tour::main', $tagged, implode(',', $tagged));
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * Each name is a node of the scan, so asserting it is not listed is no
     * check of a name nothing declares.
     *
     * @param list<string> $names
     */
    private static function assertNodesExist(PDO $pdo, string $projectId, array $names): void
    {
        $statement = $pdo->prepare('SELECT COUNT(*) FROM nodes WHERE project_id = ? AND canonical_name = ?');
        foreach ($names as $name) {
            $statement->execute([$projectId, $name]);
            self::assertGreaterThan(0, (int) $statement->fetchColumn(), $name);
        }
    }

    /** @return list<string> */
    private function untestedNames(PDO $pdo, string $projectId): array
    {
        $result = ArchitectureQueryService::forDatabase($pdo)->services()->untestedQueries->untested($projectId, granularity: 'components', limit: 100);

        return array_column($result->data['components'], 'canonical_name');
    }

    /**
     * @param array<string, string> $files
     * @return array{0: PDO, 1: string, 2: string}
     */
    private function scanFiles(array $files): array
    {
        $root = self::scratchPath('knossos-stale-unseen-dispatch');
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
     * A manifest below the project root names its own bins: the `[[bin]]`
     * path of `crates/inner/Cargo.toml` counts, and a `fn main` in another
     * file of that crate stays listed.
     */
    #[Group('query')]
    public function testANestedCratesManifestNamedBinaryIsNotListed(): void
    {
        if (!is_file(self::rustWorkerBinary())) {
            self::markTestSkipped('The Rust worker binary is not built.');
        }
        [$pdo, $projectId, $root] = $this->scanFiles([
            'crates/inner/Cargo.toml' => "[package]\nname = \"inner\"\nversion = \"0.1.0\"\n\n[[bin]]\nname = \"tool\"\npath = \"tools/tool.rs\"\n",
            'crates/inner/src/main.rs' => "fn main() {}\n",
            'crates/inner/tools/tool.rs' => "fn main() {\n    println!(\"tool\");\n}\n",
            'crates/inner/tools/stray.rs' => "fn main() {\n    println!(\"stray\");\n}\n",
        ]);
        try {
            $listed = [];
            foreach ($this->untestedNames($pdo, $projectId) as $name) {
                if (str_ends_with($name, '::main')) {
                    $listed[] = $name;
                }
            }
            self::assertCount(1, $listed, implode(',', $listed));
            self::assertStringContainsString('stray', $listed[0]);
        } finally {
            $this->removeTempTree($root);
        }
    }
}
