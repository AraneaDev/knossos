<?php

declare(strict_types=1);

namespace Knossos\Query\GodClasses;

use Closure;
use Knossos\Classification\ExampleModuleRule;
use Knossos\Configuration\GodClassLimits;
use Knossos\Query\ReportableComponent;
use Knossos\Scanner\Protocol\NameStringEdge;
use Knossos\Store\EnrichedFacts;
use PDO;
use PDOStatement;

/**
 * The god classes of the active graph, worst first.
 *
 * Reads the classes with their methods, then what the ones a limit short use,
 * and leaves the judging to {@see GodClassRule}. Tests, external classes and example code are
 * out, as they are of the hotspots.
 *
 * @phpstan-type GodClass array{component: string, id: string, path: ?string, line: int, lines: int, methods: int, fan_out: int, reached: list<string>, commits: ?int}
 * @phpstan-type ClassRow array{kind: string, file_id: ?string, start_line: int, end_line: int, name: string, path: ?string, methods: array<string, array<string, mixed>>}
 */
final readonly class GodClassQuery
{
    /** Rows read between two looks at the clock. */
    private const CHECK_EVERY = 256;

    /** Classes measured at a time. */
    private const BATCH = 500;

    private const CLASS_COLUMNS = 'n.id, n.kind, n.language, n.canonical_name, n.origin, n.file_id, n.start_line, n.end_line, f.relative_path AS path';

    /**
     * @param PDO $pdo an existing, migrated graph database
     * @param (Closure(): bool)|null $expired whether the time for the search is up; null for no limit
     */
    public function __construct(private PDO $pdo, private ?Closure $expired = null) {}

    /**
     * Every god class of the project, and what was left out of the list.
     *
     * Ordered by how many limits each reaches, then how far past them, then
     * how often its file changed.
     *
     * @param array<string|int, int>|null $commits recent commits by file, or null where the history cannot say
     * @throws GodClassTimeout when the time is up before every row is read
     * @return array{items: list<GodClass>, suppressed: int, unmeasured: array<string, int>}
     */
    public function find(string $projectId, GodClassSettings $settings, ?array $commits = null): array
    {
        [$classes, $unmeasured] = $this->candidates($projectId, $settings->limits);
        $measures = $this->withUses($projectId, $classes);
        $items = [];
        $suppressed = 0;
        foreach ($measures as $id => $values) {
            if (!$settings->limits->judges($values)) {
                continue;
            }
            ['name' => $name, 'path' => $path, 'start_line' => $line] = $classes[$id];
            if ($settings->suppresses($name)) {
                ++$suppressed;
                continue;
            }
            $items[] = ['component' => $name, 'id' => $id, 'path' => $path, 'line' => (int) $line, ...$values,
                'reached' => $settings->limits->reachedBy($values), 'commits' => $commits === null ? null : $commits[$path] ?? 0];
        }
        usort($items, static fn(array $a, array $b): int => [count($b['reached']), $settings->limits->excess($b), $b['commits'], $a['component']]
            <=> [count($a['reached']), $settings->limits->excess($a), $a['commits'], $b['component']]);
        ksort($unmeasured);

        return ['items' => $items, 'suppressed' => $suppressed, 'unmeasured' => $unmeasured];
    }

    /**
     * The classes whose size leaves them at most one limit short, which is as far as what they use can carry them.
     *
     * Read and measured in batches, so memory follows the few that stay and not the size of the graph.
     *
     * @return array{array<string, ClassRow>, array<string, int>} them by id, and how many classes could not be measured by language
     */
    private function candidates(string $projectId, GodClassLimits $limits): array
    {
        $statement = $this->pdo->prepare('SELECT ' . self::CLASS_COLUMNS . ', m.id AS member, m.file_id AS member_file, m.start_line AS member_start, m.end_line AS member_end '
            . "FROM nodes n LEFT JOIN files f ON f.id = n.file_id LEFT JOIN edges e ON e.project_id = n.project_id AND e.source_id = n.id AND e.kind = 'contains' AND " . EnrichedFacts::excludeSql('e')
            . " LEFT JOIN nodes m ON m.id = e.target_id AND m.kind = 'method' AND " . EnrichedFacts::excludeSql('m')
            . ' WHERE ' . self::classSql() . ' ORDER BY n.id');
        $statement->execute([$projectId]);
        /** @var array<string, ClassRow> $batch */
        $batch = [];
        /** @var array<string, array<string, mixed>> $nodes */
        $nodes = [];
        $short = $unmeasured = $owners = [];
        $settle = static function () use (&$short, &$batch, &$nodes, &$owners, $limits): void {
            foreach (GodClassRule::measure($batch + $nodes, $owners, [], array_fill_keys(array_keys($batch), true)) as $id => $values) {
                if (count($limits->reachedBy($values)) >= $limits->reached - 1) {
                    $short[$id] = $batch[$id];
                    foreach (array_keys($owners, $id, true) as $member) {
                        $short[$id]['methods'][$member] = $nodes[$member];
                    }
                }
            }
            $batch = $nodes = $owners = [];
        };
        foreach ($this->rows($statement) as $row) {
            $id = (string) $row['id'];
            if (!self::isOwn($row)) {
                continue;
            }
            if (!isset($row['start_line'], $row['end_line'])) {
                $unmeasured[$row['language']][$id] = true;
                continue;
            }
            if (!isset($batch[$id])) {
                if (count($batch) >= self::BATCH) {
                    $settle();
                }
                $batch[$id] = self::classRow($row);
            }
            if ($row['member'] !== null) {
                $nodes[$row['member']] = ['kind' => 'method', 'file_id' => $row['member_file'], 'start_line' => $row['member_start'], 'end_line' => $row['member_end']];
                $owners[$row['member']] = $id;
            }
        }
        $settle();

        return [$short, array_map(count(...), $unmeasured)];
    }

    /**
     * These classes measured with what they use.
     *
     * @param array<string, ClassRow> $candidates
     * @return array<string, array{lines: int, methods: int, fan_out: int}> by id
     */
    private function withUses(string $projectId, array $candidates): array
    {
        $classes = $candidates;
        $owners = $this->ownersBelow($projectId, $classes);
        $uses = $targets = [];
        foreach ($this->uses($projectId, [...array_keys($candidates), ...array_keys($owners)]) as $edge) {
            $uses[] = $edge;
            $targets[(string) $edge['target_id']] = true;
        }
        // What is used is a class or stands somewhere in one: climb until each has met its class.
        for ($depth = 0; $targets !== [] && $depth < GodClassRule::MAX_DEPTH; ++$depth) {
            $classes += $this->classes($projectId, array_keys(array_diff_key($targets, $classes)));
            $above = $this->contains($projectId, 'target_id', array_keys(array_diff_key($targets, $classes, $owners)));
            $owners += $above;
            $targets = array_fill_keys(array_values($above), true);
        }
        $methods = array_merge(...array_column($candidates, 'methods'));

        return array_intersect_key(iterator_to_array(GodClassRule::measure($classes + $methods, $owners, $uses, array_fill_keys(array_keys($classes), true))), $candidates);
    }

    /**
     * What contains each component inside these classes, down to a class of its own, which is added to `$classes`.
     *
     * @param array<string, ClassRow> $classes
     * @return array<string, string>
     */
    private function ownersBelow(string $projectId, array &$classes): array
    {
        $owners = [];
        $level = array_keys($classes);
        for ($depth = 0; $level !== [] && $depth < GodClassRule::MAX_DEPTH; ++$depth) {
            $found = array_diff_key($this->contains($projectId, 'source_id', $level), $owners);
            $owners += $found;
            $classes += $this->classes($projectId, array_keys($found));
            $level = array_keys(array_diff_key($found, $classes));
        }

        return $owners;
    }

    /**
     * Which of these components are measurable classes of the project's own.
     *
     * @param list<string> $ids
     * @return array<string, ClassRow>
     */
    private function classes(string $projectId, array $ids): array
    {
        $statement = $this->pdo->prepare('SELECT ' . self::CLASS_COLUMNS . ' FROM nodes n LEFT JOIN files f ON f.id = n.file_id WHERE ' . self::classSql() . ' AND n.id IN (SELECT value FROM json_each(?))');
        $statement->execute([$projectId, json_encode($ids, JSON_THROW_ON_ERROR)]);
        $classes = [];
        foreach ($this->rows($statement) as $row) {
            if (self::isOwn($row) && isset($row['start_line'], $row['end_line'])) {
                $classes[(string) $row['id']] = self::classRow($row);
            }
        }

        return $classes;
    }

    /**
     * What contains each component, by id, for the pairs with one of `$ids` at `$end`.
     *
     * @param 'source_id'|'target_id' $end
     * @param list<string> $ids
     * @return array<string, string>
     */
    private function contains(string $projectId, string $end, array $ids): array
    {
        $statement = $this->pdo->prepare("SELECT target_id, source_id FROM edges WHERE project_id = ? AND $end IN (SELECT value FROM json_each(?)) AND kind = 'contains' AND " . EnrichedFacts::excludeSql('edges'));
        $statement->execute([$projectId, json_encode($ids, JSON_THROW_ON_ERROR)]);
        $owners = [];
        foreach ($this->rows($statement) as $row) {
            $owners[(string) $row['target_id']] = (string) $row['source_id'];
        }

        return $owners;
    }

    /** The classes that are not tests, of the project bound first. */
    private static function classSql(): string
    {
        return "n.project_id = ? AND n.kind = '" . GodClassRule::KIND . "' AND " . EnrichedFacts::excludeSql('n')
            . " AND NOT EXISTS (SELECT 1 FROM classifications c WHERE c.project_id = n.project_id AND c.node_id = n.id AND c.role = '" . ReportableComponent::TEST_ROLE . "')";
    }

    /**
     * Whether a class is the project's own production code: neither external nor an example.
     *
     * @param array<string, mixed> $row
     */
    private static function isOwn(array $row): bool
    {
        return !ReportableComponent::isExternal($row['kind'], $row['origin']) && ($row['path'] === null || !ExampleModuleRule::isExamplePath($row['path']));
    }

    /**
     * A class as the rule and the list read it, its methods still to be added.
     *
     * @param array<string, mixed> $row
     * @return ClassRow
     */
    private static function classRow(array $row): array
    {
        return ['kind' => GodClassRule::KIND, 'file_id' => $row['file_id'], 'start_line' => $row['start_line'], 'end_line' => $row['end_line'],
            'name' => (string) $row['canonical_name'], 'path' => $row['path'], 'methods' => []];
    }

    /**
     * The relationships by which these components use others.
     *
     * @param list<string> $sources
     * @return iterable<array<string, mixed>>
     */
    private function uses(string $projectId, array $sources): iterable
    {
        $statement = $this->pdo->prepare("SELECT kind, source_id, target_id, CASE WHEN kind = 'references' AND " . NameStringEdge::SQL . ' THEN attributes_json END AS attributes_json FROM edges '
            . "WHERE project_id = ? AND source_id IN (SELECT value FROM json_each(?)) AND kind IN ('" . implode("', '", GodClassRule::USES) . "') AND " . EnrichedFacts::excludeSql('edges'));
        $statement->execute([$projectId, json_encode($sources, JSON_THROW_ON_ERROR)]);
        yield from $this->rows($statement);
    }

    /**
     * A statement's rows, one at a time, for as long as there is time.
     *
     * @return iterable<array<string, mixed>>
     */
    private function rows(PDOStatement $statement): iterable
    {
        for ($read = 0; ; ++$read) {
            if ($read % self::CHECK_EVERY === 0 && $this->expired !== null && ($this->expired)()) {
                throw new GodClassTimeout();
            }
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                return;
            }
            yield $row;
        }
    }
}
