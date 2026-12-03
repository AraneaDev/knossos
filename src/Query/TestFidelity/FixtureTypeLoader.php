<?php

declare(strict_types=1);

namespace Knossos\Query\TestFidelity;

use Knossos\Query\QueryBounds;
use Knossos\Query\ReportableComponent;
use Knossos\Scanner\PackagedLanguages;
use Knossos\Scanner\Protocol\NodeFact;
use Knossos\Scanner\Protocol\ScanContribution;
use Knossos\TestFidelity\Facts\EnumCases;
use Knossos\TestFidelity\Facts\FieldLists;
use Knossos\TestFidelity\Fixtures\FixtureType;
use Knossos\TestFidelity\Fixtures\FixtureTypes;
use Knossos\TestFidelity\TestFidelityGraph;
use PDO;

/**
 * The types a project's fixtures are checked against, read from its active
 * graph (Decision 6): every type and enum outside test code, each type's
 * whole field list composed over its lineage ({@see FieldLists}), and what
 * its lineage says of magic members and constructors.
 *
 * The graph is rebuilt from the stored nodes ({@see StoredNodeFacts}), so
 * it answers as the scan's own {@see TestFidelityGraph} does. Only the
 * members the check reads are loaded: the magic and constructor methods, and
 * PHP's promoted properties.
 *
 * @phpstan-import-type Enum from FixtureTypes
 */
