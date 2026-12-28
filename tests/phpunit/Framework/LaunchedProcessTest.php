<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Framework;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\ScanLimits;
use PDO;

use function PHPUnit\Framework\assertContains;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * A process started from a literal argv runs a file of the project: the code
 * that builds the argv launches that file's module, so flow and impact cross
 * into a worker written in another language.
 */
final class LaunchedProcessTest extends KnossosTestCase
{
    /** @return array{0: PDO, 1: string, 2: string} */
    private function scanned(): array
    {
        $files = [
            'composer.json' => "{\"name\": \"demo/launcher\", \"autoload\": {\"psr-4\": {\"App\\\\\": \"src/\"}}}\n",
            'src/Workers.php' => "<?php\n\nnamespace App;\n\nfinal class Workers\n{\n"
                . "    /** @return list<list<string>> */\n    public static function commands(string \$root): array\n    {\n"
                . "        return [\n"
                . "            [PHP_BINARY, '-d', 'memory_limit=512M', \$root . '/bin/worker'],\n"
                . "            ['node', '--expose-gc', \$root . '/js/worker.js'],\n"
                . "            ['/usr/bin/env', 'tool', '/opt/elsewhere/run.sh'],\n"
                . "        ];\n    }\n}\n",
            'bin/worker' => "#!/usr/bin/env php\n<?php\n\nfwrite(STDOUT, 'ready');\n",
            'js/package.json' => "{\"name\": \"js\", \"private\": true}\n",
            'js/worker.js' => "export function main() { return 1; }\nmain();\n",
        ];

        return $this->scannedTree('knossos-stale-launches', $files);
    }

