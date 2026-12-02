<?php

declare(strict_types=1);

/**
 * The helpers of tools/compile-mock-goldens: the two compile steps (TypeScript
 * and Rust), and what they share. They live apart so a test can drive them with
 * stand-ins for `npm`, `tsc` and `cargo` instead of fetching anything.
 */

const JEST_GLOBALS = '29.7.0';
const TYPES_JEST = '29.5.14';
const MOCKALL = '0.13.1';
const SERDE = '1.0.219';

/**
 * The Rust goldens that cannot compile, each because its template says it is
 * incomplete for that reason; every other golden must build, and one of these
 * that starts to build must leave the list.
 */
const RUST_INCOMPLETE = [
    'rs-store' => "Store::convert<T> has a type parameter that is not 'static, which mockall cannot mock in a trait impl (E0310; E0276 if the bound is added)",
    'rs-store-no-values' => 'the same Store::convert<T> as rs-store',
];

/**
 * The Rust goldens that cannot compile before a toolchain version, each
 * because its template says it is incomplete for that reason: below it
 * they must fail as RUST_INCOMPLETE's do, from it they must build. The
 * template says incomplete on every toolchain, since the Rust worker's
 * `rust-version` is below that version.
 */
const RUST_INCOMPLETE_BEFORE = [
    'rs-widget' => ['1.100.0', 'Widget::never returns !, which mockall names as a type, and the never type is unstable before Rust 1.100 (E0658)'],
];

/**
 * Type-check every jest template; true when all of them do.
 *
 * @param array<string, string> $goldens
 * @param resource $out where the verdict goes when it is ok
 * @param resource $err where the verdict goes when it is not
 */
function compileTypescriptGoldens(string $root, string $dir, string $fixture, array $goldens, $out = STDOUT, $err = STDERR): bool
{
    $templates = array_filter($goldens, static fn(string $template, string $case): bool => str_starts_with($case, 'ts-') && str_contains(strtok($template, "\n") ?: '', '(jest)'), ARRAY_FILTER_USE_BOTH);
    if ($templates === []) {
        return reportVerdict('typescript', false, 'no jest golden found', $out, $err);
    }
    $project = $dir . '/project';
    removeScratchTree($project . '/src');
    removeScratchTree($project . '/lint');
    copyDirectory($fixture . '/src', $project . '/src');
    mkdir($project . '/lint', 0o777, true);
    $package = ['private' => true, 'devDependencies' => ['@jest/globals' => JEST_GLOBALS, '@types/jest' => TYPES_JEST]];
    $manifest = $project . '/package.json';
    if (!is_file($manifest) || (string) file_get_contents($manifest) !== json_encode($package, JSON_PRETTY_PRINT) . "\n" || !is_dir($project . '/node_modules/@jest/globals')) {
        file_put_contents($manifest, json_encode($package, JSON_PRETTY_PRINT) . "\n");
        if (!runShell(sprintf('cd %s && npm install --no-audit --no-fund --ignore-scripts --loglevel=error', escapeshellarg($project)), $output)) {
            return reportVerdict('typescript', false, "npm install failed:\n" . $output, $out, $err);
        }
    }
    file_put_contents($project . '/lint/shims.d.ts', "declare module 'remote-lib' { export class Remote {} }\n");
    foreach ($templates as $case => $template) {
        file_put_contents($project . '/lint/' . $case . '.ts', jestTypeImports($project, $template) . $template);
    }
    file_put_contents($project . '/tsconfig.json', json_encode(['compilerOptions' => [
        'target' => 'ES2022', 'module' => 'ESNext', 'moduleResolution' => 'Bundler', 'strict' => true, 'noEmit' => true, 'skipLibCheck' => true, 'types' => ['jest'],
    ], 'include' => ['src', 'lint']], JSON_PRETTY_PRINT) . "\n");
    $tsc = $root . '/workers/typescript/node_modules/typescript/bin/tsc';
    if (!is_file($tsc)) {
        return reportVerdict('typescript', false, 'the TypeScript worker is not installed (no ' . $tsc . ')', $out, $err);
    }
    $ok = runShell(sprintf('NODE_DISABLE_COMPILE_CACHE=1 node %s -p %s', escapeshellarg($tsc), escapeshellarg($project . '/tsconfig.json')), $output);

    return reportVerdict('typescript', $ok, $ok ? count($templates) . ' jest golden(s) type-check: ' . implode(', ', array_keys($templates)) : $output, $out, $err);
}

/**
 * Build every Rust template as an integration test of a copy of the fixture crate; true when all of them build.
 *
 * @param array<string, string> $goldens
 * @param resource $out where the verdict goes when it is ok
 * @param resource $err where the verdict goes when it is not
 */
