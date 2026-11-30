<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Discovery\Manifest;

use Knossos\Discovery\Manifest\ShellManifest;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * What a shell script runs by path, with the line naming it: the source files
 * it names, and the programs it starts through an interpreter or as a command.
 */
#[Group('discovery')]
final class ShellManifestTest extends KnossosTestCase
{
    public function testPrintedTextAndHeredocBodiesAreNotLaunches(): void
    {
        $contents = implode("\n", [
            "printf 'src/Foo.php\\n'",
            'echo "tools/a.php"',
            'cat <<EOF',
            'tools/b.php',
            'EOF',
            "printf 'x' | php tools/x.php",
            'echo start && php tools/y.php',
            'if x; then echo tools/c.php; fi',
            'if x; then php tools/d.php; fi',
            '',
        ]);

        $result = (new ShellManifest())->read('tests/shell/run.sh', '/unused', $contents);

        $paths = array_column($result['launches'], 'path');
        foreach (['src/Foo.php', 'tests/shell/src/Foo.php', 'tools/a.php', 'tools/b.php'] as $printed) {
            self::assertNotContains($printed, $paths);
            self::assertNotContains($printed, $result['entry_points']);
        }
        self::assertContains('tools/x.php', $paths, 'A command after a pipe still launches.');
        self::assertContains('tools/y.php', $result['entry_points']);
        self::assertNotContains('tools/c.php', $paths, 'Text printed after `then` is no launch.');
        self::assertNotContains('tools/c.php', $result['entry_points']);
        self::assertContains('tools/d.php', $paths, 'A program after `then` still launches.');
    }

    public function testItListsWhatTheScriptLaunchesWithTheLineNamingIt(): void
    {
        $contents = implode("\n", [
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            '# php bin/commented is only mentioned',
            'php bin/tool "$@"',
            'cd web && node src/build.mjs',
            './tools/check --fast | tee out.log',
            'FOO=1 exec bin/serve',
            'python3 -u scripts/report.py',
            'echo bin/not-run',
            'bash "$ROOT/bin/variable"',
            'php bin/tool again',
            'if php bin/guarded; then',
            'while php bin/looped; do',
            '! php bin/negated',
            'sudo php bin/privileged',
            '',
        ]);

        $launches = (new ShellManifest())->read('scripts/run.sh', '/unused', $contents)['launches'];

        $byPath = array_column($launches, 'line', 'path');
        self::assertSame(4, $byPath['bin/tool'] ?? null, 'The first line naming a path is its evidence.');
        self::assertSame(4, $byPath['scripts/bin/tool'] ?? null, 'A path is read from the script directory too.');
        self::assertSame(5, $byPath['web/src/build.mjs'] ?? null);
        self::assertSame(6, $byPath['tools/check'] ?? null);
        self::assertSame(7, $byPath['bin/serve'] ?? null);
        self::assertSame(8, $byPath['scripts/report.py'] ?? null);
        self::assertSame(12, $byPath['bin/guarded'] ?? null, 'A command after `if` is read.');
        self::assertSame(13, $byPath['bin/looped'] ?? null, 'A command after `while` is read.');
        self::assertSame(14, $byPath['bin/negated'] ?? null, 'A negated command is read.');
        self::assertSame(15, $byPath['bin/privileged'] ?? null, 'A command run through `sudo` is read.');
        self::assertArrayNotHasKey('bin/commented', $byPath);
        self::assertArrayNotHasKey('bin/not-run', $byPath);
        self::assertArrayNotHasKey('out.log', $byPath);
        foreach (array_keys($byPath) as $path) {
            self::assertStringNotContainsString('$', $path);
        }
    }

