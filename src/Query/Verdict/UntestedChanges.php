<?php

declare(strict_types=1);

namespace Knossos\Query\Verdict;

use Knossos\Git\GitCommand;
use Knossos\Git\GitProcessRunner;
use Knossos\Git\GitProcessRunnerInterface;
use Knossos\Query\ReportableComponent;
use Knossos\Query\RunByHand;
use Knossos\Query\UntestedQueryService;
use Knossos\Store\ChunkedInQuery;
use PDO;
use Throwable;

/**
 * The functions changed since a commit that no test reaches, said only where
 * the graph is sure: a function a test calls by name on a value of unknown
 * type, one handed over as a value, a constructor, an unnamed object's member
 * and a file run by hand are all left out.
 */
final readonly class UntestedChanges
{
    private const GIT_TIMEOUT_MS = 5_000;

    private const TIMEOUT_MS = 10_000;
    /** What a session's own diff may print: hundreds of changed files are several megabytes. */
    private const DIFF_BYTES = 32_000_000;

    private const CONSTRUCTORS = ['constructor', '__construct', '__init__'];

    private GitProcessRunnerInterface $runner;

    /** @param PDO $pdo a migrated graph database */
    public function __construct(private PDO $pdo, private UntestedQueryService $untested, ?GitProcessRunnerInterface $runner = null)
    {
        $this->runner = $runner ?? new GitProcessRunner(self::DIFF_BYTES);
    }

    /**
     * Them longest first, since the card shows a few, or null when git or the search from the tests could not say.
     *
     * @return list<array{name: string, path: string, line: int}>|null
     */
    public function since(string $projectId, string $root, string $rev): ?array
    {
        $changed = $this->changedLines($root, $rev);
        if ($changed === null || $changed === []) {
            return $changed;
        }
        $search = $this->untested->untested($projectId, 'components', limit: 1, timeoutMs: self::TIMEOUT_MS);
        if ($search->data['bounds']['truncation_reasons'] !== []) {
            return null;
        }
        $candidates = [];
        foreach ($search->ranked['components'] ?? [] as $row) {
            $path = (string) $row['path'];
            $name = (string) $row['canonical_name'];
            if (isset($changed[$path]) && in_array($row['kind'], ['function', 'method'], true) && !RunByHand::has($path)
                && !str_contains($name, '{object}') && !str_contains($name, '<locals>') && !in_array(self::last($name), self::CONSTRUCTORS, true)) {
                $candidates[$name] = $path;
            }
        }
        if ($candidates === []) {
            return [];
        }
        $said = [];
        $length = [];
        $called = $this->calledByTests($projectId);
        $rows = ChunkedInQuery::rows($this->pdo, 'SELECT n.canonical_name, n.start_line, n.end_line FROM nodes n WHERE n.project_id = ? AND n.canonical_name IN (%s) '
            . "AND n.kind IN ('function', 'method') AND NOT EXISTS (SELECT 1 FROM edges e WHERE e.project_id = n.project_id AND e.target_id = n.id AND e.kind = 'references')", array_keys($candidates), [$projectId]);
        foreach ($rows as $row) {
            $name = (string) $row['canonical_name'];
            $path = $candidates[$name];
            if (!isset($called[self::last($name)]) && self::touches($changed[$path], (int) $row['start_line'], (int) $row['end_line'])) {
                $said[] = ['name' => $name, 'path' => $path, 'line' => (int) $row['start_line']];
                $length[$name] = (int) $row['end_line'] - (int) $row['start_line'];
            }
        }
        usort($said, static fn(array $a, array $b): int => [$length[$b['name']], $a['path'], $a['line'], $a['name']] <=> [$length[$a['name']], $b['path'], $b['line'], $b['name']]);

        return $said;
    }

    /**
     * The lines of each file now there that changed since `$rev`, committed or not; null when git could not say.
     *
     * @return array<string, list<array{0: int, 1: int}>>|null
     */
    private function changedLines(string $root, string $rev): ?array
    {
        if (preg_match('/^[0-9a-f]{7,64}$/D', $rev) !== 1) {
            return null;
        }
        try {
            $diff = $this->git($root, ['-c', 'core.quotePath=false', 'diff', '--no-ext-diff', '--no-textconv', '--no-color', '--no-prefix', '--relative', '-U0', $rev, '--', '.']);
            $new = $this->git($root, ['ls-files', '-z', '--others', '--exclude-standard']);
        } catch (Throwable) {
            return null;
        }
        $changed = [];
        foreach (array_filter(explode("\0", $new)) as $path) {
            $changed[$path] = [[1, PHP_INT_MAX]];
        }
        $path = null;
        // Lines of the file itself still to come under a hunk: one that looks like a header is no header.
        $left = 0;
        // Line by line from the text itself: a large diff as a list of lines takes several times its size.
        for ($at = 0, $end = strlen($diff); $at < $end; $at = $next + 1) {
            $next = strpos($diff, "\n", $at);
            $next = $next === false ? $end : $next;
            if ($left > 0) {
                --$left;
                continue;
            }
            $line = substr($diff, $at, $next - $at);
            if (str_starts_with($line, '+++ ')) {
                $path = rtrim(substr($line, 4), "\t");
            } elseif ($path !== null && preg_match('/^@@ -\d+(?:,(\d+))? \+(\d+)(?:,(\d+))? @@/', $line, $hunk) === 1) {
                $lines = ($hunk[3] ?? '') === '' ? 1 : (int) $hunk[3];
                $left = $lines + (($hunk[1] === '') ? 1 : (int) $hunk[1]);
                $first = (int) $hunk[2];
                // Lines only taken out leave a cut after the line named: [n + 1, n] meets only what holds both sides of it.
                $changed[$path][] = $lines === 0 ? [$first + 1, $first] : [$first, $first + $lines - 1];
            }
        }

        return $changed;
    }

    /**
     * What git prints in the project's folder.
     *
     * @param list<string> $arguments
     */
    private function git(string $root, array $arguments): string
    {
        return $this->runner->run([...GitCommand::in($root), ...$arguments], self::GIT_TIMEOUT_MS, 'session verdict');
    }

    /**
     * Whether any changed range meets the lines `$start` to `$end`.
     *
     * @param list<array{0: int, 1: int}> $ranges
     */
    private static function touches(array $ranges, int $start, int $end): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($from <= $end && $to >= $start) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every method and function name a test calls: resolved, through a contract as well, or on a value of unknown type.
     *
     * @return array<string, true>
     */
    private function calledByTests(string $projectId): array
    {
        $called = [];
        $statement = $this->pdo->prepare('SELECT DISTINCT n.attributes_json FROM nodes n JOIN classifications c ON c.node_id = n.id AND c.role = :test '
            . "WHERE n.project_id = :project AND n.attributes_json LIKE '%unresolved_member_calls%'");
        $statement->execute(['project' => $projectId, 'test' => ReportableComponent::TEST_ROLE]);
        foreach ($statement as $row) {
            foreach (json_decode((string) $row['attributes_json'], true)['unresolved_member_calls'] ?? [] as $name) {
                $called[(string) $name] = true;
            }
        }
        $statement = $this->pdo->prepare('SELECT DISTINCT t.canonical_name FROM classifications c JOIN edges e INDEXED BY edges_project_source_idx '
            . "ON e.project_id = c.project_id AND e.source_id = c.node_id AND e.kind = 'calls' JOIN nodes t ON t.id = e.target_id WHERE c.project_id = :project AND c.role = :test");
        $statement->execute(['project' => $projectId, 'test' => ReportableComponent::TEST_ROLE]);
        foreach ($statement as $row) {
            $called[self::last((string) $row['canonical_name'])] = true;
        }

        return $called;
    }

    /** The name a call would use: `run` of `src/a.ts#Job::run`. */
    private static function last(string $name): string
    {
        return (string) preg_replace('/^.*[#:.\\\\]/s', '', $name);
    }
}
