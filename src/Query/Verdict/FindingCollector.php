<?php

declare(strict_types=1);

namespace Knossos\Query\Verdict;

use Knossos\Query\FileViolationQuery;
use Knossos\Query\GodClasses\GodClassQuery;
use Knossos\Query\GodClasses\GodClassSettings;
use Knossos\Query\LongFunctions;
use Knossos\Query\QueryServices;
use Knossos\Query\ReportableComponent;
use Knossos\Store\SnapshotFacts;
use PDO;

/**
 * Everything the active graph finds wrong, by name and complete: the pane's
 * lists show the first of each, and a comparison against a list cut short
 * would call the rest new. A list that could not be read to its end is named
 * in `partial`.
 *
 * Only `probable` dead code is taken: a `possible` one comes and goes with
 * what the graph cannot see.
 *
 * @phpstan-import-type Findings from VerdictComparison
 */
final readonly class FindingCollector
{
    private const TIMEOUT_MS = 6_000;

    /** Unused code is read a page at a time, up to this many pages. */
    private const DEAD_PAGE = 1_000;
    private const DEAD_PAGES = 5;

    /** The most cycles and violations one search lists. */
    private const LISTED = 100;

    /** What other files depend on; a method is reached through its class. */
    private const DEPENDED_ON = "('class', 'interface', 'trait', 'enum', 'function', 'module')";

    /**
     * @param PDO $pdo a migrated graph database
     * @param QueryServices $services wired against it
     */
    public function __construct(private PDO $pdo, private QueryServices $services) {}

    /**
     * Every finding of the active snapshot, by type.
     *
     * @return Findings
     */
    public function collect(string $projectId, string $root): array
    {
        $partial = [];
        $settings = GodClassSettings::fromProjectRoot($root);
        $found = $this->dead($projectId, $partial) + [
            'cycles' => $this->cycles($projectId, $partial),
            'violations' => $this->violations($projectId, $root, $partial),
            'gods' => [],
            'long' => [],
            'dependents' => $this->dependents($projectId),
            'settings' => [
                'gods' => hash('xxh128', serialize($settings)),
                'violations' => hash('xxh128', serialize(FileViolationQuery::policies($root, null)['policies'])),
            ],
        ];
        foreach ((new GodClassQuery($this->pdo))->find($projectId, $settings)['items'] as $class) {
            $found['gods'][(string) $class['component']] = [(string) $class['path'], (int) $class['line'], (int) $class['lines']];
        }
        foreach ((new LongFunctions($this->pdo))->all($projectId) as $function) {
            $found['long'][$function['component']] = [$function['path'], $function['line'], $function['lines']];
        }

        return $found + ['partial' => array_values(array_unique($partial))];
    }

    /**
     * The unused code, each one's fourth value saying that tests do use it, and the names of what may be used after all.
     *
     * @param list<string> $partial
     * @return array{dead: array<string, array{0: string, 1: int, 2: int, 3: bool}>, maybe: list<string>}
     */
    private function dead(string $projectId, array &$partial): array
    {
        $dead = ['dead' => [], 'maybe' => []];
        for ($page = 0; $page < self::DEAD_PAGES; ++$page) {
            $data = $this->services->healthQueries->architectureHealth(
                $projectId,
                candidatesOnly: true,
                candidateLimit: self::DEAD_PAGE,
                candidateOffset: $page * self::DEAD_PAGE,
                candidateConfidence: 'possible',
                candidateTimeoutMs: self::TIMEOUT_MS,
            )->data;
            foreach ($data['dead_code_candidates'] as $candidate) {
                if ($candidate['confidence'] !== 'probable') {
                    // Another file calls something by this name without saying whose: a move in or out of here is no change of use.
                    $dead['maybe'][] = (string) $candidate['component'];
                    continue;
                }
                $dead['dead'][(string) $candidate['component']] = [(string) $candidate['path'], (int) $candidate['line'], 0, ($candidate['test_only'] ?? false) === true];
            }
            // A page that is not full is the last one, unless the search itself stopped early.
            if (count($data['dead_code_candidates']) < self::DEAD_PAGE) {
                if ($data['bounds']['candidates_truncated'] !== true) {
                    return $dead;
                }
                break;
            }
        }
        $partial[] = 'dead';

        return $dead;
    }

    /**
     * The members of each cycle between types.
     *
     * @param list<string> $partial
     * @return list<list<string>>
     */
    private function cycles(string $projectId, array &$partial): array
    {
        $search = $this->services->cycleQueries->dependencyCycles($projectId, limit: self::LISTED, timeoutMs: self::TIMEOUT_MS);
        if ($search->data['bounds']['truncation_reasons'] !== []) {
            $partial[] = 'cycles';
        }

        return array_map(static fn(array $cycle): array => array_map(strval(...), array_column($cycle['members'], 'canonical_name')), $search->data['cycles']);
    }

    /**
     * The violations of the project's own rules, by rule, source and target.
     *
     * @param list<string> $partial
     * @return array<string, array{0: string, 1: int, 2: int}>
     */
    private function violations(string $projectId, string $root, array &$partial): array
    {
        $policies = FileViolationQuery::policies($root, null)['policies'];
        if ($policies === []) {
            return [];
        }
        $check = $this->services->policyQueries->checkArchitecture($projectId, $policies, limit: self::LISTED, timeoutMs: self::TIMEOUT_MS);
        if ($check->data['bounds']['truncation_reasons'] !== []) {
            $partial[] = 'violations';
        }
        $places = array_column($check->evidence, null, 'edge_id');
        $violations = [];
        foreach ($check->data['violations'] as $violation) {
            $place = $places[$violation['relationship']['id']] ?? null;
            $name = implode('|', [$violation['policy_id'], $violation['source']['canonical_name'], $violation['target']['canonical_name']]);
            $violations[$name] = [(string) ($place['path'] ?? ''), (int) ($place['start_line'] ?? 0), 0];
        }

        return $violations;
    }

    /**
     * How many other files, tests left out, use each component, with where it is declared.
     *
     * @return array<string, array{0: int, 1: string, 2: int}>
     */
    private function dependents(string $projectId): array
    {
        $statement = $this->pdo->prepare('SELECT n.canonical_name, COUNT(DISTINCT e.file_id) AS files, f.relative_path, n.start_line '
            . 'FROM edges e JOIN nodes n ON n.id = e.target_id JOIN files f ON f.id = n.file_id '
            . 'WHERE e.project_id = :project AND e.file_id IS NOT NULL AND e.file_id <> n.file_id AND n.kind IN ' . self::DEPENDED_ON
            . ' AND ' . SnapshotFacts::nativeSql('edges', 'e')
            . ' AND NOT EXISTS (SELECT 1 FROM classifications c WHERE c.node_id = e.source_id AND c.role = :test) GROUP BY n.id');
        $statement->execute(['project' => $projectId, 'test' => ReportableComponent::TEST_ROLE]);
        $dependents = [];
        foreach ($statement as $row) {
            $dependents[(string) $row['canonical_name']] = [(int) $row['files'], (string) $row['relative_path'], (int) $row['start_line']];
        }

        return $dependents;
    }
}
