<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Cli;

use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\TempTrees;
use PHPUnit\Framework\Attributes\Group;

/**
 * The compile steps of tools/compile-mock-goldens (tools/lib/mock-goldens.php),
 * run with stand-ins for `tsc`, `cargo` and `rustc` so that nothing is fetched,
 * and the script itself for the options it refuses.
 */
#[Group('quality-tools')]
final class MockGoldensTest extends KnossosTestCase
{
    use TempTrees;

    private string $scratch;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        require_once self::repositoryRoot() . '/tools/lib/mock-goldens.php';
        $this->scratch = sys_get_temp_dir() . '/mock-goldens-' . bin2hex(random_bytes(6));
        mkdir($this->scratch, 0o777, true);
        $this->path = (string) getenv('PATH');
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . $this->path);
        putenv('FAKE_FAILS');
        putenv('FAKE_LIB_FAIL');
        putenv('FAKE_RUSTC');
        putenv('FAKE_TSC_STATUS');
        \removeScratchTree($this->scratch);
        parent::tearDown();
    }

    public function testRunShellGivesBothStreamsAndTheExitStatus(): void
    {
        self::assertTrue(\runShell('{ echo out; echo err >&2; }', $output));
        self::assertSame("out\nerr", $output);
        self::assertFalse(\runShell('echo bad; exit 3', $output));
        self::assertSame('bad', $output);
    }

    public function testReportVerdictWritesAnOkVerdictToOutAndAFailureToErr(): void
    {
        [$out, $err] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        self::assertIsResource($out);
        self::assertIsResource($err);

        self::assertTrue(\reportVerdict('rust', true, 'fine', $out, $err));
        self::assertFalse(\reportVerdict('typescript', false, 'broke', $out, $err));

        rewind($out);
        rewind($err);
        self::assertSame("ok rust: fine\n", stream_get_contents($out));
        self::assertSame("FAIL typescript: broke\n", stream_get_contents($err));
    }

    public function testCopyDirectoryCopiesNestedFilesAndRemoveScratchTreeDeletesThem(): void
    {
        mkdir($this->scratch . '/from/a/b', 0o777, true);
        file_put_contents($this->scratch . '/from/top.txt', 'T');
        file_put_contents($this->scratch . '/from/a/b/deep.txt', 'D');

        \copyDirectory($this->scratch . '/from', $this->scratch . '/to/x');

        self::assertSame('T', file_get_contents($this->scratch . '/to/x/top.txt'));
        self::assertSame('D', file_get_contents($this->scratch . '/to/x/a/b/deep.txt'));

        \removeScratchTree($this->scratch . '/to');
        self::assertDirectoryDoesNotExist($this->scratch . '/to');
        self::assertFileExists($this->scratch . '/from/top.txt');
        \removeScratchTree($this->scratch . '/to');
    }

    public function testJestTypeImportsBringsInEveryExportAndEveryRelativeImport(): void
    {
        mkdir($this->scratch . '/src/billing', 0o777, true);
        file_put_contents($this->scratch . '/src/billing/invoice.ts', <<<'TS'
            import { Money, Currency } from './money';
            import { fs } from 'node:fs';
            export class Invoice {}
            export abstract class Base {}
            export interface Line {}
            export type Id = string;
            export function helper() {}
            TS);
        $template = "// knossos synthesize_mock: typescript/src/billing/invoice.ts#Invoice (jest), from x\nbody\n";

        self::assertSame(
            "import type { Invoice, Base, Line, Id } from '../src/billing/invoice';\n"
            . "import type { Money, Currency } from '../src/billing/money';\n",
            \jestTypeImports($this->scratch, $template),
        );
    }

    public function testJestTypeImportsIsEmptyWithoutATargetHeader(): void
    {
        self::assertSame('', \jestTypeImports($this->scratch, "// something else\n"));
    }

    public function testTypescriptReportsWhenThereIsNoJestGolden(): void
    {
        [$ok, $err] = $this->typescript(['ts-a' => "// knossos synthesize_mock: typescript/src/a.ts#A (vitest)\n", 'rs-a' => "x\n"]);

        self::assertFalse($ok);
        self::assertSame("FAIL typescript: no jest golden found\n", $err);
    }

    public function testTypescriptReportsAMissingTscWithoutRunningAnything(): void
    {
        [$ok, $err] = $this->typescript($this->jestGolden(), false);

        self::assertFalse($ok);
        self::assertStringContainsString('the TypeScript worker is not installed (no ' . $this->scratch . '/root/workers/typescript/node_modules/typescript/bin/tsc)', $err);
    }

    public function testTypescriptWritesEveryJestTemplateWithItsTypeImportsAndPassesWhenTscDoes(): void
    {
        [$ok, $err, $out] = $this->typescript($this->jestGolden());

        self::assertTrue($ok, $err);
        self::assertStringContainsString('1 jest golden(s) type-check: ts-a', $out);
        $written = (string) file_get_contents($this->scratch . '/dir/project/lint/ts-a.ts');
        self::assertStringStartsWith("import type { A } from '../src/a';\n// knossos synthesize_mock", $written);
        $config = json_decode((string) file_get_contents($this->scratch . '/dir/project/tsconfig.json'), true);
        self::assertIsArray($config);
        self::assertTrue($config['compilerOptions']['strict']);
        self::assertFileExists($this->scratch . '/dir/project/src/a.ts');
        self::assertStringContainsString("declare module 'remote-lib'", (string) file_get_contents($this->scratch . '/dir/project/lint/shims.d.ts'));
    }

    public function testTypescriptFailsWithTscsOutputWhenItReportsErrors(): void
    {
        putenv('FAKE_TSC_STATUS=2');
        [$ok, $err] = $this->typescript($this->jestGolden());

        self::assertFalse($ok);
        self::assertStringContainsString('FAIL typescript: tsc says no', $err);
    }

    public function testRustPassesWhenOnlyTheListedGoldensFail(): void
    {
        $this->fakeToolchain();
        putenv('FAKE_FAILS=rs_store rs_store_no_values');

        [$ok, $err, $out] = $this->rust($this->rustGoldens());

        self::assertTrue($ok, $err);
        self::assertStringContainsString('rustc 1.100.0: 2 Rust golden(s) build: rs-ok, rs-widget; incomplete as their templates say: rs-store, rs-store-no-values', $out);
        self::assertFileExists($this->scratch . '/dir/crate/synth/tests/rs_ok.rs');
        self::assertStringStartsWith('#![allow(dead_code', (string) file_get_contents($this->scratch . '/dir/crate/synth/tests/rs_store.rs'));
        $manifest = (string) file_get_contents($this->scratch . '/dir/crate/synth/Cargo.toml');
        self::assertStringContainsString('serde = { version = "=' . SERDE, $manifest);
        self::assertStringContainsString('mockall = "=' . MOCKALL, $manifest);
        self::assertStringEndsWith("[workspace]\n", $manifest);
    }

    public function testRustExpectsTheNeverTypeGoldenToFailBeforeItsVersion(): void
    {
        $this->fakeToolchain();
        putenv('FAKE_RUSTC=1.99.0');
        putenv('FAKE_FAILS=rs_store rs_store_no_values rs_widget');
        self::assertTrue($this->rust($this->rustGoldens())[0]);

        putenv('FAKE_FAILS=rs_store rs_store_no_values');
        [$ok, $err] = $this->rust($this->rustGoldens());
        self::assertFalse($ok);
        self::assertStringContainsString('rustc 1.99.0; failing: rs-store, rs-store-no-values; expected to fail: rs-store, rs-store-no-values, rs-widget', $err);
    }

    public function testRustFailsWhenAnUnlistedGoldenDoesNotBuild(): void
    {
        $this->fakeToolchain();
        putenv('FAKE_FAILS=rs_ok rs_store rs_store_no_values');

        [$ok, $err] = $this->rust($this->rustGoldens());

        self::assertFalse($ok);
        self::assertStringContainsString('failing: rs-ok, rs-store, rs-store-no-values; expected to fail: rs-store, rs-store-no-values', $err);
    }

    public function testRustFailsWhenAListedGoldenDoesNotSayIncomplete(): void
    {
        $this->fakeToolchain();
        putenv('FAKE_FAILS=rs_store rs_store_no_values');
        $goldens = $this->rustGoldens();
        $goldens['rs-store'] = "// header\n// 1 member; complete\n";

        [$ok, $err] = $this->rust($goldens);

        self::assertFalse($ok);
        self::assertStringContainsString('listed but not marked incomplete: rs-store', $err);
    }

    public function testRustFailsWhenTheFixtureCrateItselfDoesNotBuild(): void
    {
        $this->fakeToolchain();
        putenv('FAKE_LIB_FAIL=1');

        [$ok, $err] = $this->rust($this->rustGoldens());

        self::assertFalse($ok);
        self::assertStringContainsString('the fixture crate itself does not build:', $err);
    }

    public function testRustFailsWhenRustcSaysNoVersionAndWhenThereIsNoRustGolden(): void
    {
        $this->fakeToolchain();
        putenv('FAKE_RUSTC=garbage');
        [$ok, $err] = $this->rust($this->rustGoldens());
        self::assertFalse($ok);
        self::assertStringContainsString('rustc --version said no version', $err);

        [$ok, $err] = $this->rust(['ts-a' => "x\n"]);
        self::assertFalse($ok);
        self::assertSame("FAIL rust: no Rust golden found\n", $err);
    }

    public function testTheScriptRefusesAnUnknownLanguageAndAScratchDirectoryInsideTheRepository(): void
    {
        $root = self::repositoryRoot();

        [$exit, , $errors] = $this->runFixtureCommandOutput([PHP_BINARY, $root . '/tools/compile-mock-goldens', '--only=cobol']);
        self::assertSame(2, $exit);
        self::assertStringContainsString('--only takes typescript or rust', $errors);

        [$exit, , $errors] = $this->runFixtureCommandOutput([PHP_BINARY, $root . '/tools/compile-mock-goldens', '--dir=' . $root . '/scratch']);
        self::assertSame(2, $exit);
        self::assertStringContainsString('must lie outside the repository', $errors);
        self::assertDirectoryDoesNotExist($root . '/scratch');

        [$exit, $output] = $this->runFixtureCommandOutput([PHP_BINARY, $root . '/tools/compile-mock-goldens', '--help']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('usage: tools/compile-mock-goldens', $output);
    }

    /** @return array<string, string> */
    private function jestGolden(): array
    {
        return [
            'ts-a' => "// knossos synthesize_mock: typescript/src/a.ts#A (jest), from x\nbody\n",
            'ts-v' => "// knossos synthesize_mock: typescript/src/a.ts#A (vitest), from x\n",
        ];
    }

    /**
     * Run compileTypescriptGoldens with a fixture of one module and a stand-in tsc.
     *
     * @param array<string, string> $goldens
     * @return array{0: bool, 1: string, 2: string} verdict, stderr, stdout
     */
    private function typescript(array $goldens, bool $withTsc = true): array
    {
        $fixture = $this->scratch . '/fixture-ts';
        mkdir($fixture . '/src', 0o777, true);
        file_put_contents($fixture . '/src/a.ts', "export class A {}\n");
        $project = $this->scratch . '/dir/project';
        mkdir($project . '/node_modules/@jest/globals', 0o777, true);
        $package = ['private' => true, 'devDependencies' => ['@jest/globals' => JEST_GLOBALS, '@types/jest' => TYPES_JEST]];
        file_put_contents($project . '/package.json', json_encode($package, JSON_PRETTY_PRINT) . "\n");
        if ($withTsc) {
            $bin = $this->scratch . '/root/workers/typescript/node_modules/typescript/bin';
            mkdir($bin, 0o777, true);
            file_put_contents($bin . '/tsc', "if (Number(process.env.FAKE_TSC_STATUS || 0)) { console.log('tsc says no'); process.exit(2); }\n");
        }

        return $this->verdict(fn($out, $err): bool => \compileTypescriptGoldens($this->scratch . '/root', $this->scratch . '/dir', $fixture, $goldens, $out, $err));
    }

    /**
     * @param array<string, string> $goldens
     * @return array{0: bool, 1: string, 2: string} verdict, stderr, stdout
     */
    private function rust(array $goldens): array
    {
        $fixture = $this->scratch . '/fixture-rs';
        if (!is_dir($fixture)) {
            mkdir($fixture . '/src', 0o777, true);
            file_put_contents($fixture . '/src/lib.rs', "pub fn f() {}\n");
            file_put_contents($fixture . '/Cargo.toml', "[package]\nname = \"synth\"\nversion = \"0.0.0\"\n");
        }

        return $this->verdict(fn($out, $err): bool => \compileRustGoldens($this->scratch . '/dir/crate', $fixture, $goldens, $out, $err));
    }

    /**
     * @param callable(resource, resource): bool $step
     * @return array{0: bool, 1: string, 2: string}
     */
    private function verdict(callable $step): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $ok = $step($out, $err);
        rewind($out);
        rewind($err);

        return [$ok, (string) stream_get_contents($err), (string) stream_get_contents($out)];
    }

    /** @return array<string, string> */
    private function rustGoldens(): array
    {
        $incomplete = "// header\n// 1 member; incomplete: reason\n";

        return ['rs-ok' => "// header\n// complete\n", 'rs-store' => $incomplete, 'rs-store-no-values' => $incomplete, 'rs-widget' => $incomplete];
    }

    /** Put a `cargo` and a `rustc` first on PATH that fail the tests named in FAKE_FAILS. */
    private function fakeToolchain(): void
    {
        $bin = $this->scratch . '/bin';
        mkdir($bin, 0o777, true);
        file_put_contents($bin . '/cargo', <<<'SH'
            #!/bin/sh
            case "$*" in
              *--lib*) if [ -n "$FAKE_LIB_FAIL" ]; then echo "lib is broken"; exit 101; fi; exit 0 ;;
              *--tests*) for t in $FAKE_FAILS; do echo "error: could not compile \`synth\` (test \"$t\") due to 1 previous error"; done; exit 101 ;;
            esac
            SH);
        file_put_contents($bin . '/rustc', "#!/bin/sh\necho \"rustc \${FAKE_RUSTC:-1.100.0} (abc 2026-01-01)\"\n");
        chmod($bin . '/cargo', 0o755);
        chmod($bin . '/rustc', 0o755);
        putenv('PATH=' . $bin . ':' . $this->path);
    }
}