    /** `source` and `.` run the script they name in the current shell, and `xargs` runs the command after it. */
    public function testItReadsSourcedScriptsAndXargsCommandsAsLaunches(): void
    {
        $contents = implode("\n", [
            '#!/bin/sh',
            'source lib/common.sh',
            '. lib/env.sh',
            'find src -name "*.php" | xargs php bin/lint',
            'git ls-files | xargs -n1 -P4 bin/format',
            'cd . && echo done',
            '',
        ]);

        $byPath = array_column((new ShellManifest())->read('run.sh', '/unused', $contents)['launches'], 'line', 'path');

        self::assertSame(2, $byPath['lib/common.sh'] ?? null);
        self::assertSame(3, $byPath['lib/env.sh'] ?? null);
        self::assertSame(4, $byPath['bin/lint'] ?? null);
        self::assertSame(5, $byPath['bin/format'] ?? null);
    }

    /** A heredoc body is text handed to a command, so a path in it is not run by the script. */
    public function testItDoesNotReadHeredocBodiesAsCommands(): void
    {
        $contents = implode("\n", [
            '#!/usr/bin/env bash',
            'cat <<EOF > out.txt',
            'php bin/plain-body',
            'EOF',
            "cat <<-'END'",
            "\tphp bin/quoted-body",
            "\tEND",
            'cat <<"DONE" | php bin/after-pipe',
            './bin/double-quoted-body',
            'DONE',
            'read -r line <<< "bin/herestring"',
            'php bin/after-heredocs',
            '',
        ]);

        $byPath = array_column((new ShellManifest())->read('run.sh', '/unused', $contents)['launches'], 'line', 'path');

        self::assertArrayNotHasKey('bin/plain-body', $byPath);
        self::assertArrayNotHasKey('bin/quoted-body', $byPath);
        self::assertArrayNotHasKey('bin/double-quoted-body', $byPath);
        self::assertSame(8, $byPath['bin/after-pipe'] ?? null, 'The line opening a heredoc is still a command line.');
        self::assertSame(12, $byPath['bin/after-heredocs'] ?? null, 'Reading resumes after the terminator.');
    }

    /** A backslash quotes a delimiter as quote marks do, and the delimiter is the whole word, hyphens and all. */
    public function testABackslashedOrHyphenatedDelimiterClosesItsOwnHeredoc(): void
    {
        $contents = implode("\n", [
            'cat <<\\EOF',
            'php bin/escaped-body',
            'EOF',
            'cat <<END-OF-TEXT',
            'php bin/hyphen-body',
            'END-OF-TEXT',
            'php bin/after',
            '',
        ]);

        $byPath = self::launches($contents);

        self::assertArrayNotHasKey('bin/escaped-body', $byPath);
        self::assertArrayNotHasKey('bin/hyphen-body', $byPath);
        self::assertSame(7, $byPath['bin/after'] ?? null);
    }

    /**
     * A `<<` in arithmetic or inside quotes opens no heredoc, and one that
     * never closes is no heredoc either: none of them hides the lines after it.
     */
    #[DataProvider('notHeredocs')]
    public function testANonHeredocShiftHidesNothing(string $opener, string $closer): void
    {
        $byPath = self::launches(implode("\n", [$opener, 'php bin/next', $closer, 'php bin/last', '']));

        self::assertSame(2, $byPath['bin/next'] ?? null, $opener);
        self::assertSame(4, $byPath['bin/last'] ?? null, $opener);
    }

    /** @return iterable<string, array{0: string, 1: string}> the opener, and a line that would close it were it a heredoc */
    public static function notHeredocs(): iterable
    {
        yield 'arithmetic' => ['x=$(( 1 << n ))', 'n'];
        yield 'arithmetic command' => ['(( x = 1 << n ))', 'n'];
        yield 'double quotes' => ['echo "usage: cat <<EOF"', 'EOF'];
        yield 'single quotes' => ["echo 'cat <<EOF'", 'EOF'];
        yield 'never closed' => ['cat <<NEVER', 'NEVERMORE'];
    }

    /** `xargs` options that take a separate value, such as `-n 1`, are not the command it runs. */
    public function testXargsOptionValuesAreSkipped(): void
    {
        $byPath = self::launches(implode("\n", ['ls | xargs -n 1 php bin/one', 'ls | xargs -I {} -P 4 bin/each {}', '']));

        self::assertSame(1, $byPath['bin/one'] ?? null);
        self::assertSame(2, $byPath['bin/each'] ?? null);
    }

