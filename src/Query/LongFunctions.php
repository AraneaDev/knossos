<?php

declare(strict_types=1);

namespace Knossos\Query;

use PDO;

/**
 * The functions and methods that are too long to follow, in every language.
 *
 * A function is measured by its own lines: its span without the functions
 * named inside it, so a factory is not blamed for what it returns. A UI
 * component is allowed more, since its markup is part of it. Left out are
 * test code, generated files, code that runs once by hand (scripts, seeders, migrations),
 * and a function marked `intended_length`.
 */
final readonly class LongFunctions
{
    /** The most own lines a function has before it is listed. */
    public const LINES = 150;

    /** The most own lines a UI component has before it is listed. */
    public const COMPONENT_LINES = 300;

    /** The most rows an answer lists; the total counts them all. */
    public const LISTED = 25;

    /** Folders of code that is run by hand, where a long run of steps is the point. */
    private const RUN_BY_HAND = ['seeders', 'seeds', 'migrations'];

    /** Folders of that kind only outside `src`, where a product keeps its own `tools` and `bin`. */
    private const RUN_BY_HAND_OUTSIDE_SOURCE = ['scripts', 'tools', 'bin'];

    /** @param PDO $pdo a migrated graph database */
    public function __construct(private PDO $pdo) {}

    /**
     * The functions over their limit, the one furthest over it first.
     *
     * @return array{total: int, items: list<array{component: string, path: string, line: int, lines: int, limit: int}>}
     */
    public function of(string $projectId): array
    {
        $items = [];
        $nested = [];
        $generated = GeneratedFiles::of($this->pdo, $projectId);
        $placed = [];
        foreach ($this->candidates($projectId) as $row) {
            $path = (string) $row['relative_path'];
            $limit = self::limit($path, (string) $row['canonical_name']);
            $start = (int) $row['start_line'];
            $end = (int) $row['end_line'];
            if ($end - $start + 1 <= $limit || self::runByHand($path) || $generated->has($path)) {
                continue;
            }
            $file = (string) $row['file_id'];
            $nested[$file] ??= $this->spans($file);
            $lines = $end - $start + 1 - self::inside($nested[$file], $start, $end);
            if ($lines > $limit) {
                // Two functions over the same lines (`make = () => ({ run() {} })`) are one long body: the inner one's, whose name is the longer.
                $place = "{$file}:{$start}:{$end}";
                if (strlen($items[$placed[$place] ?? -1]['component'] ?? '') > strlen((string) $row['canonical_name'])) {
                    continue;
                }
                $items[$placed[$place] ??= count($items)] = ['component' => (string) $row['canonical_name'], 'path' => $path, 'line' => $start, 'lines' => $lines, 'limit' => $limit];
            }
        }
        usort($items, static fn(array $a, array $b): int => [$b['lines'] / $b['limit'], $a['path'], $a['line']] <=> [$a['lines'] / $a['limit'], $b['path'], $b['line']]);

        return ['total' => count($items), 'items' => array_slice($items, 0, self::LISTED)];
    }

    /**
     * Every function whose whole span is over the lower limit, test code and marked ones left out.
     *
     * @return list<array<string, mixed>>
     */
    private function candidates(string $projectId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT n.canonical_name, n.file_id, n.start_line, n.end_line, f.relative_path FROM nodes n JOIN files f ON f.id = n.file_id '
            . "WHERE n.project_id = :project AND n.kind IN ('function', 'method') AND n.origin = 'ast' AND n.end_line - n.start_line + 1 > " . self::LINES . ' '
            . 'AND NOT EXISTS (SELECT 1 FROM classifications c WHERE c.node_id = n.id AND c.role = :test) '
            . "AND NOT EXISTS (SELECT 1 FROM annotations a WHERE a.project_id = n.project_id AND a.canonical_name = n.canonical_name AND a.kind = 'intended_length')",
        );
        $statement->execute(['project' => $projectId, 'test' => ReportableComponent::TEST_ROLE]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * The first and last line of every function in a file, by first line.
     *
     * @return list<array{int, int}>
     */
    private function spans(string $fileId): array
    {
        $statement = $this->pdo->prepare("SELECT start_line, end_line FROM nodes WHERE file_id = ? AND kind IN ('function', 'method') AND start_line IS NOT NULL AND end_line IS NOT NULL ORDER BY start_line, end_line");
        $statement->execute([$fileId]);

        return array_map(static fn(array $row): array => [(int) $row[0], (int) $row[1]], $statement->fetchAll(PDO::FETCH_NUM));
    }

    /**
     * How many lines of a function belong to functions inside it, each line
     * once. One over exactly its own lines is not inside it.
     *
     * @param list<array{int, int}> $spans by first line
     */
    private static function inside(array $spans, int $start, int $end): int
    {
        $lines = 0;
        $counted = $start - 1;
        foreach ($spans as [$from, $to]) {
            if ($from < $start || $to > $end || ($from === $start && $to === $end)) {
                continue;
            }
            $lines += max(0, $to - max($from, $counted + 1) + 1);
            $counted = max($counted, $to);
        }

        return $lines;
    }

    /** The limit for a function: a capitalised one in a JSX file is a UI component. */
    private static function limit(string $path, string $name): int
    {
        return preg_match('/\.[jt]sx$/i', $path) === 1 && preg_match('/#[A-Z][A-Za-z0-9]*$/', $name) === 1 ? self::COMPONENT_LINES : self::LINES;
    }

    /** Whether a file is run by hand: in a folder of scripts, or a seed itself. */
    private static function runByHand(string $path): bool
    {
        $folders = explode('/', $path);
        $file = array_pop($folders);
        $folders = array_map(strtolower(...), $folders);
        $source = array_search('src', $folders, true);
        $outside = $source === false ? $folders : array_slice($folders, 0, $source);

        return array_intersect($folders, self::RUN_BY_HAND) !== [] || array_intersect($outside, self::RUN_BY_HAND_OUTSIDE_SOURCE) !== []
            || preg_match('/^[sS]eed(?![a-z])/', $file) === 1;
    }
}
