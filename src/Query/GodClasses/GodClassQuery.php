<?php

declare(strict_types=1);

namespace Knossos\Query\GodClasses;

use Closure;
use Knossos\Classification\ExampleModuleRule;
use Knossos\Query\ReportableComponent;
use Knossos\Scanner\Protocol\NameStringEdge;
use Knossos\Store\EnrichedFacts;
use PDO;
use PDOStatement;

/**
 * The god classes of the active graph, worst first.
 *
 * Reads the classes, what they contain and what they use, and leaves the
 * judging to {@see GodClassRule}. Tests, external classes and example code are
 * out, as they are of the hotspots.
 *
 * @phpstan-type GodClass array{component: string, id: string, path: ?string, line: int, lines: int, methods: int, fan_out: int, reached: list<string>, commits: ?int}
 */
final readonly class GodClassQuery
{
    /** Rows read between two looks at the clock. */
    private const CHECK_EVERY = 256;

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
        [$nodes, $names] = $this->members($projectId);
        $reportable = $this->reportable($projectId, $nodes, $names);
        $owners = $this->owners($projectId);
        $measures = GodClassRule::measure($nodes, $owners, [], $reportable);
        // What a class uses settles it only when its size left it one limit
        // short, so nothing else's relationships are read: 280 ms for the
        // whole search instead of 540, on this repository's 140,000.
        $short = array_filter($measures, static fn(array $values): bool => count($settings->limits->reachedBy($values)) >= $settings->limits->reached - 1);
        $members = array_filter([...array_keys($short), ...array_keys($owners)], static fn(string $id): bool => GodClassRule::classOf($id, $owners, $short) !== null);
        $measures = GodClassRule::measure($nodes, $owners, $this->uses($projectId, array_values($members)), $reportable);
        $items = [];
        $suppressed = 0;
        foreach ($measures as $id => $values) {
            if (!$settings->limits->judges($values)) {
                continue;
            }
            ['name' => $name, 'path' => $path] = $names[$id];
            if ($settings->suppresses($name)) {
                ++$suppressed;
                continue;
            }
            $items[] = ['component' => $name, 'id' => $id, 'path' => $path, 'line' => (int) $nodes[$id]['start_line'], ...$values,
                'reached' => $settings->limits->reachedBy($values), 'commits' => $commits === null ? null : $commits[$path] ?? 0];
        }
        usort($items, static fn(array $a, array $b): int => [count($b['reached']), $settings->limits->excess($b), $b['commits'], $a['component']]
            <=> [count($a['reached']), $settings->limits->excess($a), $a['commits'], $b['component']]);
        $unmeasured = [];
        foreach (array_diff_key(array_intersect_key($names, $reportable), $measures) as $name) {
            $unmeasured[$name['language']] = ($unmeasured[$name['language']] ?? 0) + 1;
        }
        ksort($unmeasured);

        return ['items' => $items, 'suppressed' => $suppressed, 'unmeasured' => $unmeasured];
    }

    /**
     * The project's classes and methods as the rule reads them, and each class's name, language and file.
     *
     * @return array{array<string, array<string, mixed>>, array<string, array{name: string, language: string, path: ?string}>}
     */
    private function members(string $projectId): array
    {
        $statement = $this->pdo->prepare('SELECT n.id, n.kind, n.language, n.canonical_name, n.origin, n.file_id, n.start_line, n.end_line, f.relative_path '
            . "FROM nodes n LEFT JOIN files f ON f.id = n.file_id WHERE n.project_id = ? AND n.kind IN ('" . GodClassRule::KIND . "', 'method') AND " . EnrichedFacts::excludeSql('n'));
        $statement->execute([$projectId]);
        $nodes = $names = [];
        foreach ($this->rows($statement) as $row) {
            $id = (string) $row['id'];
            $nodes[$id] = ['kind' => $row['kind'], 'file_id' => $row['file_id'], 'start_line' => $row['start_line'], 'end_line' => $row['end_line']];
            if ($row['kind'] === GodClassRule::KIND && !ReportableComponent::isExternal($row['kind'], $row['origin'])) {
                $names[$id] = ['name' => (string) $row['canonical_name'], 'language' => (string) $row['language'], 'path' => $row['relative_path']];
            }
        }

        return [$nodes, $names];
    }

    /**
     * The classes that are this project's own production code.
     *
     * @param array<string, array<string, mixed>> $nodes
     * @param array<string, array{name: string, language: string, path: ?string}> $names
     * @return array<string, true>
     */
    private function reportable(string $projectId, array $nodes, array $names): array
    {
        $statement = $this->pdo->prepare('SELECT node_id FROM classifications WHERE project_id = ? AND role = ?');
        $statement->execute([$projectId, ReportableComponent::TEST_ROLE]);
        $tests = [];
        foreach ($this->rows($statement) as $row) {
            $tests[(string) $row['node_id']] = true;
        }
        $own = array_filter($names, static fn(array $name): bool => $name['path'] === null || !ExampleModuleRule::isExamplePath($name['path']));

        return array_fill_keys(array_keys(array_intersect_key(array_diff_key($own, $tests), $nodes)), true);
    }

    /**
     * What contains each component, by id.
     *
     * @return array<string, string>
     */
    private function owners(string $projectId): array
    {
        $statement = $this->pdo->prepare("SELECT target_id, source_id FROM edges WHERE project_id = ? AND kind = 'contains' AND " . EnrichedFacts::excludeSql('edges'));
        $statement->execute([$projectId]);

        $owners = [];
        foreach ($this->rows($statement) as $row) {
            $owners[(string) $row['target_id']] = (string) $row['source_id'];
        }

        return $owners;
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