    /**
     * The project the files make, scanned into a fresh database.
     *
     * @param array<string, string> $files contents by project-relative path
     * @return array{0: PDO, 1: string, 2: string}
     */
    private function scannedTree(string $prefix, array $files): array
    {
        $root = self::scratchPath($prefix);
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname($root . '/' . $path))) {
                mkdir(dirname($root . '/' . $path), 0o700, true);
            }
            file_put_contents($root . '/' . $path, $contents);
        }
        $pdo = $this->freshTestDatabase();
        (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);

        return [$pdo, (string) $pdo->query('SELECT id FROM projects')->fetchColumn(), $root];
    }

    /**
     * A test names the script it runs through a path helper of another file
     * (`self::guardTool('x.php')`), or behind `env` and `sh -c`, or loads a
     * file before it with `-d auto_prepend_file=`: each still launches the
     * project file it runs. Where the facts run out, nothing is launched: a
     * helper's tail two files end with, a bare `env`, a helper given no literal.
     * The helper joins no literal directory, so each launch is known by its tail.
     */
    #[Group('scan')]
    public function testAnArgvLaunchesThroughPathHelpersPrefixesAndPrependedFiles(): void
    {
        $php = static fn(string $body): string => "<?php\n\n" . $body . "\n";
        $script = static fn(string $out): string => "<?php\n\nfwrite(STDOUT, '" . $out . "');\n";
        [$pdo, , $root] = $this->scannedTree('knossos-stale-launches-forms', [
            'composer.json' => "{\"name\": \"demo/forms\", \"autoload\": {\"psr-4\": {\"App\\\\\": \"src/\"}}}\n",
            'src/Base.php' => $php("namespace App;\n\nabstract class Base\n{\n    protected static function guardTool(string \$relative): string\n    {\n"
                . "        return self::root() . '/' . \$relative;\n    }\n}"),
            'src/Launches.php' => $php("namespace App;\n\nfinal class Launches extends Base\n{\n"
                . "    public function guarded(): array { return [PHP_BINARY, self::guardTool('worker-constants.php'), '--check']; }\n"
                . "    public function served(): array { return [PHP_BINARY, static::guardTool('serve.php')]; }\n"
                . "    public function ruby(): array { return ['ruby', self::guardTool('job.rb')]; }\n"
                . "    public function twoRubies(): array { return ['ruby', self::guardTool('dup.rb')]; }\n"
                . "    public function debugged(): array { return ['ruby', '-d', 'tools/debug.rb']; }\n"
                . "    public function classOnly(): array { return [PHP_BINARY, self::guardTool('only.php')]; }\n"
                . "    public function wrapped(): array { return [PHP_BINARY, \$this->tool()]; }\n"
                . "    public function ambiguous(): array { return [PHP_BINARY, self::guardTool('x.php')]; }\n"
                . "    public function env(): array { return ['env', '-i', 'A=1', 'B=2', PHP_BINARY, 'tools/x.php']; }\n"
                . "    public function shell(): array { return ['sh', '-c', 'exec sh \"\$1\"', 'sh', 'tools/run.sh']; }\n"
                . "    public function prepended(string \$root): array { return [PHP_BINARY, '-d', 'auto_prepend_file=' . \$root . '/tools/prepend.php', 'tools/x.php']; }\n"
                . "    public function inline(string \$root): array { return [PHP_BINARY, '-dauto_prepend_file=' . \$root . '/tools/prepend.php', 'tools/run.php']; }\n"
                . "    public function envAlone(): array { return ['env']; }\n"
                . "    public function dynamic(string \$name): array { return [PHP_BINARY, self::guardTool(\$name)]; }\n"
                . "    public function headed(): array { return [self::guardTool('worker-constants.php'), 'x']; }\n"
                . "    public function nested(): array { return ['k' => [self::guardTool('worker-constants.php'), \$this->tool()]]; }\n"
                . "    private function tool(): string\n    {\n        return self::guardTool('lint-files.php');\n    }\n}"),
            'src/bin/serve.php' => $script('0'),
            'tools/worker-constants.php' => $script('1'),
            'tools/lint-files.php' => $script('2'),
            'tools/x.php' => $script('3'),
            'tools/run.php' => $script('4'),
            'tools/prepend.php' => $script('5'),
            'other/x.php' => $script('6'),
            'tools/run.sh' => "#!/bin/sh\necho run\n",
            'tools/job.rb' => "puts 1\n",
            'tools/debug.rb' => "puts 4\n",
            // A script and a class-only file share the tail: the class's file has no module node.
            'tools/only.php' => $script('7'),
            'src/only.php' => $php("namespace App;\n\nfinal class Only\n{\n}"),
            'tools/dup.rb' => "puts 2\n",
            'other/dup.rb' => "puts 3\n",
        ]);
        try {
            $launched = $pdo->query("SELECT s.canonical_name, t.canonical_name FROM edges e JOIN nodes s ON s.id = e.source_id JOIN nodes t ON t.id = e.target_id WHERE e.kind = 'launches' ORDER BY s.canonical_name, t.canonical_name")->fetchAll(PDO::FETCH_NUM);
            assertSame([
                ['App\\Launches::debugged', 'tools/debug.rb'],
                ['App\\Launches::env', 'tools/x.php'],
                ['App\\Launches::guarded', 'tools/worker-constants.php'],
                ['App\\Launches::inline', 'tools/prepend.php'],
                ['App\\Launches::inline', 'tools/run.php'],
                ['App\\Launches::prepended', 'tools/prepend.php'],
                ['App\\Launches::prepended', 'tools/x.php'],
                ['App\\Launches::ruby', 'tools/job.rb'],
                ['App\\Launches::served', 'src/bin/serve.php'],
                ['App\\Launches::shell', 'tools/run.sh'],
                ['App\\Launches::wrapped', 'tools/lint-files.php'],
            ], $launched);
            // A tail two files end with names neither: no component is made for it.
            assertSame('0', (string) $pdo->query("SELECT COUNT(*) FROM nodes WHERE canonical_name LIKE '%dup.rb'")->fetchColumn());
        } finally {
            unset($pdo);
            $this->removeTempTree($root);
        }
    }

    /**
     * A test inherits the helper that builds the path it runs, and the helper
     * joins the name below `tools/` (or below a stand-in for it read at run
     * time): the launch names the file in `tools/`, so a script that also has
     * a namesake elsewhere and an extensionless one run by `sh` are reached.
     * Where the facts run out nothing is: a name with no file in the helper's
     * directory, though another directory has one; a bare name through a
     * helper that records no directory; a helper the subclass overrides; and a
     * helper joining its directory to its own `__DIR__` when both that directory
     * and the root's hold the name, since either may be meant. A call names the
     * helper in any case, as PHP does.
     */
    #[Group('scan')]
    public function testALaunchThroughAnInheritedHelperNamesTheFileInTheHelpersDirectory(): void
    {
        $php = static fn(string $body): string => "<?php\n\n" . $body . "\n";
        $script = static fn(string $out): string => "<?php\n\nfwrite(STDOUT, '" . $out . "');\n";
        [$pdo, , $root] = $this->scannedTree('knossos-stale-launches-helper', [
            'composer.json' => "{\"name\": \"demo/helper\", \"autoload\": {\"psr-4\": {\"App\\\\\": \"src/\"}}}\n",
            'src/TestCase.php' => $php("namespace App;\n\nabstract class TestCase\n{\n"
                . "    protected static function guardTool(string \$relative): string\n    {\n        \$tools = getenv('GUARD_TOOLS');\n\n"
                . "        return (is_string(\$tools) && \$tools !== '' ? rtrim(\$tools, '/') : dirname(__DIR__) . '/tools') . '/' . \$relative;\n    }\n\n"
                . "    protected static function plain(string \$relative): string\n    {\n        return \$relative;\n    }\n}"),
            'src/ToolsTest.php' => $php("namespace App;\n\nfinal class ToolsTest extends TestCase\n{\n"
                . "    public function skipped(): array { return [PHP_BINARY, self::guardTool('skipped.php'), '--budgets=x']; }\n"
                . "    public function coverage(string \$root): array { return ['sh', '-c', 'cd \"\$1\" && exec sh \"\$2\" report', 'sh', \$root, self::guardTool('coverage')]; }\n"
                . "    public function gone(): array { return [PHP_BINARY, self::guardTool('gone.php')]; }\n"
                . "    public function plainBare(string \$root): array { return ['sh', '-c', 'exec sh \"\$2\"', 'sh', \$root, self::plain('coverage')]; }\n"
                . "    public function shouted(): array { return [PHP_BINARY, self::GUARDTOOL('loud.php')]; }\n}"),
            'src/Nested/Helper.php' => $php("namespace App\\Nested;\n\nabstract class Helper\n{\n"
                . "    protected static function helper(string \$name): string\n    {\n        return __DIR__ . '/tools/' . \$name;\n    }\n}"),
            'src/Nested/HelperTest.php' => $php("namespace App\\Nested;\n\nfinal class HelperTest extends Helper\n{\n"
                . "    public function both(): array { return [PHP_BINARY, self::helper('x.php')]; }\n}"),
            'src/Nested/tools/x.php' => $script('4'),
            'tools/x.php' => $script('5'),
            'tools/loud.php' => $script('6'),
            'other/loud.php' => $script('7'),
            'src/OverrideTest.php' => $php("namespace App;\n\nfinal class OverrideTest extends TestCase\n{\n"
                . "    protected static function guardTool(string \$relative): string\n    {\n        return \$relative;\n    }\n\n"
                . "    public function overridden(): array { return [PHP_BINARY, self::guardTool('skipped.php')]; }\n}"),
            'tools/skipped.php' => $script('1'),
            'tools/lib/skipped.php' => $script('2'),
            'tools/coverage' => "#!/bin/sh\necho coverage\n",
            'other/gone.php' => $script('3'),
        ]);
        try {
            $launched = $pdo->query("SELECT s.canonical_name, t.canonical_name FROM edges e JOIN nodes s ON s.id = e.source_id JOIN nodes t ON t.id = e.target_id WHERE e.kind = 'launches' ORDER BY s.canonical_name, t.canonical_name")->fetchAll(PDO::FETCH_NUM);
            assertSame([
                ['App\\ToolsTest::coverage', 'tools/coverage'],
                ['App\\ToolsTest::shouted', 'tools/loud.php'],
                ['App\\ToolsTest::skipped', 'tools/skipped.php'],
            ], $launched);
        } finally {
            unset($pdo);
            $this->removeTempTree($root);
        }
    }

    /**
     * A TypeScript test runs a script through a promisified starter, its path held
     * in a module-scope `const` (`const run = promisify(execFile); run(HELPER, …)`),
     * or behind `env`: each launches the file it runs, the joined path by its tail.
     * Where the facts run out nothing is launched: a `let`, a property of an
     * object, `promisify` of something else, a tail two files end with.
     */
    #[Group('scan')]
    public function testATypescriptLaunchFollowsPromisifiedStartersConstProgramsAndPrefixes(): void
    {
        $script = static fn(string $out): string => "<?php\n\nfwrite(STDOUT, '" . $out . "');\n";
        [$pdo, , $root] = $this->scannedTree('knossos-stale-launches-ts-forms', [
            'package.json' => "{\"name\": \"forms\", \"private\": true, \"type\": \"module\"}\n",
            'src/runner.mjs' => implode("\n", [
                "import { execFile, spawn } from 'node:child_process';",
                "import path from 'node:path';",
                "import util, { promisify } from 'node:util';",
                'const REPO = process.cwd();',
                'const run = promisify(execFile);',
                'const start = util.promisify(spawn);',
                'const wait = promisify(setTimeout);',
                "const HELPER = path.join(REPO, 'tools', 'eval', 'annotations.php');",
                "const SCRIPT = 'tools/s.mjs';",
                "const TWICE = path.join(REPO, 'dup.php');",
                "let LATER = path.join(REPO, 'tools', 'later.php');",
                'let runLater = promisify(execFile);',
                "const box = { program: path.join(REPO, 'tools', 'boxed.php'), run };",
                'export async function go() {',
                "    await run(HELPER, ['export']);",
                '    start(\'node\', [SCRIPT]);',
                "    execFile('env', ['A=1', 'node', 'tools/x.mjs']);",
                "    spawn('env', ['-i', 'A=1', 'B=2', 'timeout', '5', 'nice', 'php', 'tools/t.php']);",
                "    wait(HELPER, ['x']);",
                '    run(LATER, []);',
                "    runLater(path.join(REPO, 'tools', 'direct.php'), []);",
                '    run(box.program, []);',
                "    box.run(path.join(REPO, 'tools', 'boxrun.php'), []);",
                '    run(TWICE, []);',
                "    execFile('env', []);",
                '}',
                // A joined tail with a directory binds the file at exactly that path, though another ends with it.
                "export function joined() { execFile(path.join(REPO, 'tools/j.mjs'), []); }",
                '',
            ]),
            'tools/eval/annotations.php' => $script('0'),
            'tools/s.mjs' => "export const s = 1;\n",
            'tools/x.mjs' => "export const x = 1;\n",
            'tools/t.php' => $script('1'),
            'tools/later.php' => $script('2'),
            'tools/direct.php' => $script('3'),
            'tools/boxed.php' => $script('4'),
            'tools/boxrun.php' => $script('5'),
            'tools/dup.php' => $script('6'),
            'other/dup.php' => $script('7'),
            'tools/j.mjs' => "export const j = 1;\n",
            'pkg/tools/j.mjs' => "export const j = 2;\n",
        ]);
        try {
            $launched = $pdo->query("SELECT s.canonical_name, t.canonical_name FROM edges e JOIN nodes s ON s.id = e.source_id JOIN nodes t ON t.id = e.target_id WHERE e.kind = 'launches' ORDER BY s.canonical_name, t.canonical_name")->fetchAll(PDO::FETCH_NUM);
            assertSame([
                ['src/runner.mjs#go', 'tools/eval/annotations.php'],
                ['src/runner.mjs#go', 'tools/s.mjs'],
                ['src/runner.mjs#go', 'tools/t.php'],
                ['src/runner.mjs#go', 'tools/x.mjs'],
                ['src/runner.mjs#joined', 'tools/j.mjs'],
            ], $launched);
        } finally {
            unset($pdo);
            $this->removeTempTree($root);
        }
    }

    #[Group('scan')]
    public function testTheCodeBuildingAnArgvLaunchesTheProjectFileItRuns(): void
    {
        [$pdo, $projectId, $root] = $this->scanned();
        try {
            $launched = $pdo->query("SELECT s.canonical_name, t.canonical_name, e.confidence FROM edges e JOIN nodes s ON s.id = e.source_id JOIN nodes t ON t.id = e.target_id WHERE e.kind = 'launches' ORDER BY t.canonical_name")->fetchAll(PDO::FETCH_NUM);
            assertSame([
                ['App\\Workers::commands', 'bin/worker', 'probable'],
                ['App\\Workers::commands', 'js/worker.js', 'probable'],
            ], $launched);
            // A path outside the project names nothing, and leaves nothing behind.
            assertSame('0', (string) $pdo->query("SELECT COUNT(*) FROM nodes WHERE canonical_name LIKE '%elsewhere%'")->fetchColumn());
            $dependants = ArchitectureQueryService::forDatabase($pdo)->impactAnalysis($projectId, 'js/worker.js', byFile: false)->data['dependants'];
            assertContains('App\\Workers::commands', array_map(static fn(array $d): string => $d['node']['canonical_name'], $dependants));
        } finally {
            unset($pdo);
            $this->removeTempTree($root);
        }
    }

    /**
     * Starting a worker in another process is how code is meant to reach across an
     * out-of-process boundary, so a policy does not count a launch unless it names it.
     */
    #[Group('scan')]
    public function testAPolicyCountsALaunchOnlyWhenItNamesTheKind(): void
    {
        [$pdo, $projectId, $root] = $this->scanned();
        try {
            $queries = ArchitectureQueryService::forDatabase($pdo);
            $policy = ['id' => 'app-stays-out-of-js', 'from_boundary' => 'namespace:App', 'deny_targets' => ['module:js']];
            assertSame(0, count($queries->services()->policyQueries->checkArchitecture($projectId, [$policy])->data['violations']));
            $named = $queries->services()->policyQueries->checkArchitecture($projectId, [$policy + ['edge_kinds' => ['launches']]])->data['violations'];
            assertSame(1, count($named));
        } finally {
            unset($pdo);
            $this->removeTempTree($root);
        }
    }

    #[Group('scan')]
    public function testPythonTypescriptAndRustCodeLaunchTheFilesTheyRun(): void
    {
        if (!is_file(self::rustWorkerBinary())) {
            self::markTestSkipped('The Rust worker binary is not built.');
        }
        $root = self::scratchPath('knossos-stale-launches-polyglot');
        $files = [
            'runner.py' => "import subprocess\ndef start():\n    subprocess.run(['node', 'js/worker.js'])\n",
            'js/package.json' => "{\"name\": \"js\", \"private\": true}\n",
            'js/worker.js' => "export function main() { return 1; }\n",
            'js/runner.js' => "import { execFile } from 'node:child_process';\nexport function start() { execFile('python3', ['tools/job.py']); }\n",
            'tools/job.py' => "def main():\n    return 1\n",
            'Cargo.toml' => "[package]\nname = \"launcher\"\nversion = \"0.1.0\"\n",
            'src/lib.rs' => "use std::process::Command;\n\npub fn start() {\n    Command::new(\"python3\").arg(\"tools/job.py\").status().ok();\n}\n",
        ];
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname($root . '/' . $path))) {
                mkdir(dirname($root . '/' . $path), 0o700, true);
            }
            file_put_contents($root . '/' . $path, $contents);
        }
        $pdo = $this->freshTestDatabase();
        try {
            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);
            $launched = $pdo->query("SELECT s.canonical_name, t.canonical_name FROM edges e JOIN nodes s ON s.id = e.source_id JOIN nodes t ON t.id = e.target_id WHERE e.kind = 'launches' ORDER BY s.canonical_name")->fetchAll(PDO::FETCH_NUM);
            assertSame([
                ['crate::start', 'tools.job'],
                ['js/runner.js#start', 'tools.job'],
                ['runner.start', 'js/worker.js'],
            ], $launched);
        } finally {
            unset($pdo);
            $this->removeTempTree($root);
        }
    }

    /**
     * Running a binary runs its `main`, which is what its root module holds
     * rather than what it does: a test that launches the binary through
     * `env!("CARGO_BIN_EXE_<name>")` launches that `main`, and so reaches what
     * it calls. Importing the root module, as its own submodules do, reaches
     * no `main`.
     */
    #[Group('scan')]
    public function testATestThatLaunchesARustBinaryLaunchesItsMain(): void
    {
        if (!is_file(self::rustWorkerBinary())) {
            self::markTestSkipped('The Rust worker binary is not built.');
        }
        [$pdo, , $root] = $this->scannedTree('knossos-stale-launches-rust-main', [
            'Cargo.toml' => "[package]\nname = \"tool\"\nversion = \"0.1.0\"\n",
            'src/main.rs' => "mod commands;\n\npub struct Cli;\n\nfn main() {\n    commands::run();\n}\n",
            'src/commands.rs' => "use crate::Cli;\n\npub fn run() {\n    let _ = Cli;\n}\n",
            'tests/cli.rs' => "use std::process::Command;\n\n#[test]\nfn runs() {\n    Command::new(env!(\"CARGO_BIN_EXE_tool\")).status().unwrap();\n}\n",
        ]);
        try {
            $launched = $pdo->query("SELECT t.kind, t.canonical_name FROM edges e JOIN nodes t ON t.id = e.target_id WHERE e.kind = 'launches'")->fetchAll(PDO::FETCH_NUM);
            assertSame([['function', 'crate::main']], $launched);
        } finally {
            unset($pdo);
            $this->removeTempTree($root);
        }
    }

    /**
     * Every argv form the TypeScript worker reads, driven through the worker so its
     * coverage counts: interpreter calls, fork, argv arrays, and the path forms.
     */
    #[Group('scan')]
    public function testTheTypescriptWorkerReadsEveryArgvForm(): void
    {
        $root = self::scratchPath('knossos-stale-launches-ts');
        mkdir($root . '/src', 0o700, true);
        file_put_contents($root . '/src/runner.js', implode("\n", [
            "import { spawn, execFile, fork } from 'node:child_process';",
            "import * as cp from 'node:child_process';",
            "import path from 'node:path';",
            'export function start(root, dynamic) {',
            "    spawn(process.execPath, ['--expose-gc', path.join(root, 'workers/a.js')]);",
            "    execFile('/usr/bin/python3', ['-I', 'tools/b.py']);",
            "    cp.spawnSync('node', [`./c.mjs`]);",
            "    fork(path.resolve(__dirname, 'd.js'));",
            "    fork(new URL('./e.js', import.meta.url));",
            '    const program = [`${root}/bin/f`, "--quiet"];',
            "    const joined = ['node', root + '/g/h.js'];",
            "    spawn('git', ['status']);",
            "    spawn('node');",
            "    spawn('node', dynamic);",
            "    spawn(dynamic, ['x/y.js']);",
            '    fork(dynamic);',
            "    const options = ['node', '--inspect=9229', 'notes/', '--', 'plain'];",
            '    const nothing = [];',
            "    const allLiteral = [path.join('k', 'l.js')];",
            "    const named = [process.argv, 'm/n.js'];",
            "    dynamic.call(['node', 'o/p.js']);",
            "    (dynamic)['spawn']('node', ['q/r.js']);",
            '}',
            '',
        ]));
        try {
            $client = $this->typescriptWorkerClient();
            $contributions = iterator_to_array($client->scan(['limits' => ScanLimits::DEFAULT, 'root' => $root, 'files' => ['src/runner.js']]));
            $client->shutdown();
            $targets = [];
            foreach ($contributions as $contribution) {
                foreach ($contribution->edges as $edge) {
                    if ($edge->kind === 'launches') {
                        $targets[] = substr($edge->targetReference, strlen('ts:launched_file:'));
                    }
                }
            }
            sort($targets);
            assertSame(['bin/f', 'c.mjs', 'd.js', 'e.js', 'g/h.js', 'o/p.js', 'tools/b.py', 'workers/a.js'], $targets);
        } finally {
            $this->removeTempTree($root);
        }
    }
}
