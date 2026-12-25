<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Git;

use Knossos\Git\GitProcessRunnerInterface;
use Knossos\Git\ProcessGitWorkingTreeProvider;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * Mock-based unit tests for Git process providers.
 *
 * Uses anonymous-class mocks of GitProcessRunnerInterface to test
 * argument validation, git-output parsing, and edge cases without
 * requiring a real Git repository on disk.
 */
#[Group('git')]
final class ProcessGitProviderTest extends KnossosTestCase
{
    private string $existingDir;

    protected function setUp(): void
    {
        $this->existingDir = sys_get_temp_dir();
    }

    // ── ProcessGitWorkingTreeProvider ────────────────────────────────

    public function testChangesRejectsInvalidMaxFiles(): void
    {
        $provider = new ProcessGitWorkingTreeProvider(runner: $this->mockRunner(''));
        assertThrows(fn() => $provider->changes($this->existingDir, null, 0, 100), RuntimeException::class);
        assertThrows(fn() => $provider->changes($this->existingDir, null, 1001, 100), RuntimeException::class);
    }

    public function testChangesRejectsInvalidTimeout(): void
    {
        $provider = new ProcessGitWorkingTreeProvider(runner: $this->mockRunner(''));
        assertThrows(fn() => $provider->changes($this->existingDir, null, 1, 0), RuntimeException::class);
        assertThrows(fn() => $provider->changes($this->existingDir, null, 1, 5001), RuntimeException::class);
    }

    public function testChangesRejectsNonExistentRoot(): void
    {
        $provider = new ProcessGitWorkingTreeProvider(runner: $this->mockRunner(''));
        assertThrows(
            fn() => $provider->changes('/knossos/does-not-exist-12345', null, 1, 100),
            RuntimeException::class,
        );
    }

    public function testChangesRejectsInvalidBaseRef(): void
    {
        $provider = new ProcessGitWorkingTreeProvider(runner: $this->mockRunner(''));
        assertThrows(
            fn() => $provider->changes($this->existingDir, '--bad-ref', 1, 100),
            RuntimeException::class,
        );
    }

    public function testChangesRejectsABaseRefEndingInALineBreakBeforeGitRuns(): void
    {
        $runner = new class implements GitProcessRunnerInterface {
            public int $calls = 0;

            public function run(array $command, int $timeoutMs, string $operation): string
            {
                ++$this->calls;

                return str_repeat('a', 40);
            }
        };
        $provider = new ProcessGitWorkingTreeProvider(runner: $runner);
        $error = captureThrows(fn() => $provider->changes($this->existingDir, "main\n", 10, 100), RuntimeException::class);
        assertSame('base_ref contains unsupported characters.', $error->getMessage());
        assertSame(0, $runner->calls);
    }

    public function testChangesRejectsBaseRefThatDoesNotResolve(): void
    {
        $mock = $this->mockRunner('not-a-commit-hash');
        $provider = new ProcessGitWorkingTreeProvider(runner: $mock);
        assertThrows(
            fn() => $provider->changes($this->existingDir, 'HEAD~1', 10, 100),
            RuntimeException::class,
        );
    }

    public function testChangesReturnsEmptyForCleanWorkingTree(): void
    {
        $mock = $this->mockRunner('a' . str_repeat('b', 39) . "\n");
        $provider = new ProcessGitWorkingTreeProvider(runner: $mock);
        $result = $provider->changes($this->existingDir, 'HEAD', 10, 100);

        assertSame([], $result['paths']);
        assertSame([], $result['renames']);
        assertSame(false, $result['truncated']);
    }

    public function testChangesWithMovedAndUntrackedFiles(): void
    {
        // Mock that returns appropriate output based on the command pattern
        $mock = new class implements GitProcessRunnerInterface {
            public function run(array $command, int $timeoutMs, string $operation): string
            {
                $subcommand = $command[(int) array_search('-C', $command, true) + 2] ?? '';
                // rev-parse: returns a 40-char hex hash
                if ($subcommand === 'rev-parse') {
                    return 'abcdef1234567890abcdef1234567890abcdef12';
                }
                // git diff: returns changes
                if ($subcommand === 'diff') {
                    return "M\x0src/InvoiceService.php\x0" .
                        "R100\x0src/OldCheckout.php\x0src/Checkout.php\x0";
                }
                // git ls-files: returns untracked
                return "src/NEW_FILE.php\x0src/another.php\x0";
            }
        };

        // baseRef !== null → rev-parse + diff + ls-files: untracked files count against any ref (preflight F5)
        $provider = new ProcessGitWorkingTreeProvider(runner: $mock);
        $result = $provider->changes($this->existingDir, 'HEAD', 10, 100);

        assertSame(['src/Checkout.php', 'src/InvoiceService.php', 'src/NEW_FILE.php', 'src/OldCheckout.php', 'src/another.php'], $result['paths']);
        assertSame([['from' => 'src/OldCheckout.php', 'to' => 'src/Checkout.php']], $result['renames']);
        assertSame(false, $result['truncated']);

        // baseRef = null → diff + ls-files (no rev-parse)
        $result2 = $provider->changes($this->existingDir, null, 10, 100);

        $this->assertContains('src/NEW_FILE.php', $result2['paths']);
        $this->assertContains('src/another.php', $result2['paths']);
    }

