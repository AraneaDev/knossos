<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Git\GitCommand;
use Knossos\Git\GitProcessRunner;
use Knossos\Git\GitProcessRunnerInterface;
use Knossos\Git\GitWorkingTreeProvider;
use Knossos\Git\NotAWorkTree;
use Knossos\Git\ProcessGitWorkingTreeProvider;
use Knossos\Scan\ScanLedger;
use Knossos\Scan\ScanLedgerSpan;
use PDO;
use Throwable;

/**
 * Everything that changed in a project since a session started, whoever
 * changed it: the session's own turns and subagents, the person's editor, a
 * git checkout, another session. Read from the {@see ScanLedger} the live
 * watcher (and every other recorded writer) keeps, never by scanning.
 *
 * Each file a recorded scan since `$since` changed is compared with what the
 * graph holds now: changed, added, or deleted, and a file put back as it was
 * is left out. Each comes with its dependents and boundaries, and the tests
 * that reach the files still there; every list is bounded and says when it
 * was cut. When the ledger cannot account for every scan since `$since` (one
 * was not recorded, or the session began before the oldest scan the ledger
 * still holds), `complete` is false. The files are then those changed since
 * the oldest snapshot the ledger can still answer for, which `reached` names
 * with when its scan was recorded (Unix seconds), so the caller can say so;
 * with no such snapshot, `reached` is null and no file is listed. When
 * `$since` lies among scans the ledger has merged, the files are those its
 * later scans changed and `start_approximate` is true
 * ({@see ScanLedger::since()}).
 *
 * Each file still there says how many test files reach it (`tests`, at
 * most {@see FileTestReach::COUNTED}) where that is known: the most depended
 * on first, within {@see FileTestReach}'s cap and deadline, so the pane can
 * mark a changed file no test reaches.
 *
 * Each file also names the snapshots the recorded scans that changed it
 * produced (`scans`, the newest {@see self::MAX_SCANS} in recording order),
 * so the caller can tell a change its own session's scans took in from one
 * scanned while it was idle. `scans` lists the recorded scans since
 * `$since` themselves, in recording order, the newest
 * {@see self::MAX_TIMELINE} (`scans_truncated` past that): the snapshot
 * each produced, when (Unix seconds) and how many files it changed, so the
 * pane can draw the session's scans as a timeline.
 *
 * {@see self::workingChanges()} answers the same envelope from git instead
 * of the ledger: what is not committed yet, counted from `HEAD`.
 */