    /** A variable assigned once at the top level resolves in a later command word, as the mutation gate's test script uses it. */
    public function testASimpleVariableHoldingAPathResolves(): void
    {
        $byPath = array_column((new ShellManifest())->read('tests/shell/run.sh', '/unused', implode("\n", [
            'REPO=$(cd "$(dirname "$0")/../.." && pwd)',
            'CHECK="${MUTATION_GATE_CHECK:-$REPO/tools/mutation-gate}"',
            'TOOL=bin/plain',
            'LOCAL=\'bin/quoted\'',
            'php "$CHECK" --shards=x',
            'php ${TOOL}',
            'php "$LOCAL" --y',
            'php "$UNKNOWN/bin/never"',
            '',
        ]))['launches'], 'line', 'path');

        self::assertSame(5, $byPath['tools/mutation-gate'] ?? null);
        self::assertSame(6, $byPath['bin/plain'] ?? null);
        self::assertSame(7, $byPath['bin/quoted'] ?? null);
        self::assertArrayNotHasKey('bin/never', $byPath);
    }

    /** The script directory held through a variable reaches the root-relative path the same way. */
    public function testARepoRootHeldThroughAnotherVariableResolves(): void
    {
        $byPath = array_column((new ShellManifest())->read('tests/shell/t.sh', '/unused', implode("\n", [
            'HERE="$(CDPATH=\'\' cd -- "$(dirname -- "$0")" && pwd)"',
            'REPO="$HERE/../.."',
            'CHECK="${X:-$REPO/tools/mutation-gate}"',
            'php "$CHECK"',
            '',
        ]))['launches'], 'line', 'path');

        self::assertSame(4, $byPath['tools/mutation-gate'] ?? null);
    }

    /** A variable assigned twice, or inside a branch, names nothing: the value at the command is unknown. */
    public function testAVariableAssignedTwiceOrConditionallyStaysSilent(): void
    {
        $byPath = self::launches(implode("\n", [
            'TWICE=bin/first',
            'TWICE=bin/second',
            'if [ -n "$1" ]; then',
            '  BRANCH=bin/branch',
            'fi',
            'CASED=bin/cased',
            'case "$1" in a) CASED=bin/other ;; esac',
            'php "$TWICE"',
            'php "$BRANCH"',
            'php "$CASED"',
            '',
        ]));

        self::assertSame([], $byPath);
    }

    /** The real mutation-gate.sh shape, at its real depth, reads the tool from the project root and nowhere else. */
    public function testTheMutationGateScriptShapeResolvesAtItsDepth(): void
    {
        $byPath = array_column((new ShellManifest())->read('tests/shell/mutation-gate.sh', '/unused', implode("\n", [
            'HERE="$(CDPATH=\'\' cd -- "$(dirname -- "$0")" && pwd)"',
            'REPO="$HERE/../.."',
            'CHECK="${MUTATION_GATE_CHECK:-$REPO/tools/mutation-gate}"',
            'php "$CHECK" --shards=x',
            '',
        ]))['launches'], 'line', 'path');

        self::assertSame(['tools/mutation-gate' => 4], $byPath);
    }

    /** `$HERE/..` is one directory above the script's, counted from where the script is. */
    public function testADirectoryVariableIsFoldedAtTheScriptsDepth(): void
    {
        $byPath = array_column((new ShellManifest())->read('a/b/c.sh', '/unused', implode("\n", [
            'HERE=$(cd "$(dirname "$0")" && pwd)',
            'REPO="$HERE/.."',
            'php "$REPO/tools/x"',
            'php "$HERE/../../../escapes"',
            'X=$(cd "$(pwd)" && pwd)',
            'php "$X/never"',
            '',
        ]))['launches'], 'line', 'path');

        self::assertSame(['a/tools/x' => 3], $byPath);
    }

    /** `${X:-d}` is X's own value when the script assigns X once, and the default when X comes from the environment. */
    public function testADefaultYieldsToTheScriptsOwnAssignment(): void
    {
        $byPath = self::launches(implode("\n", [
            'X=bin/real',
            'php "${X:-bin/dflt}"',
            'php "${ENVIRONMENT:-bin/fallback}"',
            'Y=bin/a',
            'Y=bin/b',
            'php "${Y-bin/unsure}"',
            '',
        ]));

        self::assertSame(['bin/fallback' => 3, 'bin/real' => 2], $byPath);
    }

