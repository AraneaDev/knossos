<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Classification\ManifestEntryPointRule;
use Knossos\Configuration\ProjectConfigurationLoader;
use Knossos\Git\GitCommand;
use Knossos\Git\{GitProcessRunner, GitProcessRunnerInterface};
use PDO;
use Throwable;

/**
 * One file's context in one answer, for the `file_context` MCP tool and the
 * `file-context` command: where the file sits (its boundary), what depends
 * on it (the count and the most connected few), the manifests that run it,
 * the tests that reach it, and its latest commits.
 *
 * Built from {@see FileDetailService} (dependents and boundary) and
 * {@see ChangeImpactQueryService::testImpact()} (tests), each list cut to a
 * few; the commits come from git alone, bounded in count and time, and are
 * simply absent where git is not there or does not answer. Read-only, never
 * scans. The rules a boundary is bound by are added by
 * {@see FileContextQueryService}.
 */
final readonly class FileContextService
{
    /** Dependents, tests and commits named each: the answer is read by a model, so it stays short. */
    public const NAMED = 5;

    /** Commits listed. */
    public const COMMITS = 3;

    /** How long git may take for the commits. */
    private const GIT_TIMEOUT_MS = 3000;

    /** How long the test search may take. */
    private const TESTS_TIMEOUT_MS = 1000;

    private GitProcessRunnerInterface $git;

    /**
     * @param PDO $pdo an existing, migrated graph database
     * @param GitProcessRunnerInterface|null $git how git is run; the hardened runner unless a test stands in
     * @param QueryServices|null $services pane services for the current root
     * @param ChangeImpactQueryService|null $changes the test query already bound to this MCP request
     */
    public function __construct(private PDO $pdo, ?GitProcessRunnerInterface $git = null, private ?QueryServices $services = null, private ?ChangeImpactQueryService $changes = null)
    {
        $this->git = $git ?? new GitProcessRunner();
    }

    /**
     * The context of the file at `$path`, or `unscanned` / `not-found` with no file.
     *
     * @return array<string, mixed>
     */
    public function context(string $path): array
    {
        return $this->withCoverage($path)[0];
    }

    /**
     * File detail with the test walk's own verdict and observed counts.
     * @return array<string, mixed>
     */
    public function pane(string $path): array
    {
        [$result, $tests, $boundaries] = $this->withCoverage($path);
        if ($tests === null) {
            return $result;
        }
        unset($result['file']['tests']['more']);
        $file = $result['file'];
        $found = $tests->presentation['test_files']['found'] + $tests->presentation['test_files_via_wiring']['found'];
        $warnings = TestRelevance::rankingWarnings($tests);
        return $result + [
            ...($warnings === [] ? [] : ['warnings' => $warnings]),
            'sections' => ['file' => \Knossos\Result\Answer::complete(), 'tests' => $tests->answer],
            'presentation' => QueryCoverage::lists($file['tests'], ['items' => $found], 'file.tests.')
                + QueryCoverage::lists($file['dependents'], ['top' => $file['dependents']['count'], 'boundaries' => $boundaries], 'file.dependents.'),
            'bounds' => $tests->bounds,
        ];
    }

    /**
     * Keep the test search and boundary count available before the pane preview.
     * @return array{array<string, mixed>, ?\Knossos\Result\ResultEnvelope, int, array<string, list<mixed>>}
     */
    public function withCoverage(string $path): array
    {
        $detail = (new FileDetailService($this->pdo))->detail($path);
        $base = ['status' => $detail['status'], 'path' => $detail['path'], 'project_id' => $detail['project_id'], 'snapshot_id' => $detail['snapshot_id'], 'file' => null];
        $file = $detail['file'] ?? null;
        if ($detail['status'] !== 'ok' || !is_array($file)) {
            return [$base, null, 0, []];
        }
        $projectId = (string) $detail['project_id'];
        $relative = (string) $file['path'];
        $root = substr((string) $detail['path'], 0, -strlen($relative) - 1);
        $changes = $this->changes ?? $this->services->changeQueries ?? QueryServices::wire($this->pdo)->changeQueries;
        $tests = $changes->testImpact($projectId, [$relative], limit: self::NAMED, timeoutMs: self::TESTS_TIMEOUT_MS);
        // Tests that reach the file by a call first, then those that only build the application.
        $rows = array_map(TestRelevance::summary(...), [...$tests->ranked['test_files'] ?? [], ...$tests->ranked['test_files_via_wiring'] ?? []]);
        $listed = array_slice($rows, 0, self::NAMED);

        return [['file' => [
            'path' => $relative,
            'language' => $file['language'],
            'lines' => $file['lines'],
            'boundary' => $file['boundary'],
            'components' => (int) $file['components']['count'],
            'dependents' => [
                'count' => (int) $file['dependents']['count'],
                'boundaries' => array_slice($file['dependents']['boundaries'], 0, self::NAMED),
                'top' => array_slice(array_column($file['dependents']['items'], 'path'), 0, self::NAMED),
            ],
            'entered_by' => $this->enteredBy($projectId, $relative),
            'tests' => ['items' => $listed, 'more' => $tests->truncated],
            'commits' => $this->commits($root, $relative),
        ]] + $base, $tests, count($file['dependents']['boundaries']), [
            'file.dependents.top' => array_column($file['dependents']['items'], 'path'),
            'file.dependents.boundaries' => $file['dependents']['boundaries'],
            'file.tests.items' => $rows,
        ]];
    }

    /**
     * The manifests, workflows and configs that run the file by its path
     * (`node scripts/release/run.mjs` in a CI workflow, a `package.json`
     * script), as the entry-point role recorded them: what reaches a file
     * that no other file depends on.
     *
     * @return list<string>
     */
    private function enteredBy(string $projectId, string $relative): array
    {
        $rows = $this->pdo->prepare(
            'SELECT DISTINCT c.attributes_json FROM classifications c JOIN files f ON f.id = c.file_id'
            . ' WHERE c.project_id = :project AND f.relative_path = :path AND c.role = :role',
        );
        $rows->execute(['project' => $projectId, 'path' => $relative, 'role' => ManifestEntryPointRule::ROLE]);
        $named = [];
        foreach ($rows->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $attributes = json_decode((string) $json, true);
            if (is_array($attributes) && is_string($attributes['named_by'] ?? null)) {
                $named[$attributes['named_by']] = true;
            }
        }
        $named = array_keys($named);
        sort($named, SORT_STRING);

        return $named;
    }

    /**
     * The file's latest commits, newest first: the short id, when (Unix
     * seconds) and the subject; empty without git or when it does not answer.
     *
     * @return list<array{rev: string, at: int, subject: string}>
     */
    public function commits(string $root, string $relative): array
    {
        try {
            if (!ProjectConfigurationLoader::load($root, [$root])->historyEnabled) {
                return [];
            }
            $out = $this->git->run([...GitCommand::in($root), 'log', '-n', (string) self::COMMITS, '--format=%h%x1f%ct%x1f%s', '--', $relative], self::GIT_TIMEOUT_MS, 'file context');
        } catch (Throwable) {
            return [];
        }
        $commits = [];
        foreach (array_filter(explode("\n", $out), static fn(string $line): bool => $line !== '') as $line) {
            $parts = explode("\x1F", $line, 3);
            if (count($parts) === 3) {
                $commits[] = ['rev' => $parts[0], 'at' => (int) $parts[1], 'subject' => mb_substr($parts[2], 0, 120)];
            }
        }

        return $commits;
    }
}