    public function testChangesTruncatesWhenExceedingMaxFiles(): void
    {
        $mock = $this->mockRunner(
            "M\x0src/a.php\x0" .
            "M\x0src/b.php\x0" .
            "M\x0src/c.php\x0",
        );
        $provider = new ProcessGitWorkingTreeProvider(runner: $mock);
        $result = $provider->changes($this->existingDir, null, 2, 100);

        $this->assertCount(2, $result['paths']);
        assertSame(true, $result['truncated']);
    }

    public function testChangesFiltersInvalidPathsFromOutput(): void
    {
        // Mock returns diff output and empty ls-files output to avoid
        // ls-files tokens creating spurious paths from diff status codes.
        $mock = new class implements GitProcessRunnerInterface {
            public function run(array $command, int $timeoutMs, string $operation): string
            {
                $subcommand = $command[(int) array_search('-C', $command, true) + 2] ?? '';
                if ($subcommand === 'ls-files') {
                    return '';  // no untracked files
                }
                // diff output with an empty path after M status
                // Empty string fails RelativePath::assertValid
                return "M\x0src/valid.php\x0M\x0\x0";
            }
        };
        $provider = new ProcessGitWorkingTreeProvider(runner: $mock);
        $result = $provider->changes($this->existingDir, null, 10, 100);

        assertSame(['src/valid.php'], $result['paths']);
    }

    // ── ProcessGitHistoryProvider ────────────────────────────────────

    // ── Scope: a project in a repository subdirectory ────────────────

    /**
     * Without --relative and a pathspec, git printed repository-root paths and
     * included sibling packages, so a project in a subdirectory matched none of
     * its own changed files.
     */
    public function testWorkingTreeDiffIsScopedToTheProjectDirectory(): void
    {
        $runner = new RecordingGitRunner(static fn(array $command): string => in_array('rev-parse', $command, true) ? str_repeat('a', 40) . "\n" : '');
        (new ProcessGitWorkingTreeProvider(runner: $runner))->changes($this->existingDir, null, 10, 100);

        $diffs = $runner->commandsWith('diff');
        assertSame(1, count($diffs));
        assertSame(true, in_array('--relative', $diffs[0], true));
        assertSame(['--', '.'], array_slice($diffs[0], -2));
        $listings = $runner->commandsWith('ls-files');
        assertSame(1, count($listings));
        assertSame(['--', '.'], array_slice($listings[0], -2));
    }

    /**
     * A project one and two levels below the repository root sees only its own
     * changes, relative to its own root; a rename from a sibling package into
     * the project reads as an add. The repository-root project is unchanged.
     */
    public function testANestedProjectSeesOnlyItsOwnChangesRelativeToItsRoot(): void
    {
        $repo = $this->gitRepository();
        try {
            $this->writeFiles($repo, ['pkg/src/x.ts' => "x\n", 'other/y.ts' => "y\n", 'pkg/deep/sub/z.ts' => "z\n"]);
            $this->git($repo, ['add', '.']);
            $this->git($repo, ['commit', '--quiet', '-m', 'first']);
            $this->writeFiles($repo, ['pkg/src/x.ts' => "x2\n", 'other/y.ts' => "y2\n", 'pkg/deep/sub/z.ts' => "z2\n", 'pkg/new.ts' => "n\n"]);
            $this->git($repo, ['mv', 'other/y.ts', 'pkg/moved.ts']);
            $provider = new ProcessGitWorkingTreeProvider();

            $nested = $provider->changes($repo . '/pkg', null, 100, 5000);
            assertSame(['deep/sub/z.ts', 'moved.ts', 'new.ts', 'src/x.ts'], $nested['paths']);
            assertSame([], $nested['renames']);
            assertSame(['sub/z.ts'], $provider->changes($repo . '/pkg/deep', null, 100, 5000)['paths']);
            $whole = $provider->changes($repo, null, 100, 5000)['paths'];
            foreach (['pkg/src/x.ts', 'pkg/moved.ts', 'pkg/new.ts', 'pkg/deep/sub/z.ts', 'other/y.ts'] as $path) {
                $this->assertContains($path, $whole);
            }
        } finally {
            $this->removeTempTree($repo);
        }
    }