final readonly class FixtureTypeLoader
{
    /** The node kinds that declare a type a fixture may hold, or an enum. */
    private const TYPE_KINDS = "('class', 'interface', 'trait', 'type_alias', 'enum')";

    /** The kinds a fixture's records may be of: an enum's are cases, a trait's are no record. */
    private const RECORD_KINDS = ['class', 'interface', 'type_alias'];

    /** The members the check reads, by lower-case name: the magic methods, and the constructors. */
    private const MEMBERS = "('__get', '__set', '__getattr__', '__getattribute__', '__construct', 'constructor')";

    /** The magic methods per language: a type whose lineage declares one answers to any name. */
    private const MAGIC = ['php' => ['__get', '__set'], 'python' => ['__getattr__', '__getattribute__']];

    /** The constructor per language: a type whose lineage declares one may fill a field itself. */
    private const CONSTRUCTOR = ['php' => '__construct', 'typescript' => 'constructor'];

    public function __construct(private PDO $pdo) {}

    /**
     * The project's fixture types, and for each language none of whose types
     * carries field facts, the note that says so; null when the graph holds
     * more nodes than a read takes.
     *
     * @return array{types: FixtureTypes, factless: array<string, string>}|null
     */
    public function load(string $projectId): ?array
    {
        $types = $this->rows(
            'SELECT n.kind, n.language, n.canonical_name, n.display_name, n.start_line, n.end_line, n.attributes_json, f.relative_path, '
            . 'EXISTS (SELECT 1 FROM classifications c WHERE c.project_id = n.project_id AND c.node_id = n.id AND c.role = :role) AS test '
            . 'FROM nodes n JOIN files f ON f.id = n.file_id WHERE n.project_id = :project AND n.kind IN ' . self::TYPE_KINDS . ' ORDER BY n.canonical_name, n.id',
            $projectId,
            QueryBounds::MAX_NODES,
            ['role' => ReportableComponent::TEST_ROLE],
        );
        $members = $this->rows(
            'SELECT n.kind, n.language, n.canonical_name, n.display_name, n.start_line, n.end_line, n.attributes_json, f.relative_path, 0 AS test '
            . 'FROM nodes n JOIN files f ON f.id = n.file_id WHERE n.project_id = :project AND ((n.kind = \'method\' AND lower(n.display_name) IN ' . self::MEMBERS . ') '
            . "OR (n.kind = 'property' AND json_extract(n.attributes_json, '$.promoted') = 1)) ORDER BY n.canonical_name, n.id",
            $projectId,
            QueryBounds::MAX_NODES,
        );
        $edges = $this->rows(
            'SELECT e.kind, s.attributes_json AS source, t.attributes_json AS target, sf.relative_path, e.start_line FROM edges e JOIN nodes s ON s.id = e.source_id JOIN nodes t ON t.id = e.target_id JOIN files sf ON sf.id = s.file_id '
            . 'WHERE e.project_id = :project AND s.kind IN ' . self::TYPE_KINDS . " AND e.kind IN ('contains', 'extends', 'implements', 'uses_trait') ORDER BY e.id",
            $projectId,
            QueryBounds::MAX_EDGES,
        );
        if ($types === null || $members === null || $edges === null) {
            return null;
        }
        $typeNodes = [];
        foreach ($types as $row) {
            $node = StoredNodeFacts::node($row);
            if ($node !== null) {
                $typeNodes[] = [$node, PackagedLanguages::languageOf((string) $row['language']), (bool) $row['test']];
            }
        }
        $memberNodes = array_values(array_filter(array_map(StoredNodeFacts::node(...), $members)));
        $graph = TestFidelityGraph::fromContributions([new ScanContribution('knossos.fixtures:graph', [...array_column($typeNodes, 0), ...$memberNodes], StoredNodeFacts::edges($edges))]);

        return self::index($graph, $typeNodes);
    }

    /**
     * The fixture types of the type nodes, the test code's left out.
     *
     * @param list<array{NodeFact, string, bool}> $typeNodes each type node, its language, and whether it is test code
     * @return array{types: FixtureTypes, factless: array<string, string>}
     */
    private static function index(TestFidelityGraph $graph, array $typeNodes): array
    {
        $records = $enums = $names = [];
        $languages = $withFacts = [];
        foreach ($typeNodes as [$node, $language, $test]) {
            // What may declare fields for a fixture: a class or enum node (a Rust struct, enum or union) outside test code.
            $languages[$language] = ($languages[$language] ?? 0) + (!$test && in_array($node->kind, ['class', 'enum'], true) ? 1 : 0);
            if (array_key_exists('fields', $node->attributes) || array_key_exists('cases', $node->attributes)) {
                $withFacts[$language] = true;
            }
            if ($test) {
                continue;
            }
            $names[$node->displayName] = ($names[$node->displayName] ?? 0) + 1;
            if (array_key_exists('cases', $node->attributes)) {
                $enums[] = ['language' => $language, 'name' => $node->displayName, 'canonical' => $node->canonicalName, 'cases' => EnumCases::ofNode($node)];
            } elseif (in_array($node->kind, self::RECORD_KINDS, true) && ($fields = FieldLists::of($graph, $node)) !== null) {
                $records[] = self::type($graph, $node, $language, $fields->fields());
            }
        }
        // A language none of whose types carries field facts: nothing to match its fixtures against.
        $factless = [];
        foreach (array_diff_key($languages, $withFacts) as $language => $count) {
            $factless[(string) $language] = self::factlessNote((string) $language, $count);
        }
        ksort($factless);

        return ['types' => new FixtureTypes($records, $enums, $names, $graph), 'factless' => $factless];
    }

    /**
     * The `FIXTURE_DRIFT` note for a language with `$types` class and enum
     * nodes outside test code (for Rust: its structs, enums and unions), no
     * type node of which carries field facts. Every packaged worker sends them (protocol
     * "Field lists"), so for its language none of the types qualifies here (a
     * Rust struct without `Deserialize`); any other worker may send none.
     */
    private static function factlessNote(string $language, int $types): string
    {
        if (!in_array($language, PackagedLanguages::languages(), true)) {
            return 'FIXTURE_DRIFT: no type with field facts from ' . PackagedLanguages::scannerOf($language);
        }

        return sprintf('FIXTURE_DRIFT: no %s type here declares deserialisable fields (%d %s scanned)', $language, $types, $types === 1 ? 'type' : 'types');
    }

    /**
     * One record type, with what its lineage says of magic and constructors.
     *
     * @param array<string, array{type: ?string, required: bool, line: int, visibility?: string}> $fields
     */
    private static function type(TestFidelityGraph $graph, NodeFact $node, string $language, array $fields): FixtureType
    {
        $magic = false;
        foreach (self::MAGIC[$language] ?? [] as $method) {
            $magic = $magic || $graph->member($node, $method) !== null;
        }
        $constructor = isset(self::CONSTRUCTOR[$language]) ? $graph->member($node, self::CONSTRUCTOR[$language]) : null;
        $promoted = [];
        $renamed = false;
        if ($constructor !== null && $language === 'php') {
            foreach (array_keys($fields) as $field) {
                if (($graph->member($node, '$' . $field)?->attributes['promoted'] ?? false) === true) {
                    $promoted[] = (string) $field;
                }
            }
            $params = $constructor->attributes['signature']['params'] ?? null;
            // A private or protected constructor is reached only through a factory, which may read any key.
            $renamed = ($constructor->attributes['visibility'] ?? 'public') !== 'public' || !is_array($params) || array_filter($params, static fn(mixed $param): bool => !is_array($param) || !isset($fields[(string) ($param['name'] ?? '')])) !== [];
        }

        // serde matches a closed Rust list's keys exactly: no converter the scan cannot see renames them.
        return new FixtureType($node->displayName, $node->canonicalName, $language, $node->evidence->relativePath, $fields, $magic, $constructor !== null, $renamed, $promoted, $language === 'rust');
    }

    /**
     * A query's rows, at most `$cap` of them; null when there are more.
     *
     * @param array<string, string> $parameters
     * @return list<array<string, mixed>>|null
     */
    private function rows(string $sql, string $projectId, int $cap, array $parameters = []): ?array
    {
        $statement = $this->pdo->prepare($sql . ' LIMIT :cap');
        $statement->bindValue(':project', $projectId);
        foreach ($parameters as $name => $value) {
            $statement->bindValue(':' . $name, $value);
        }
        $statement->bindValue(':cap', $cap + 1, PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return count($rows) > $cap ? null : $rows;
    }
}