    /** `function name {` opens a block as `name() {` does, so its assignments are no top-level ones. */
    public function testAnAssignmentInAKeywordFunctionStaysSilent(): void
    {
        $byPath = self::launches(implode("\n", [
            'function setup {',
            'INNER=bin/inner',
            '}',
            'php "$INNER"',
            '',
        ]));

        self::assertSame([], $byPath);
    }

    /** A line after one ending in `\` is the same command's argument, not a command of its own. */
    public function testAContinuationLineIsNoNewCommand(): void
    {
        $byPath = self::launches(implode("\n", [
            'FIX=tests/fixtures',
            "awk '{ print }' \\",
            '    "$FIX/pr-362.diff" >out',
            'sudo \\',
            '    php bin/continued',
            '"$FIX/run.sh"',
            '',
        ]));

        self::assertSame(['bin/continued' => 4, 'tests/fixtures/run.sh' => 6], $byPath);
    }

    /** Printed text stays printed on a continuation line; a runner's continued command still launches. */
    public function testPrintedTextIsMaskedAcrossContinuationLines(): void
    {
        $result = (new ShellManifest())->read('run.sh', '/unused', implode("\n", [
            'echo x \\',
            '  tools/a.php',
            'sudo \\',
            'php tools/b.php',
            "printf 'src/Foo.php'",
            '',
        ]));

        self::assertSame([['path' => 'tools/b.php', 'line' => 3]], $result['launches']);
        self::assertSame(['tools/b.php'], $result['entry_points']);
    }

    /** An inline `cd` on the first line of a continued command anchors the paths on its later lines too. */
    public function testAJoinedCommandKeepsTheAnchorsOfItsFirstLine(): void
    {
        $result = (new ShellManifest())->read('run.sh', '/unused', implode("\n", [
            'cd server && npx tsx src/scripts/reset.ts \\',
            '  --force',
            '',
        ]));

        self::assertContains('server/src/scripts/reset.ts', array_column($result['launches'], 'path'));
        self::assertContains('server/src/scripts/reset.ts', $result['entry_points']);
        self::assertSame(1, $result['launches'][array_search('server/src/scripts/reset.ts', array_column($result['launches'], 'path'), true)]['line']);
    }

    /** A continuation broken by a heredoc body still names its path at its first line. */
    public function testAContinuationBrokenByAHeredocKeepsItsFirstLine(): void
    {
        $result = (new ShellManifest())->read('run.sh', '/unused', implode("\n", [
            'php tools/a.php <<EOF \\',
            'body',
            'EOF',
            'php tools/b.php',
            '',
        ]));

        self::assertContains(['path' => 'tools/a.php', 'line' => 1], $result['launches']);
        self::assertContains(['path' => 'tools/b.php', 'line' => 4], $result['launches']);
    }

    /** A continuation at the end of the file still names its path. */
    public function testAContinuationAtTheEndOfTheFileStillLaunches(): void
    {
        $result = (new ShellManifest())->read('run.sh', '/unused', "echo hi\nphp tools/x.php \\");

        self::assertContains(['path' => 'tools/x.php', 'line' => 2], $result['launches']);
        self::assertContains('tools/x.php', $result['entry_points']);
    }

    /** A variable holding several words (`exec $infection`) names no single path. */
    public function testAVariableHoldingSeveralWordsNamesNothing(): void
    {
        $byPath = self::launches(implode("\n", [
            'infection="bin/infection --threads=4"',
            'exec $infection',
            'single="bin/single"',
            'exec $single',
            '',
        ]));

        self::assertSame(['bin/single' => 4], $byPath);
    }

    /** @return array<string, int> each launched path's first line, for a script at the root */
    private static function launches(string $contents): array
    {
        return array_column((new ShellManifest())->read('run.sh', '/unused', $contents)['launches'], 'line', 'path');
    }
}
