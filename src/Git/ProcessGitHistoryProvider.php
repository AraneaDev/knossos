<?php

declare(strict_types=1);

namespace Knossos\Git;

use Closure;
use Knossos\Scanner\Protocol\RelativePath;
use RuntimeException;
use Throwable;

/**
 * Reads history by running `git`, under a deadline and with bounded output.
 *
 * Shells out rather than linking a Git library: the binary is already required, and
 * its output is a stable contract. The deadline matters because a huge or
 * pathological history would otherwise hang a query.
 *
 * Paths are relative to the project root, and only commits that touch the
 * project count, also for a project in a subdirectory of its repository: git
 * runs there (`-C`), `--relative` strips the directory and the `.` pathspec
 * keeps sibling packages' commits out of the max_commits budget. The log is
 * read NUL-separated ({@see GitLogRecords}), so a path git would quote keeps
 * its real name.
 */
final readonly class ProcessGitHistoryProvider implements GitHistoryProvider
{
    /** What every commit header in the log starts with, after the NUL the format puts before it; the fields follow it. */
    private const MARKER = "KNOSSOS_COMMIT\x1f";

    /** What the commit count is divided by for the one retry after a log that outgrew the output limit. */
    private const FEWER_COMMITS_DIVISOR = 10;

    private GitProcessRunnerInterface $runner;
    private Closure $clock;

    public function __construct(int $maxOutputBytes = 2_000_000, int $maxErrorBytes = 65_536, ?GitProcessRunnerInterface $runner = null, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn(): int => hrtime(true);
        $this->runner = $runner ?? new GitProcessRunner($maxOutputBytes, $maxErrorBytes);
    }

    /** {@inheritDoc} */
    public function history(string $projectRoot, int $sinceDays, int $maxCommits, int $timeoutMs): array
    {
        if ($sinceDays < 1 || $sinceDays > 3650) {
            throw new RuntimeException('since_days must be between 1 and 3650.');
        }
        if ($maxCommits < 1 || $maxCommits > 5000) {
            throw new RuntimeException('max_commits must be between 1 and 5000.');
        }
        $deadline = ($this->clock)() + $timeoutMs * 1_000_000;
        $git = GitCommand::checked($projectRoot, $timeoutMs);
        try {
            return $this->parse($this->log($git, $sinceDays, $maxCommits + 1, GitTimeout::remaining($deadline, ($this->clock)())), $maxCommits);
        } catch (GitOutputLimitExceeded $tooLarge) {
            // The log grows with the commits asked for and the files each one
            // touched. A tenth of the commits is an answer that says it was
            // cut, which ranks better than no change signal at all.
            $fewer = intdiv($maxCommits, self::FEWER_COMMITS_DIVISOR);
            if ($fewer < 1) {
                throw $tooLarge;
            }
            try {
                return ['truncated' => true] + $this->parse($this->log($git, $sinceDays, $fewer, GitTimeout::remaining($deadline, ($this->clock)())), $fewer);
            } catch (GitOutputLimitExceeded) {
                throw $tooLarge;
            }
        }
    }

    /**
     * The `git log -z` output for the newest `$count` commits in the window.
     *
     * @param non-empty-list<string> $git the git prefix that runs in the project root
     */
    private function log(array $git, int $sinceDays, int $count, int $timeoutMs): string
    {
        return $this->runner->run([
            ...$git, 'log',
            '--since=' . $sinceDays . ' days ago', '--max-count=' . $count,
            '--format=%x00KNOSSOS_COMMIT%x1f%H%x1f%aI%x1f%at%x1f%ae', '-z', '--name-only', '--no-renames', '--relative', '--', '.',
        ], $timeoutMs, 'history');
    }

    /**
     * Parse `git log -z` output into commit records.
     *
     * Paths come back exactly as git wrote them, so `"`, a backslash and a
     * leading or trailing space survive. Each still has to pass
     * {@see RelativePath::assertValid()}, which refuses a backslash and
     * control characters such as tab and newline: such a path is skipped
     * whole, never split into fragments credited to other files. Discovery
     * skips those names too, so the graph never holds them.
     *
     * @return array{files: array<string, array{commit_count: int, authors: list<string>, last_changed_at: string}>, commits_examined: int, truncated: bool}
     */
    private function parse(string $output, int $maxCommits): array
    {
        $commits = [];
        foreach (GitLogRecords::parse($output, self::MARKER) as $record) {
            $fields = $record['fields'];
            if (count($fields) !== 4) {
                // A malformed header drops the paths that follow it: they
                // belong to the commit it failed to describe, never to the
                // commit before it.
                continue;
            }
            $paths = [];
            foreach ($record['paths'] as $path) {
                try {
                    RelativePath::assertValid($path, 'Git path');
                } catch (Throwable) {
                    continue;
                }
                $paths[$path] = true;
            }
            // The hash (field 0) is read but not kept: nothing in the answer names a commit.
            $commits[] = [
                'changed_at' => $fields[1],
                // %aI carries the author's local UTC offset, so comparing
                // those strings orders 10:00+02:00 (08:00Z) above
                // 09:00+00:00 (09:00Z). Order on the epoch instead and
                // present the ISO string.
                'changed_epoch' => (int) $fields[2],
                'author' => $fields[3],
                'paths' => $paths,
            ];
        }
        $truncated = count($commits) > $maxCommits;
        $commits = array_slice($commits, 0, $maxCommits);
        $files = [];
        foreach ($commits as $commit) {
            foreach (array_keys($commit['paths']) as $path) {
                $files[$path] ??= ['commit_count' => 0, 'authors' => [], 'last_changed_at' => '', 'last_changed_epoch' => 0];
                ++$files[$path]['commit_count'];
                $files[$path]['authors'][$commit['author']] = true;
                if ($commit['changed_epoch'] > $files[$path]['last_changed_epoch']) {
                    $files[$path]['last_changed_epoch'] = $commit['changed_epoch'];
                    $files[$path]['last_changed_at'] = $commit['changed_at'];
                }
            }
        }
        foreach ($files as &$file) {
            $file['authors'] = array_keys($file['authors']);
            sort($file['authors'], SORT_STRING);
            // Internal ordering key; the public shape carries the ISO string only.
            unset($file['last_changed_epoch']);
        }
        unset($file);
        ksort($files, SORT_STRING);
        return ['files' => $files, 'commits_examined' => count($commits), 'truncated' => $truncated];
    }
}