    /** A rename takes three tokens: the entry after it is read from the right place. */
    public function testAnEntryAfterARenameIsReadInStep(): void
    {
        $runner = new RecordingGitRunner(static fn(array $command): string => match (true) {
            in_array('rev-parse', $command, true) => str_repeat('a', 40),
            in_array('diff', $command, true) => "R090\0src/old.php\0src/new.php\0M\0src/other.php\0",
            default => '',
        });
        $result = (new ProcessGitWorkingTreeProvider(runner: $runner))->changes($this->existingDir, null, 10, 100);

        assertSame(['src/new.php', 'src/old.php', 'src/other.php'], $result['paths']);
        assertSame([['from' => 'src/old.php', 'to' => 'src/new.php']], $result['renames']);
    }

    /** A rename whose source is no valid project path is no rename: the target alone is listed, as an add. */
    public function testARenameFromAnInvalidPathIsListedAsAnAdd(): void
    {
        $runner = new RecordingGitRunner(static fn(array $command): string => match (true) {
            in_array('rev-parse', $command, true) => str_repeat('a', 40),
            in_array('diff', $command, true) => "R100\0../outside.php\0src/x.php\0",
            default => '',
        });
        $result = (new ProcessGitWorkingTreeProvider(runner: $runner))->changes($this->existingDir, null, 10, 100);

        assertSame([['src/x.php'], []], [$result['paths'], $result['renames']]);
    }

    /** A base ref is resolved to the commit it names (`^{commit}`), so a tag peels to its commit. */
    public function testABaseRefIsPeeledToItsCommit(): void
    {
        $runner = new RecordingGitRunner(static fn(array $command): string => in_array('rev-parse', $command, true) ? str_repeat('b', 40) : '');
        (new ProcessGitWorkingTreeProvider(runner: $runner))->changes($this->existingDir, 'v1.0', 10, 100);

        assertSame([['rev-parse', '--is-inside-work-tree'], ['rev-parse', '--verify', 'v1.0^{commit}']], [array_slice($runner->commandsWith('rev-parse')[0], -2), array_slice($runner->commandsWith('rev-parse')[1], -3)]);
        assertSame([str_repeat('b', 40), '--', '.'], array_slice($runner->commandsWith('diff')[0], -3));
    }

    // ── A branch with no commit yet ──────────────────────────────────

    /**
     * Before the first commit `HEAD` names nothing, so `diff HEAD` failed and
     * the working tree read as "git unavailable". The index is compared with
     * nothing instead (every staged file is an add), then the worktree with
     * the index.
     */
    public function testAnUnbornBranchIsDiffedThroughTheIndexInsteadOfHead(): void
    {
        $runner = new RecordingGitRunner(static function (array $command): string {
            if (in_array('--verify', $command, true)) {
                throw new RuntimeException('fatal: Needed a single revision');
            }
            if (in_array('--cached', $command, true)) {
                return "A\0src/staged.ts\0";
            }

            return in_array('diff', $command, true) ? "M\0src/staged.ts\0D\0src/gone.ts\0" : "src/untracked.ts\0";
        });
        $result = (new ProcessGitWorkingTreeProvider(runner: $runner))->changes($this->existingDir, null, 10, 100);

        assertSame(['src/gone.ts', 'src/staged.ts', 'src/untracked.ts'], $result['paths']);
        $diffs = $runner->commandsWith('diff');
        assertSame(2, count($diffs));
        assertSame([true, false], [in_array('--cached', $diffs[0], true), in_array('--cached', $diffs[1], true)]);
        foreach ($diffs as $diff) {
            assertSame(false, in_array('HEAD', $diff, true));
            assertSame(true, in_array('--relative', $diff, true));
            assertSame(['--', '.'], array_slice($diff, -2));
        }
    }

    /** An empty answer to `rev-parse --verify -q HEAD`, a bare line break included, is the same unborn branch as a failed one. */
    public function testAnEmptyHeadAnswerIsTreatedAsAnUnbornBranch(): void
    {
        $runner = new RecordingGitRunner(static fn(array $command): string => in_array('rev-parse', $command, true) ? "\n" : '');
        (new ProcessGitWorkingTreeProvider(runner: $runner))->changes($this->existingDir, null, 10, 100);

        $diffs = $runner->commandsWith('diff');
        assertSame(2, count($diffs));
        assertSame(true, in_array('--cached', $diffs[0], true));
    }