function compileRustGoldens(string $dir, string $fixture, array $goldens, $out = STDOUT, $err = STDERR): bool
{
    $templates = array_filter($goldens, static fn(string $case): bool => str_starts_with($case, 'rs-'), ARRAY_FILTER_USE_KEY);
    if ($templates === []) {
        return reportVerdict('rust', false, 'no Rust golden found', $out, $err);
    }
    $crate = $dir . '/synth';
    removeScratchTree($crate . '/src');
    removeScratchTree($crate . '/tests');
    copyDirectory($fixture . '/src', $crate . '/src');
    mkdir($crate . '/tests', 0o777, true);
    $manifest = (string) file_get_contents($fixture . '/Cargo.toml');
    file_put_contents($crate . '/Cargo.toml', rtrim($manifest) . "\n\n[dependencies]\nserde = { version = \"=" . SERDE . "\", features = [\"derive\"] }\n\n[dev-dependencies]\nmockall = \"=" . MOCKALL . "\"\n\n[workspace]\n");
    foreach ($templates as $case => $template) {
        file_put_contents($crate . '/tests/' . str_replace('-', '_', $case) . '.rs', "#![allow(dead_code, unused_imports, unused_variables, unreachable_code)]\n" . $template);
    }
    $env = sprintf('CARGO_HOME=%s CARGO_TARGET_DIR=%s', escapeshellarg($dir . '/cargo-home'), escapeshellarg($dir . '/target'));
    if (runShell(sprintf('cd %s && %s cargo build --lib --quiet', escapeshellarg($crate), $env), $output) === false) {
        return reportVerdict('rust', false, "the fixture crate itself does not build:\n" . $output, $out, $err);
    }
    runShell(sprintf('cd %s && %s cargo build --tests --quiet --keep-going 2>&1', escapeshellarg($crate), $env), $output);
    preg_match_all('/could not compile `synth` \(test "(rs_[a-z0-9_]+)"\)/', (string) $output, $matches);
    $failed = array_map(static fn(string $test): string => str_replace('_', '-', $test), $matches[1]);
    sort($failed);
    runShell(sprintf('cd %s && %s rustc --version', escapeshellarg($crate), $env), $version);
    if (preg_match('/^rustc (\d+\.\d+\.\d+)/', (string) $version, $match) !== 1) {
        return reportVerdict('rust', false, "rustc --version said no version:\n" . $version, $out, $err);
    }
    $toolchain = $match[1];
    $before = array_keys(array_filter(RUST_INCOMPLETE_BEFORE, static fn(array $entry): bool => version_compare($toolchain, $entry[0], '<')));
    $expected = [...array_keys(RUST_INCOMPLETE), ...$before];
    sort($expected);
    $listed = [...array_keys(RUST_INCOMPLETE), ...array_keys(RUST_INCOMPLETE_BEFORE)];
    sort($listed);
    $unmarked = array_filter($listed, static fn(string $case): bool => !str_contains(explode("\n", $templates[$case] ?? '')[1] ?? '', 'incomplete'));
    $built = array_diff(array_keys($templates), $failed);
    if ($failed !== $expected || $unmarked !== [] || str_contains((string) $output, 'error: could not compile `synth` (lib')) {
        return reportVerdict('rust', false, sprintf("rustc %s; failing: %s; expected to fail: %s; listed but not marked incomplete: %s\n%s", $toolchain, implode(', ', $failed) ?: 'none', implode(', ', $expected), implode(', ', $unmarked) ?: 'none', $output), $out, $err);
    }

    return reportVerdict('rust', true, 'rustc ' . $toolchain . ': ' . count($built) . ' Rust golden(s) build: ' . implode(', ', $built) . '; incomplete as their templates say: ' . implode(', ', $expected), $out, $err);
}

/**
 * An `import type` of every name the template's target file exports or imports.
 */
function jestTypeImports(string $project, string $template): string
{
    if (preg_match('/^\/\/ knossos synthesize_mock: typescript\/(\S+?)\.ts#/', $template, $match) !== 1) {
        return '';
    }
    $module = $match[1];
    $source = (string) file_get_contents($project . '/' . $module . '.ts');
    $imports = [];
    preg_match_all('/^export (?:abstract )?(?:class|interface|type) (\w+)/m', $source, $exported);
    $imports['../' . $module] = $exported[1];
    preg_match_all('/^import \{([^}]+)\} from \'(\.[^\']+)\';/m', $source, $imported, PREG_SET_ORDER);
    foreach ($imported as [, $names, $from]) {
        $imports['../' . dirname($module) . '/' . substr($from, 2)] = array_map('trim', explode(',', $names));
    }
    $lines = '';
    foreach ($imports as $from => $names) {
        $lines .= sprintf("import type { %s } from '%s';\n", implode(', ', $names), $from);
    }

    return $lines;
}

/**
 * Run a shell command, its output (stdout and stderr) in `$output`; true on exit 0.
 *
 * @param-out string $output
 */
function runShell(string $command, ?string &$output): bool
{
    exec($command . ' 2>&1', $lines, $status);
    $output = implode("\n", $lines);

    return $status === 0;
}

/**
 * Print one language's verdict, to `$out` when it is ok and to `$err` when not; returns it.
 *
 * @param resource $out
 * @param resource $err
 */
function reportVerdict(string $language, bool $ok, string $detail, $out = STDOUT, $err = STDERR): bool
{
    fwrite($ok ? $out : $err, sprintf("%s %s: %s\n", $ok ? 'ok' : 'FAIL', $language, $detail));

    return $ok;
}

/** Copy the tree `$from` into `$to`, creating directories as needed. */
function copyDirectory(string $from, string $to): void
{
    if (!is_dir($to)) {
        mkdir($to, 0o777, true);
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $file) {
        assert($file instanceof SplFileInfo);
        $target = $to . '/' . substr($file->getPathname(), strlen($from) + 1);
        if ($file->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0o777, true);
            }
        } else {
            copy($file->getPathname(), $target);
        }
    }
}

/** Delete the directory tree at `$path`; nothing when it is not there. */
function removeScratchTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        assert($file instanceof SplFileInfo);
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($path);
}