final readonly class SessionChangesService
{
    /** Files listed, most dependents first. */
    public const MAX_FILES = 200;

    /** Tests listed, strongest support first. */
    public const MAX_TESTS = 50;

    /** Scans named per file, the newest kept: a file changed more often than this is still told by its latest. */
    public const MAX_SCANS = ScanLedgerSpan::SCANS_PER_FILE;

    /** Scans listed in the timeline, the newest kept. */
    public const MAX_TIMELINE = 60;

    /** Files the test search starts from: the most depended on, past it the rest are left to the turn briefs. */
    private const MAX_TEST_SOURCES = 100;

    /** Bounds one git question, in milliseconds (the provider's own ceiling). */
    private const GIT_TIMEOUT_MS = 5000;

    private GitProcessRunnerInterface $runner;

    private GitWorkingTreeProvider $git;

    /** The real git runner and provider by default; a test double replaces either. */
    public function __construct(private PDO $pdo, ?GitProcessRunnerInterface $runner = null, ?GitWorkingTreeProvider $git = null, private ?QueryServices $services = null)
    {
        $this->runner = $runner ?? new GitProcessRunner();
        $this->git = $git ?? new ProcessGitWorkingTreeProvider(runner: $this->runner);
    }

    /**
     * The changes since snapshot `$since` in the project that owns `$path`.
     *
     * @return array<string, mixed>
     */
    public function changes(string $path, string $since): array
    {
        return PaneProject::answer($this->pdo, $path, self::envelope($since), fn(array $project, array $envelope): array => $this->changesIn($project['id'], $project['root'], $since, $envelope));
    }

    /**
     * The changes since snapshot `$since` in the scanned project `$projectId` at `$root`, in `$envelope`.
     *
     * @param array<string, mixed> $envelope
     *
     * @return array<string, mixed>
     */
    private function changesIn(string $projectId, string $root, string $since, array $envelope): array
    {
        $ledger = new ScanLedger($this->pdo);
        $base = ['status' => 'ok', 'project_root' => $root, 'project_id' => $projectId, 'snapshot_id' => $ledger->activeSnapshot($projectId)] + $envelope;
        $absorbed = $ledger->since($projectId, $since);
        if ($absorbed === null) {
            // The oldest point still answered for, unless that is where the session began (then nothing was recorded since).
            $reached = $ledger->reach($projectId);
            $absorbed = $reached === null || $reached['snapshot_id'] === $since ? null : $ledger->since($projectId, $reached['snapshot_id']);
            if ($absorbed === null || $reached === null) {
                return $base;
            }
            return ['complete' => false, 'reached' => $reached] + $this->ledgered($projectId, $root, $absorbed) + $base;
        }
        return ['complete' => true, 'start_approximate' => $absorbed['approximate']] + $this->ledgered($projectId, $root, $absorbed) + $base;
    }

    /**
     * The files git reports changed against `HEAD` in the project that owns
     * `$path`, worktree and index, untracked files included, in the envelope
     * of {@see self::changes()} with `since` `HEAD` and `complete` true:
     * nothing is cut short. A file gone from the disk is deleted, one `HEAD`
     * does not hold (or any file, on a branch with no commit yet) is added,
     * the rest changed. `no-git` when the project is not in a git work tree.
     *
     * @return array<string, mixed>
     */
    public function workingChanges(string $path): array
    {
        return PaneProject::answer($this->pdo, $path, self::envelope('HEAD'), fn(array $project, array $envelope): array => $this->workingChangesIn($project['id'], $project['root'], $envelope));
    }

    /**
     * The files git reports changed in the scanned project `$projectId` at `$root`, in `$envelope`.
     *
     * @param array<string, mixed> $envelope
     *
     * @return array<string, mixed>
     */
    private function workingChangesIn(string $projectId, string $root, array $envelope): array
    {
        $base = ['project_root' => $root, 'project_id' => $projectId, 'snapshot_id' => (new ScanLedger($this->pdo))->activeSnapshot($projectId)] + $envelope;
        try {
            // No base ref: the provider compares with HEAD, or with the index on a branch that has none.
            // Its own work-tree check answers no-git, so git is not asked that twice (G6-08a).
            $listing = $this->git->changes($root, null, self::MAX_FILES, self::GIT_TIMEOUT_MS);
        } catch (NotAWorkTree) {
            return ['status' => 'no-git'] + $base;
        } catch (Throwable $error) {
            return ['status' => 'error', 'reason' => $error->getMessage()] + $base;
        }
        $present = array_values(array_filter($listing['paths'], static fn(string $file): bool => file_exists($root . '/' . $file) || is_link($root . '/' . $file)));
        $committed = $this->committed($root, $present);
        if ($committed === null) {
            return ['status' => 'error', 'reason' => 'Git could not say which of the changed files HEAD holds.'] + $base;
        }
        $there = array_fill_keys($present, true);
        $statuses = [];
        foreach ($listing['paths'] as $file) {
            $statuses[$file] = !isset($there[$file]) ? 'deleted' : (isset($committed[$file]) ? 'changed' : 'added');
        }
        return ['status' => 'ok', 'complete' => true] + $this->listed($projectId, $root, $statuses, [], [], $listing['truncated']) + $base;
    }

    /**
     * The envelope every answer carries after its `path`, with nothing found yet.
     *
     * @return array<string, mixed>
     */
    private static function envelope(string $since): array
    {
        return ['project_root' => null, 'project_id' => null, 'snapshot_id' => null, 'since' => $since, 'complete' => false,
            'files' => (object) [], 'files_truncated' => false, 'tests' => [], 'tests_truncated' => false, 'scans' => [], 'scans_truncated' => false, 'reached' => null, 'start_approximate' => false];
    }

    /**
     * Which of `$files` HEAD holds, asked in one call; null when git could not say.
     *
     * One listing for all of them, not a `cat-file` per file: every run is
     * two processes, so a pane of 200 changed files cost 400.
     *
     * @param list<string> $files paths relative to `$root`
     * @return array<string, true>|null
     */
    private function committed(string $root, array $files): ?array
    {
        if ($files === []) {
            return [];
        }
        try {
            $listed = $this->runner->run([...GitCommand::in($root), 'ls-tree', '-r', '-z', '--name-only', 'HEAD', '--', ...$files], self::GIT_TIMEOUT_MS, 'session changes');
        } catch (Throwable) {
            // A branch with no commit holds nothing, so every file is an add.
            // Any other failure is not an answer: calling a tracked file
            // added because git was slow is a wrong status, not a missing one.
            return $this->succeeds($root, ['rev-parse', '--verify', '-q', 'HEAD']) ? null : [];
        }

        return array_fill_keys(array_filter(explode("\0", $listed), static fn(string $path): bool => $path !== ''), true);
    }

    /**
     * Whether a git command in `$dir` exits cleanly within its timeout.
     *
     * @param list<string> $args
     */
    private function succeeds(string $dir, array $args): bool
    {
        try {
            $this->runner->run([...GitCommand::in($dir), ...$args], 2000, 'session changes');
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The files `$absorbed` says changed, as they stand now.
     *
     * @param array{before: array<string, string|null>, scans: array<string, list<string>>, chain: list<array<string, mixed>>} $absorbed
     * @return array<string, mixed>
     */
    private function ledgered(string $projectId, string $root, array $absorbed): array
    {
        $statuses = self::statuses($absorbed['before'], (new ScanLedger($this->pdo))->hashes($projectId));
        return $this->listed($projectId, $root, $statuses, $absorbed['scans'], $absorbed['chain']);
    }

    /**
     * The files with these statuses, with their reach and the tests that
     * reach them, and the scans that changed them.
     *
     * @param array<string, string> $statuses
     * @param array<string, list<string>> $fileScans the snapshots of the scans that changed each file
     * @param list<array<string, mixed>> $chain the recorded scans themselves, in recording order
     * @param bool $cut whether the caller already left files out
     * @return array<string, mixed>
     */
    private function listed(string $projectId, string $root, array $statuses, array $fileScans, array $chain, bool $cut = false): array
    {
        // Keyed by path, so a path of digits alone came back an int; strings again for everything typed for a path.
        $live = array_map('strval', array_keys(array_filter($statuses, static fn(string $s): bool => $s !== 'deleted')));
        $impact = (new FileFanInQuery($this->pdo))->forPaths($projectId, $live, 0);
        $files = [];
        foreach ($statuses as $file => $status) {
            $found = $impact[$file] ?? null;
            $files[$file] = [
                'status' => $status,
                'dependents' => (int) ($found['dependent_files'] ?? 0),
                'boundaries' => array_values($found['boundaries'] ?? []),
                'boundary' => $found['boundary'] ?? null,
                'scans' => array_slice($fileScans[$file] ?? [], -self::MAX_SCANS),
            ];
        }
        uksort($files, static fn(string $a, string $b): int => $files[$b]['dependents'] <=> $files[$a]['dependents'] ?: strcmp($a, $b));
        $sources = array_slice(array_map('strval', array_values(array_filter(array_keys($files), static fn(string $f): bool => $files[$f]['status'] !== 'deleted'))), 0, self::MAX_TEST_SOURCES);
        $queries = $this->services ?? QueryServices::wire($this->pdo);
        $tests = $sources === [] ? ['tests' => [], 'truncated' => false] : FileTestReach::testsOf($queries->changeQueries, $projectId, $sources, self::MAX_TESTS);
        foreach ((new FileTestReach($this->pdo, services: $queries))->reach($projectId, $sources) as $file => $reached) {
            $files[$file]['tests'] = $reached;
        }
        return [
            'files' => (object) array_slice($files, 0, self::MAX_FILES, true),
            'files_truncated' => $cut || count($files) > self::MAX_FILES || count($live) > self::MAX_TEST_SOURCES,
            'tests' => JsTestRunner::annotate($root, $tests['tests']),
            ...array_intersect_key($tests, ['test_ranking_warning' => true]),
            'tests_truncated' => $tests['truncated'],
            'unresolved_files' => $tests['unresolved_files'] ?? [],
            'sections' => [
                'files' => QueryCoverage::search($cut ? ['working_tree_limit'] : [], $files !== []),
                'tests' => \Knossos\Result\Answer::aggregate([
                    $tests['answer'] ?? \Knossos\Result\Answer::complete(),
                    ...($cut || count($live) > self::MAX_TEST_SOURCES ? [\Knossos\Result\Answer::inconclusive('source_limit')] : []),
                ]),
            ],
            'bounds' => ['max_depth' => FileTestReach::DEPTH, 'timeout_ms' => FileTestReach::TESTS_DEADLINE_MS],
            'presentation' => [
                'files' => \Knossos\Result\Presentation::list(count($files), min(count($files), self::MAX_FILES)),
                'scans' => \Knossos\Result\Presentation::list(count($chain), min(count($chain), self::MAX_TIMELINE)),
                'tests' => \Knossos\Result\Presentation::list($tests['found'] ?? 0, count($tests['tests']))],
            'scans' => array_slice($chain, -self::MAX_TIMELINE),
            'scans_truncated' => count($chain) > self::MAX_TIMELINE,
        ];
    }

    /**
     * How each file stands now against what it held when the session began:
     * gone from the graph is deleted, absent then is added, a different hash is
     * changed; one with the same hash as then is not listed.
     *
     * @param array<string, string|null> $before
     * @param array<string, string> $now
     * @return array<string, string>
     */
    private static function statuses(array $before, array $now): array
    {
        $statuses = [];
        foreach ($before as $file => $hash) {
            $current = $now[$file] ?? null;
            if ($current === $hash) {
                continue;
            }
            $statuses[(string) $file] = $current === null ? 'deleted' : ($hash === null ? 'added' : 'changed');
        }
        return $statuses;
    }
}