    /** A born branch keeps the single diff against the commit HEAD resolved to. */
    public function testABornBranchIsDiffedAgainstHead(): void
    {
        $hash = str_repeat('c', 40);
        $runner = new RecordingGitRunner(static fn(array $command): string => in_array('rev-parse', $command, true) ? $hash . "\n" : '');
        (new ProcessGitWorkingTreeProvider(runner: $runner))->changes($this->existingDir, null, 10, 100);

        $revParse = $runner->commandsWith('rev-parse');
        assertSame(['git', '-c', 'core.quotePath=false', '--no-optional-locks', '--no-pager', '--literal-pathspecs', '-C', (string) realpath($this->existingDir), 'rev-parse', '--verify', '-q', 'HEAD'], $revParse[1]);
        $diffs = $runner->commandsWith('diff');
        assertSame(1, count($diffs));
        assertSame(false, in_array('--cached', $diffs[0], true));
        assertSame(true, in_array('HEAD', $diffs[0], true));
    }

    public function testStagedAndUntrackedFilesAreListedBeforeTheFirstCommit(): void
    {
        $repo = $this->gitRepository();
        try {
            $this->writeFiles($repo, ['a.ts' => "a\n"]);
            $this->git($repo, ['add', 'a.ts']);
            $this->writeFiles($repo, ['b.ts' => "b\n"]);

            $result = (new ProcessGitWorkingTreeProvider())->changes($repo, null, 100, 5000);

            assertSame(['a.ts', 'b.ts'], $result['paths']);
            assertSame(false, $result['truncated']);
        } finally {
            $this->removeTempTree($repo);
        }
    }

    /**
     * Discovery reads only the tree's own .gitignore files, so a file matched
     * by .git/info/exclude alone is scanned. --exclude-standard also applied
     * that machine-local file, so such a file vanished from the untracked list
     * while the graph held it.
     */
    public function testUntrackedFilesFollowTheTreesGitignoreOnly(): void
    {
        $repo = $this->gitRepository();
        try {
            $this->writeFiles($repo, ['.gitignore' => "ignored.ts\n", 'local.ts' => "l\n", 'ignored.ts' => "i\n"]);
            file_put_contents($repo . '/.git/info/exclude', "local.ts\n", FILE_APPEND);

            $paths = (new ProcessGitWorkingTreeProvider())->changes($repo, null, 100, 5000)['paths'];

            assertSame(true, in_array('local.ts', $paths, true), 'A path excluded only on this machine is still part of the tree.');
            assertSame(false, in_array('ignored.ts', $paths, true), 'The tree\'s own .gitignore still applies.');
        } finally {
            $this->removeTempTree($repo);
        }
    }

    public function testANestedProjectBeforeTheFirstCommitSeesOnlyItsOwnFiles(): void
    {
        $repo = $this->gitRepository();
        try {
            $this->writeFiles($repo, ['pkg/a.ts' => "a\n", 'top.ts' => "t\n"]);
            $this->git($repo, ['add', 'pkg/a.ts', 'top.ts']);

            assertSame(['a.ts'], (new ProcessGitWorkingTreeProvider())->changes($repo . '/pkg', null, 100, 5000)['paths']);
        } finally {
            $this->removeTempTree($repo);
        }
    }

    // ── Paths git would quote ────────────────────────────────────────

    // ── Helpers ──────────────────────────────────────────────────────

    /**
     * What `git log -z --name-only` prints for these commits: each header
     * between NULs (the format starts with one), a newline, then each path
     * NUL-terminated.
     *
     * @param list<array{0: string, 1: list<string>}> $commits
     */
    private static function logOutput(array $commits): string
    {
        $output = '';
        foreach ($commits as [$header, $paths]) {
            $output .= "\0" . $header . "\0" . ($paths === [] ? '' : "\n" . implode("\0", $paths) . "\0");
        }

        return $output;
    }

    /** A fresh, empty repository under the temporary directory; skips the test without git. */
    private function gitRepository(): string
    {
        if (self::locateGit() === null) {
            self::markTestSkipped('git is not available on this host.');
        }
        $repo = self::scratchPath('knossos-stale-git');
        mkdir($repo, 0o700, true);
        $this->git($repo, ['init', '--quiet']);

        return (string) realpath($repo);
    }

    /** @param list<string> $args */
    private function git(string $repo, array $args): void
    {
        $this->runFixtureCommand(['git', '-C', $repo, '-c', 'user.name=Knossos Test', '-c', 'user.email=test@example.test', '-c', 'commit.gpgsign=false', ...$args]);
    }

    /** @param array<string, string> $files */
    private function writeFiles(string $root, array $files): void
    {
        foreach ($files as $path => $content) {
            if (!is_dir(dirname($root . '/' . $path))) {
                mkdir(dirname($root . '/' . $path), 0o700, true);
            }
            file_put_contents($root . '/' . $path, $content);
        }
    }

    private function mockRunner(string $returnValue): GitProcessRunnerInterface
    {
        return new class ($returnValue) implements GitProcessRunnerInterface {
            public function __construct(private readonly string $returnValue) {}

            public function run(array $command, int $timeoutMs, string $operation): string
            {
                return $this->returnValue;
            }
        };
    }
}
