<?php

declare(strict_types=1);

namespace Knossos\Git;

use Closure;
use Knossos\Scanner\Protocol\RelativePath;
use RuntimeException;
use Throwable;

/**
 * Reads the working-tree diff by running `git`, under the same deadline and output caps.
 *
 * Every path is relative to the project root and inside it, also for a project
 * in a subdirectory of its repository: git runs there (`-C`), `--relative`
 * strips the directory from what it prints and the `.` pathspec drops sibling
 * packages. A rename from outside the project into it reads as an add, because
 * `--relative` filters the other side of the pair out.
 *
 * On a branch with no commit yet `HEAD` names nothing, so the index is
 * compared with nothing (every staged file is an add) and the worktree with
 * the index, instead of failing.
 *
 * `timeout_ms` bounds the whole query, not each command in it: every git
 * command is given what is left of one deadline set when the query starts,
 * so the five or six it runs together stay within the budget.
 */
final readonly class ProcessGitWorkingTreeProvider implements GitWorkingTreeProvider
{
    private GitProcessRunnerInterface $runner;

    /** @var Closure(): int nanosecond clock */
    private Closure $clock;

    /**
     * Sized for a listing by default. The untracked listing names every file
     * no `.gitignore` in the tree excludes, so a directory ignored only by
     * `.git/info/exclude` or a global ignore is listed file by file, and the
     * `max_files` bound can only be applied to an answer that was read.
     *
     * @param (Closure(): int)|null $clock nanosecond clock, injectable so the shared deadline is testable
     */
    public function __construct(int $maxOutputBytes = GitListingRunner::OUTPUT_BYTES, int $maxErrorBytes = 65_536, ?GitProcessRunnerInterface $runner = null, ?Closure $clock = null)
    {
        $this->runner = $runner ?? new GitProcessRunner($maxOutputBytes, $maxErrorBytes);
        $this->clock = $clock ?? static fn(): int => hrtime(true);
    }

    /** {@inheritDoc} */
    public function changes(string $projectRoot, ?string $baseRef, int $maxFiles, int $timeoutMs): array
    {
        if ($maxFiles < 1 || $maxFiles > 1000) {
            throw new RuntimeException('max_files must be between 1 and 1000.');
        }
        $deadline = ($this->clock)() + $timeoutMs * 1_000_000;
        $git = GitCommand::checked($projectRoot, $timeoutMs);
        if ($baseRef !== null && preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/@{}~^:+-]{0,199}$/D', $baseRef) !== 1) {
            throw new RuntimeException('base_ref contains unsupported characters.');
        }
        $this->assertWorkTree($git, $this->left($deadline));
        $diff = [...$git, 'diff', '--name-status', '-z', '--no-ext-diff', '--find-renames', '--relative'];
        $paths = [];
        $renames = [];
        $born = true;
        if ($baseRef !== null) {
            $revision = trim($this->runner->run([...$git, 'rev-parse', '--verify', $baseRef . '^{commit}'], $this->left($deadline), 'working-tree query'));
            if (preg_match('/^[a-f0-9]{40,64}$/D', $revision) !== 1) {
                throw new RuntimeException('base_ref did not resolve to a commit.');
            }
            $this->collect($this->runner->run([...$diff, $revision, '--', '.'], $this->left($deadline), 'working-tree query'), $paths, $renames);
        } elseif ($this->born($git, $this->left($deadline))) {
            $this->collect($this->runner->run([...$diff, 'HEAD', '--', '.'], $this->left($deadline), 'working-tree query'), $paths, $renames);
        } else {
            $born = false;
            $this->collect($this->runner->run([...$diff, '--cached', '--', '.'], $this->left($deadline), 'working-tree query'), $paths, $renames);
            $this->collect($this->runner->run([...$diff, '--', '.'], $this->left($deadline), 'working-tree query'), $paths, $renames);
        }
        // Untracked files changed against any ref, as Momus's `gitChangedPaths` lists them.
        foreach (explode("\0", $this->runner->run([
            // The tree's own .gitignore files only, as discovery reads them; not
            // .git/info/exclude, which belongs to one machine's checkout.
            ...$git, 'ls-files', '--others', '--exclude-per-directory=.gitignore', '-z', '--', '.',
        ], $this->left($deadline), 'working-tree query')) as $path) {
            if ($path === '') {
                continue;
            }
            try {
                RelativePath::assertValid($path, 'Git untracked path');
                $paths[$path] = true;
            } catch (Throwable) {
            }
        }
        // Keyed by path, so a path of digits alone ("123") came back an int:
        // strings again before anything typed for a path reads them.
        $paths = array_map('strval', array_keys($paths));
        sort($paths, SORT_STRING);
        $truncated = count($paths) > $maxFiles;
        return ['paths' => array_slice($paths, 0, $maxFiles), 'renames' => $renames, 'truncated' => $truncated, 'born' => $born];
    }

    /**
     * What is left of the query's deadline for the next git command, in
     * whole milliseconds. Stop before launching another process on exhaustion.
     */
    private function left(int $deadline): int
    {
        return GitTimeout::remaining($deadline, ($this->clock)());
    }

    /**
     * Fail unless the project root is in a work tree. Outside one `git diff`
     * turns into `diff --no-index` and fails with its usage text; this fails
     * first, with git's own "not a git repository", and reads a "false"
     * (git run inside a `.git` directory) as no work tree too (G6-08a).
     *
     * @param non-empty-list<string> $git the git prefix that runs in the project root
     *
     * @throws NotAWorkTree when the check fails or answers anything but "true"
     */
    private function assertWorkTree(array $git, int $timeoutMs): void
    {
        try {
            $inside = trim($this->runner->run([...$git, 'rev-parse', '--is-inside-work-tree'], $timeoutMs, 'working-tree query'));
        } catch (GitTimeout $timeout) {
            throw $timeout;
        } catch (Throwable $error) {
            throw new NotAWorkTree($error->getMessage(), previous: $error);
        }
        if ($inside === 'false') {
            throw new NotAWorkTree('Git working-tree query unavailable: not inside a git work tree.');
        }
    }

    /**
     * Whether the checked-out branch has a commit: false on a branch with no
     * commit yet, where `rev-parse --verify -q HEAD` fails or prints nothing.
     *
     * @param non-empty-list<string> $git the git prefix that runs in the project root
     */
    private function born(array $git, int $timeoutMs): bool
    {
        try {
            return trim($this->runner->run([...$git, 'rev-parse', '--verify', '-q', 'HEAD'], $timeoutMs, 'working-tree query')) !== '';
        } catch (GitTimeout $timeout) {
            throw $timeout;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Adds the valid paths of one `diff --name-status -z` output to `$paths`,
     * and each rename whose two sides are both valid to `$renames`.
     *
     * @param array<string, true> $paths
     * @param list<array{from: string, to: string}> $renames
     */
    private function collect(string $output, array &$paths, array &$renames): void
    {
        // The NUL that ends the last entry leaves one empty token, which fails validation like any empty path.
        $tokens = explode("\0", $output);
        for ($index = 0; $index < count($tokens);) {
            $status = $tokens[$index++] ?? '';
            $from = $tokens[$index++] ?? '';
            $to = str_starts_with($status, 'R') || str_starts_with($status, 'C') ? ($tokens[$index++] ?? '') : null;
            foreach ($to === null ? [$from] : [$from, $to] as $path) {
                try {
                    RelativePath::assertValid($path, 'Git changed path');
                    $paths[$path] = true;
                } catch (Throwable) {
                }
            }
            if ($to !== null && isset($paths[$from], $paths[$to])) {
                $renames[] = ['from' => $from, 'to' => $to];
            }
        }
    }
}
