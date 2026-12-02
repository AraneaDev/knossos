<?php

declare(strict_types=1);

namespace Knossos\Mcp;

use Knossos\Enrichment\Profiles;
use Knossos\Query\AbstractArchitectureQueryService;
use Knossos\Query\GraphSizedBudget;
use Knossos\Query\QueryBounds;
use Knossos\Query\ReviewDiffService;
use Knossos\Scanner\Protocol\ConfidenceRank;

/**
 * The MCP tool catalogue: every tool this server advertises, and its input schema.
 *
 * Kept apart from ToolService because the two answer different questions. This
 * is a declaration of the protocol surface — names, descriptions, JSON Schemas,
 * behavioural annotations — which changes when a tool is added or its arguments
 * move. ToolService is the machinery that validates a call against that surface
 * and routes it. Holding both put roughly 750 lines of literal schema in front
 * of the dispatch logic in one 1,719-line file.
 *
 * The generated reference in docs/reference/mcp-tools.md is produced from these
 * definitions, so a change here is a change to the documented contract.
 */
final readonly class ToolCatalog
{
    /**
     * Every tool definition, including those requiring runtime wiring; the superset argument validation uses.
     *
     * @return list<array<string, mixed>>
     */
    public static function definitions(bool $withEnvironment = true): array
    {
        return [
            // Advertised only when the server can actually answer them, so the
            // tool list never promises something this wiring cannot do.
            ...($withEnvironment ? self::environmentDefinitions() : []),
            ...self::projectDefinitions(),
            ...self::componentDefinitions(),
            ...self::analysisDefinitions(),
            ...self::maintenanceDefinitions(),
        ];
    }

    /**
     * Self-description: where the server may read, and whether it is healthy.
     *
     * @return list<array<string, mixed>>
     */
    private static function environmentDefinitions(): array
    {
        return [
            [
                'name' => 'server_info', 'title' => 'Server info',
                'description' => 'Where this server may read and what it is. Call this first in an unfamiliar setup, or whenever a path is rejected: it returns the allowed roots, the roots file to extend to add a project, the data directory, and whether the server runs in a container (where host paths are not its paths).',
                'inputSchema' => ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false],
                'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'diagnose_runtime', 'title' => 'Diagnose runtime',
                'description' => 'Check the runtimes, scanner workers, protocol, database, and migrations. Use when a scan fails for no obvious reason. Slower than server_info because it starts each language worker.',
                'inputSchema' => ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false],
                'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
        ];
    }

    /**
     * The declared property names and required keys for a tool, or null when
     * the tool name is unknown. Memoized because definitions() is pure data.
     *
     * `enums` maps each string property with an `enum` to its allowed values,
     * and `itemEnums` each list property whose items carry one.
     *
     * @return array{properties: list<string>, required: list<string>, enums: array<string, list<string>>, itemEnums: array<string, list<string>>}|null
     */
    public static function schemaFor(string $name): ?array
    {
        /** @var array<string, array{properties: list<string>, required: list<string>, enums: array<string, list<string>>, itemEnums: array<string, list<string>>}>|null $index */
        static $index = null;
        if ($index === null) {
            $index = [];
            foreach (self::definitions() as $definition) {
                $properties = $definition['inputSchema']['properties'] ?? [];
                $properties = is_array($properties) ? $properties : [];
                $index[$definition['name']] = [
                    'properties' => array_keys($properties),
                    'required' => array_values($definition['inputSchema']['required'] ?? []),
                    'enums' => array_filter(array_map(static fn(array $spec): array => $spec['enum'] ?? [], $properties)),
                    'itemEnums' => array_filter(array_map(static fn(array $spec): array => $spec['items']['enum'] ?? [], $properties)),
                ];
            }
        }
        return $index[$name] ?? null;
    }

    /**
     * Project catalogue, scanning, retained history, and CI gate tools.
     *
     * @return list<array<string, mixed>>
     */
    private static function projectDefinitions(): array
    {
        return [
            [
                'name' => 'list_projects',
                'title' => 'List projects',
                'description' => 'Start here to find a project_id. Lists scanned projects with freshness and graph size so you can pick the right project_id before any other call.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        // Without refresh_if_stale: this tool takes no
                        // project_id, and a refresh is something that happens
                        // to one project. Advertising the option here promised
                        // a rescan that ToolService returns from before it
                        // scans anything, so the annotation below can also say
                        // what is true — nothing this tool does writes.
                        ...self::commonReadProperties(withRefresh: false),
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50],
                        'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0],
                        'include_roots' => ['type' => 'boolean', 'default' => false],
                    ],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'scan_project',
                'title' => 'Scan project',
                'description' => 'Build or refresh a project\'s architecture graph. Run this first for a new project, or when a query reports the graph is missing or stale.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'minLength' => 1, 'description' => 'Absolute path under a configured allowed root.'],
                        'name' => ['type' => 'string', 'minLength' => 1],
                        'mode' => ['type' => 'string', 'enum' => ['auto', 'full', 'incremental'], 'default' => 'auto'],
                        'max_files' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100000],
                        'max_file_bytes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100000000],
                        'worker_timeout_ms' => ['type' => 'integer', 'minimum' => 1000, 'maximum' => 120000, 'description' => 'How long a language worker may stay silent during one request, in milliseconds; every file it reports and every heartbeat restarts the wait, up to 120000 per request. Omit to use the project\'s knossos.json setting, or the built-in default (30000) when it is unset.'],
                        'snapshot_retention' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 20, 'description' => 'How many historical snapshots to keep. Omit to use the project\'s knossos.json setting, or the built-in default (5) when it is unset.'],
                        'boundaries' => [
                            'type' => 'array', 'maxItems' => 50,
                            'items' => ['type' => 'object', 'properties' => [
                                'name' => ['type' => 'string', 'minLength' => 1],
                                'path_prefix' => ['type' => 'string'],
                                'namespace_prefix' => ['type' => 'string'],
                            ], 'required' => ['name'], 'additionalProperties' => false],
                        ],
                    ],
                    'required' => ['path'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'list_snapshots',
                'title' => 'List snapshots',
                'description' => 'See a project\'s scan history. Use to find an older snapshot id to diff against or to check when it was last scanned.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
                        'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0],
                    ],
                    'required' => ['project_id'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'snapshot_diff',
                'title' => 'Snapshot diff',
                'description' => 'See what changed architecturally between two scans. Use after a rescan to review added/removed components and relationships instead of eyeballing a code diff. `test_findings` counts the test findings each side has that the other lacks (`not_recorded` when a side kept none), counted as distinct keys rather than the dashboard\'s one row per finding; `bounds.changes_truncated` says whether the graph\'s own changes were cut; `suppressions_invalid` says why a malformed knossos.json suppressed nothing.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'from_snapshot' => ['type' => 'string', 'minLength' => 1],
                        'to_snapshot' => ['type' => 'string', 'minLength' => 1, 'default' => 'active'],
                        'max_changes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 25],
                    ],
                    'required' => ['project_id', 'from_snapshot'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'quality_gate',
                'title' => 'Architecture quality gate',
                'description' => 'Check architecture budgets against a baseline in CI. Use to fail a build on regressions (new cycles, boundary breaks) rather than reviewing them by hand. `new_cycle_members` names each new cycle (its size and first 20 members), one `dependency_cycles` lists too. `metrics.new_definite_test_findings` is null when the baseline kept no test findings and no budget names it; `suppressions_invalid` says why a malformed knossos.json suppressed nothing. Test findings count as distinct keys, not the dashboard\'s one row per finding.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'baseline_snapshot' => ['type' => 'string', 'minLength' => 1],
                        'budgets' => QualityBudgetsSchema::schema(),
                        'policies' => ['type' => 'array', 'maxItems' => 50, 'items' => self::policySchema()],
                        'sarif' => ['type' => 'boolean', 'default' => false],
                        'propose_baseline' => ['type' => 'boolean', 'default' => false],
                    ],
                    'required' => ['project_id', 'baseline_snapshot', 'budgets'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'architecture_trends',
                'title' => 'Architecture trends',
                'description' => 'See how architecture metrics moved over recent scans. Use for release notes or to spot slow structural drift. Caches each snapshot\'s figures in the graph database; a very large snapshot is a `partial` point with a `reason`. Every point carries `definite_test_findings` and `stale_test_findings`, null when that snapshot kept no record, counted as distinct keys rather than the dashboard\'s one row per finding. `suppressions_invalid` says why a malformed knossos.json suppressed nothing.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'limit' => ['type' => 'integer', 'minimum' => 2, 'maximum' => 20, 'default' => 10],
                        'release_from' => ['type' => 'string', 'minLength' => 1],
                    ],
                    'required' => ['project_id'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
        ];
    }

    /**
     * Component lookup, dossier, summary, and file metric tools.
     *
     * @return list<array<string, mixed>>
     */
    private static function componentDefinitions(): array
    {
        return [
            [
                'name' => 'find_component',
                'title' => 'Find component',
                'description' => 'Locate a component by name when you are unsure of its exact canonical path, or by the file that declares it. Returns ranked candidates; a function or method comes with `signature`, the line to call it by (parameters, types, return). Use before inspect_component when the name is ambiguous.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'name' => ['type' => 'string', 'minLength' => 1],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
                    ],
                    'required' => ['project_id', 'name'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'inspect_component',
                'title' => 'Inspect component',
                'description' => 'Get the full dossier for one component (its roles, boundary, containment, relationships, evidence, and for a function or method its `signature` line) in a single call. Faster than opening and cross-referencing several files by hand.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'component' => ['type' => 'string', 'minLength' => 1],
                        'max_relationships' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25],
                        'max_children' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25],
                        'min_confidence' => ['type' => 'string', 'enum' => ConfidenceRank::enum(), 'default' => 'possible'],
                    ],
                    'required' => ['project_id', 'component'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'list_usages',
                'title' => 'List usages',
                'description' => 'List every usage site of a symbol with file:line evidence: one row per occurrence. Use instead of grepping for callers; where impact_analysis gives the transitive set, this gives the exact call sites.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'symbol' => ['type' => 'string', 'minLength' => 1],
                        'edge_kinds' => self::edgeKindsSchema(),
                        'min_confidence' => ['type' => 'string', 'enum' => ConfidenceRank::enum(), 'default' => 'possible'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 100],
                        'exclude_tests' => ['type' => 'boolean', 'default' => false, 'description' => 'Leave out usages from test code.'],
                    ],
                    'required' => ['project_id', 'symbol'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'architecture_summary',
                'title' => 'Architecture summary',
                'description' => 'Get a one-call overview of the codebase by language, node kind, and relationship kind. Use to orient yourself in an unfamiliar project before drilling in.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50],
                    ],
                    'required' => ['project_id'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'export_agent_brief',
                'title' => 'Export agent brief',
                'description' => 'Render a compact markdown orientation brief (boundaries, entry points, key hubs) sized for a CLAUDE.md/AGENTS.md section, so future agent sessions start pre-oriented without tool calls.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'max_chars' => ['type' => 'integer', 'minimum' => 1000, 'maximum' => 20000, 'default' => 4000, 'description' => 'Brief size budget; whole sections are omitted (and reported) to fit.'],
                    ],
                    'required' => ['project_id'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            self::fileMetricsDefinition(), self::untestedCodeDefinition(),
            CreationBriefToolDefinition::definition(), AuditTestsToolDefinition::definition(), ...TestFidelityToolDefinitions::definitions(),
            [
                'name' => 'file_context',
                'title' => 'File context',
                'description' => 'One file\'s architectural context in one short answer: its boundary and the declared rules that bind it, how many files depend on it (and the closest few), the tests that reach it, and its latest commits. Call it before editing a file you have not read about, instead of grepping for its callers.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'path' => ['type' => 'string', 'minLength' => 1, 'description' => 'The file, relative to the project root or absolute under it.'],
                    ],
                    'required' => ['project_id', 'path'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'list_diagnostics',
                'title' => 'List diagnostics',
                'description' => 'The scan diagnostics of the active graph (compiler and worker errors, warnings, notes) by file and line, with the scanner that recorded each. Filter by severity or path prefix.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'severity' => ['type' => 'string', 'enum' => ['error', 'warning', 'info']],
                        'path_prefix' => ['type' => 'string', 'minLength' => 1],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 100],
                        'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0],
                    ],
                    'required' => ['project_id'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'list_annotations',
                'title' => 'List annotations',
                'description' => 'List durable annotations recorded on components, each with its author (user or model) and a component_status saying whether its component is present in the active graph or missing (renamed or moved; a missing one has a suggested_component when exactly one component added since a retained snapshot last held its name matches it by kind and short name, else null; suggestions are computed over the rows on the returned page), optionally filtered by component or kind.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'component' => ['type' => 'string', 'minLength' => 1],
                        'kind' => ['type' => 'string', 'enum' => ['intended_boundary', 'confirmed_dead', 'false_positive', 'intentional', 'note', 'check']],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 100],
                        'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0],
                    ],
                    'required' => ['project_id'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
        ];
    }

    /**
     * Graph traversal, impact, policy, diagram, and search tools.
     *
     * @return list<array<string, mixed>>
     */
    private static function analysisDefinitions(): array
    {
        return [
            [
                'name' => 'explain_flow',
                'title' => 'Explain flow',
                'description' => 'Answer \'how does A reach B?\' Traces evidence-backed static paths between two components, more reliable than grepping call sites across layers.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'from' => ['type' => 'string', 'minLength' => 1],
                        'to' => ['type' => 'string', 'minLength' => 1],
                        'max_depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12, 'default' => 6],
                        'max_paths' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 5],
                        'edge_kinds' => self::edgeKindsSchema(),
                        'min_confidence' => ['type' => 'string', 'enum' => ConfidenceRank::enum(), 'default' => 'possible'],
                        'timeout_ms' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5000, 'default' => 3000],
                        'both_directions' => ['type' => 'boolean', 'default' => false, 'description' => 'When from reaches to by no route, look from to to from as well; the answer then says reversed.'],
                        'profile' => ['type' => 'string', 'pattern' => Profiles::PATTERN, 'description' => 'Follow only paths valid in this profile (an enricher edge attribute, such as a brand): an enricher edge tagged only with other profiles is not followed, and unprofiled edges always are. Without it, the first profiled edge a path crosses binds that path.'],
                    ],
                    'required' => ['project_id', 'from', 'to'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'impact_analysis',
                'title' => 'Impact analysis',
                'description' => 'Before editing a symbol, find everything that depends on it. Answers \'what breaks if I change this?\' by following real static references, so it is more complete than grepping for callers.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'symbol' => ['type' => 'string', 'minLength' => 1],
                        'max_depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 8, 'default' => 6],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 100],
                        'edge_kinds' => self::edgeKindsSchema(),
                        'min_confidence' => ['type' => 'string', 'enum' => ConfidenceRank::enum(), 'default' => 'possible'],
                        'timeout_ms' => self::scaledTimeout(),
                        'seed_members' => ['type' => 'boolean', 'default' => true, 'description' => 'Start from a class\'s or module\'s members too, so a caller of a static method counts; each dependant found that way names the member as via_member.'],
                        'rings' => ['type' => 'boolean', 'default' => false, 'description' => 'Add rings: the dependants counted one hop out, two, and three or more, tests counted apart, by path confidence.'],
                    ],
                    'required' => ['project_id', 'symbol'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'dependency_cycles',
                'title' => 'Dependency cycles',
                'description' => 'Find circular dependencies. Use before a refactor to see which modules are tangled, instead of tracing imports by hand.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'edge_kinds' => self::edgeKindsSchema(),
                        'min_confidence' => ['type' => 'string', 'enum' => ConfidenceRank::enum(), 'default' => 'possible'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
                        'max_nodes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => QueryBounds::MAX_NODES, 'default' => QueryBounds::MAX_NODES],
                        'max_edges' => ['type' => 'integer', 'minimum' => 1, 'maximum' => QueryBounds::MAX_EDGES, 'default' => QueryBounds::MAX_EDGES],
                        'timeout_ms' => self::scaledTimeout(),
                        'include_self_loops' => ['type' => 'boolean', 'default' => false, 'description' => 'Include single-symbol self-recursion; excluded by default because recursion is not an architectural cycle.'],
                        'within_type' => ['type' => 'boolean', 'default' => false, 'description' => 'Also list cycles whose members all sit in one class, interface, trait or enum, after the others, each marked within_type with its type; single-symbol recursion stays out.'],
                        'include_facades' => ['type' => 'boolean', 'default' => false, 'description' => 'Keep the edges a re-export facade adds: re_exports edges and imports between a module and its own ancestor (a parent re-exporting its children while they import shared items back through it). Left out by default, so a real cycle between siblings stands out.'],
                    ],
                    'required' => ['project_id'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'architecture_health',
                'title' => 'Architecture health',
                'description' => 'Rank the structural hotspots, hubs, and likely-dead code. Use to decide where cleanup or extra test coverage pays off most.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'edge_kinds' => self::edgeKindsSchema(),
                        'min_confidence' => ['type' => 'string', 'enum' => ConfidenceRank::enum(), 'default' => 'possible'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
                        'max_nodes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => QueryBounds::MAX_NODES, 'default' => QueryBounds::MAX_NODES],
                        'max_edges' => ['type' => 'integer', 'minimum' => 1, 'maximum' => QueryBounds::MAX_EDGES, 'default' => QueryBounds::MAX_EDGES],
                        'timeout_ms' => self::scaledTimeout(),
                        'include_external' => ['type' => 'boolean', 'default' => false, 'description' => 'Include external/unresolved symbols (builtins, vendor targets) in hubs and hotspots.'],
                        'include_tests' => ['type' => 'boolean', 'default' => false, 'description' => 'Include test-role components in hubs and hotspots.'],
                        'candidate_confidence' => ['type' => 'string', 'enum' => ['probable', 'possible'], 'default' => 'possible', 'description' => 'Report only dead-code candidates at this confidence or above; probable leaves out framework-invoked members.'],
                        'candidate_offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0, 'description' => 'Skip this many dead-code candidates, to page past the first page; pagination.next_offset says where the next page starts, also when max_chars cut this one short.'],
                        'candidate_limit' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000, 'default' => 0, 'description' => 'How many dead-code candidates one page lists; 0 means the value of limit. At most 100, or 1000 with candidates_only. Set it to page through the candidates without paging the hubs and hotspots too.'],
                        'candidates_only' => ['type' => 'boolean', 'default' => false, 'description' => 'Answer with the dead-code candidates alone, each as component, kind, path, line, reachability, confidence and reason_code, plus their tallies: no hubs, hotspots or histogram are computed or sent, and candidate_limit may go to 1000.'],
                        'path_prefix' => ['type' => 'string', 'maxLength' => 1000, 'description' => 'Only list dead-code candidates under this project-relative path; the candidate counts then describe that part.'],
                        'include_annotated' => ['type' => 'boolean', 'default' => false, 'description' => 'Also list the candidates a false_positive or intentional annotation hid, each with its annotation and hidden_by_annotation.'],
                        'include_untyped_receiver' => ['type' => 'boolean', 'default' => false, 'description' => 'Also list the candidates whose only ground for doubt is a call by their name on a receiver the scan could not type (reason_code untyped_receiver), after every other candidate; left out by default and counted in bounds.excluded_untyped_receiver.'],
                        'include_examples' => ['type' => 'boolean', 'default' => false, 'description' => 'Also judge example code (examples/, example/, samples/, demo/ outside a source root, docs/**/examples/) as dead-code candidates; left out by default and counted in bounds.excluded_example_components.'],
                        'candidate_timeout_ms' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60000, 'default' => 5000, 'description' => 'Time budget for finding dead-code candidates across the whole project, separate from timeout_ms, which bounds the hub walk. When it runs out, bounds.candidate_truncation_reasons holds time_limit.'],
                    ],
                    'required' => ['project_id'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'check_architecture',
                'title' => 'Check architecture policies',
                'description' => 'Verify declared boundary rules still hold. Use to confirm a change did not introduce a forbidden cross-boundary dependency. Without `policies`, checks the ones the project declares in knossos.json.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'policies' => [
                            'type' => 'array', 'minItems' => 1, 'maxItems' => 50,
                            'items' => self::policySchema(),
                        ],
                        'min_confidence' => ['type' => 'string', 'enum' => ConfidenceRank::enum(), 'default' => 'possible'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 100],
                        'max_edges' => ['type' => 'integer', 'minimum' => 1, 'maximum' => QueryBounds::MAX_EDGES, 'default' => QueryBounds::MAX_EDGES],
                        'timeout_ms' => self::scaledTimeout(),
                    ],
                    'required' => ['project_id'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'suggest_location',
                'title' => 'Suggest location',
                'description' => 'Decide where new code for a feature belongs. Ranks existing boundaries by lexical and dependency fit so a new file lands in a cohesive place.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'feature_description' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 5],
                        'max_members' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50000, 'default' => 20000],
                        'max_edges' => ['type' => 'integer', 'minimum' => 1, 'maximum' => QueryBounds::MAX_EDGES, 'default' => QueryBounds::MAX_EDGES],
                        'timeout_ms' => self::scaledTimeout(),
                        'ranking_mode' => ['type' => 'string', 'enum' => ['deterministic', 'semantic_if_available'], 'default' => 'deterministic'],
                    ],
                    'required' => ['project_id', 'feature_description'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'change_impact',
                'title' => 'Change-aware impact',
                'description' => 'Blend static blast radius with recent Git churn to prioritize review. Use when you want impact ranked by risk, beyond the plain reachable set.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'symbol' => ['type' => 'string', 'minLength' => 1],
                        'since_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 3650, 'default' => 90],
                        'max_commits' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5000, 'default' => 500],
                        'max_depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 8, 'default' => 4],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 100],
                        'edge_kinds' => self::edgeKindsSchema(),
                        'min_confidence' => ['type' => 'string', 'enum' => ConfidenceRank::enum(), 'default' => 'possible'],
                        'timeout_ms' => self::scaledTimeout(),
                    ],
                    'required' => ['project_id', 'symbol'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'changed_files_impact',
                'title' => 'Changed files impact',
                'description' => 'Map changed files to the components they affect, to scope review or tests to what a change touches. Pass either files, or working_tree: true (optionally with base_ref) to let Git supply them. bounds.truncation_reasons names each bound that cut the answer (time_limit, result_limit, direct_component_limit, changed_file_limit).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'files' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'minLength' => 1], 'description' => 'Explicit changed paths (repo-relative). Mutually exclusive with working_tree.'],
                        'working_tree' => ['type' => 'boolean', 'default' => false, 'description' => 'Take the change set from Git instead of files. Required to use base_ref.'],
                        'base_ref' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'description' => 'Git ref to diff the working tree against. Requires working_tree: true.'],
                        'max_depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 8, 'default' => 4],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 100],
                        'edge_kinds' => self::edgeKindsSchema(),
                        'min_confidence' => ['type' => 'string', 'enum' => ConfidenceRank::enum(), 'default' => 'possible'],
                        'timeout_ms' => self::scaledTimeout(),
                    ],
                    'required' => ['project_id'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            ...self::changeAnalysisDefinitions(),
        ];
    }

    /**
     * Test-impact, review, context, diagram, boundary, and search tools.
     *
     * @return list<array<string, mixed>>
     */
    private static function changeAnalysisDefinitions(): array
    {
        return [
            [
                'name' => 'test_impact',
                'title' => 'Test impact',
                'description' => 'Map a change set to the test files that statically exercise it, ranked by distance. Use to run the relevant tests first in an edit-test loop; the list is a lower bound, so the full suite still has to run. A `launches` hop (a test driving a script in another process) costs no depth; when the search stops at max_depth with dependants unread, bounds.truncation_reasons names depth_horizon.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'files' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'minLength' => 1]],
                        'working_tree' => ['type' => 'boolean', 'default' => false],
                        'base_ref' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
                        'max_depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12, 'default' => 4],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 100],
                        'edge_kinds' => self::edgeKindsSchema(),
                        'min_confidence' => ['type' => 'string', 'enum' => ConfidenceRank::enum(), 'default' => 'possible'],
                        'timeout_ms' => self::scaledTimeout(),
                    ],
                    'required' => ['project_id'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'review_diff',
                'title' => 'Review diff',
                'description' => 'One-call architectural review of a change set: blast radius, boundary-policy violations touching the change, quality-gate delta vs the last snapshot, and cycles the change participates in. Defaults to the working tree; policies/budgets default to knossos.json. The change\'s dependants are read by one walk from all its components; limit caps only the change.impacted_components listed, change.impacted_total counts them all (direct components apart), and the policy and cycle sections match the whole set. A change whose reading was cut (its time share, Git\'s or the components\' cap) is status truncated, with change.truncation_reasons naming the bounds.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'base_ref' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
                        'files' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'minLength' => 1]],
                        'policies' => ['type' => 'array', 'maxItems' => 50, 'items' => self::policySchema()],
                        'budgets' => QualityBudgetsSchema::schema(),
                        'baseline_snapshot' => ['type' => 'string', 'minLength' => 1],
                        'max_depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 8, 'default' => 4],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 100],
                        'min_confidence' => ['type' => 'string', 'enum' => ConfidenceRank::enum(), 'default' => 'possible'],
                        'timeout_ms' => ['type' => 'integer', 'minimum' => 1, 'maximum' => ReviewDiffService::MAX_TIMEOUT_MS, 'default' => ReviewDiffService::DEFAULT_TIMEOUT_MS, 'description' => 'Budget for the whole review, in milliseconds. The quality gate runs last with what the other sections left; once that is spent it reports status truncated (reason time_limit) instead of a verdict.'],
                    ],
                    'required' => ['project_id'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'architecture_context',
                'title' => 'Architecture context',
                'description' => 'Assemble a bounded, task-shaped evidence bundle (summary + likely location + impact + dossiers) for a coding task in one call. Use at the start of a task to load just-enough context cheaply.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'verbosity' => ['type' => 'string', 'enum' => ['compact', 'full'], 'default' => 'compact', 'description' => 'compact (default) trims evidence to a preview; full returns all evidence.'],
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'task_description' => ['type' => 'string', 'maxLength' => 2000],
                        'files' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'minLength' => 1]],
                        'max_chars' => ['type' => 'integer', 'minimum' => 4000, 'maximum' => 100000, 'default' => 30000],
                        'timeout_ms' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5000, 'default' => 1500],
                        'include_source' => ['type' => 'boolean', 'default' => false, 'description' => 'Inline bounded source snippets (≤40 lines each) for the included dossiers, read from the working tree.'],
                    ],
                    'required' => ['project_id'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'export_diagram',
                'title' => 'Export diagram',
                'description' => 'Render the current graph as Mermaid or PlantUML source. Use to embed an up-to-date architecture diagram in docs without a renderer.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'format' => ['type' => 'string', 'enum' => ['mermaid', 'plantuml'], 'default' => 'mermaid'],
                        'boundary' => ['type' => 'string', 'minLength' => 1],
                        'edge_kinds' => self::edgeKindsSchema(),
                        'min_confidence' => ['type' => 'string', 'enum' => ConfidenceRank::enum(), 'default' => 'possible'],
                        'direction' => ['type' => 'string', 'enum' => ['LR', 'TB'], 'default' => 'LR'],
                        'max_nodes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 400, 'default' => 200],
                        'max_edges' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 500],
                    ],
                    'required' => ['project_id'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'list_boundaries', 'title' => 'List boundaries',
                'description' => 'List the architecture boundaries and sample members. Use to learn how the codebase is partitioned before navigating it.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    ...self::commonReadProperties(),
                    'project_id' => ['type' => 'string', 'minLength' => 1],
                    'source' => ['type' => 'string', 'enum' => ['explicit', 'inferred']],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0],
                ], 'required' => ['project_id'], 'additionalProperties' => false],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'search_architecture', 'title' => 'Search architecture',
                'description' => 'Search components by name, attribute, role, or the text of a note on them, with structured filters. Use when you know a trait of what you want but not its exact name.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    ...self::commonReadProperties(),
                    'project_id' => ['type' => 'string', 'minLength' => 1],
                    'query' => ['type' => 'string', 'minLength' => 1],
                    'kinds' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'string']],
                    'roles' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'string']],
                    'boundary_ids' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'string']],
                    'confidences' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'string', 'enum' => ConfidenceRank::enum()]],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0],
                    'files' => ['type' => 'boolean', 'default' => false, 'description' => 'Also list the project files whose path holds every term, and when the query names a file no component matches, what that file declares.'],
                ], 'required' => ['project_id', 'query'], 'additionalProperties' => false],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
        ];
    }

    /**
     * Destructive or state-changing upkeep tools.
     *
     * @return list<array<string, mixed>>
     */
    private static function maintenanceDefinitions(): array
    {
        return [
            [
                'name' => 'annotate_component', 'title' => 'Annotate component',
                'description' => 'Record, extend, confirm, move or remove your own (model) annotation on a component; it survives rescans and never changes a user note. false_positive and intentional remove the component from dead-code candidates. Preview by default; pass execute to apply.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'project_id' => ['type' => 'string', 'minLength' => 1],
                    'component' => ['type' => 'string', 'minLength' => 1],
                    'kind' => ['type' => 'string', 'enum' => ['intended_boundary', 'confirmed_dead', 'false_positive', 'intentional', 'note']],
                    'value' => ['type' => 'string', 'maxLength' => 2000, 'default' => ''],
                    'evidence_paths' => ['type' => 'array', 'maxItems' => 5, 'items' => ['type' => 'string', 'minLength' => 1], 'description' => 'Files your note rests on besides the component\'s own, scanned or not (a CI script counts); it is marked stale when one changes.'],
                    'remove' => ['type' => 'boolean', 'default' => false],
                    'replace' => ['type' => 'boolean', 'default' => false, 'description' => 'Replace a different model note stored here; without it such a write is refused and the stored note returned, so you can extend it instead.'],
                    'confirm' => ['type' => 'boolean', 'default' => false, 'description' => 'You checked a stale note and it still holds: rest it on its files as they are now, keeping its text and cited files. Takes no value, evidence_paths, remove or replace.'],
                    'move_to' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000, 'description' => 'Move your note from component, a name the graph lost (list_annotations says missing, often with a suggested_component), to this component, keeping its text and the basis it was written against, so it reads stale when its component\'s code changed; check it and confirm it. Takes no value, evidence_paths, remove, replace or confirm.'],
                    'execute' => ['type' => 'boolean', 'default' => false],
                ], 'required' => ['project_id', 'component', 'kind'], 'additionalProperties' => false],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'remove_project', 'title' => 'Remove project',
                'description' => 'Delete a project and its stored graph. Preview by default; pass execute to actually remove. Use to clean up projects you no longer query.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'project_id' => ['type' => 'string', 'minLength' => 1],
                    'execute' => ['type' => 'boolean', 'default' => false],
                ], 'required' => ['project_id'], 'additionalProperties' => false],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
            [
                'name' => 'move_project', 'title' => 'Move project',
                'description' => "Carry a moved checkout's notes to the project its new root scans as, then remove the old project. Preview by default. Use when a scan warns that an orphaned project matches.",
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'from' => ['type' => 'string', 'minLength' => 1],
                    'to' => ['type' => 'string', 'minLength' => 1],
                    'execute' => ['type' => 'boolean', 'default' => false],
                ], 'required' => ['from', 'to'], 'additionalProperties' => false],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
            [
                'name' => 'export_notes', 'title' => 'Export notes',
                'description' => 'Write every annotation of the project at path to knossos-notes.json in its root (or file). Use to move notes to another machine, share them, or back them up.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'path' => ['type' => 'string', 'minLength' => 1],
                    'file' => ['type' => 'string', 'minLength' => 1],
                ], 'required' => ['path'], 'additionalProperties' => false],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
            [
                'name' => 'import_notes', 'title' => 'Import notes',
                'description' => 'Import a knossos-notes.json into the project path scans as, later edit winning. Preview by default.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'path' => ['type' => 'string', 'minLength' => 1],
                    'file' => ['type' => 'string', 'minLength' => 1],
                    'execute' => ['type' => 'boolean', 'default' => false],
                ], 'required' => ['path'], 'additionalProperties' => false],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
            [
                'name' => 'cleanup_stale_scans', 'title' => 'Clean up stale scans',
                'description' => 'Remove failed, cancelled, or abandoned scan records. Preview by default. Use for housekeeping when the scan history is cluttered.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'project_id' => ['type' => 'string', 'minLength' => 1],
                    'older_than_hours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 8760, 'default' => 24],
                    'execute' => ['type' => 'boolean', 'default' => false],
                ], 'required' => ['project_id'], 'additionalProperties' => false],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'maintain_database', 'title' => 'Maintain database',
                'description' => 'Check integrity, or run a checkpoint, optimize, vacuum or backup of the graph store. Use for routine upkeep or before an upgrade.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'action' => ['type' => 'string', 'enum' => ['integrity', 'checkpoint', 'optimize', 'vacuum', 'backup']],
                    'execute' => ['type' => 'boolean', 'default' => false],
                    'backup_name' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 127, 'pattern' => '^[A-Za-z0-9][A-Za-z0-9._-]{0,119}\\.sqlite$', 'description' => 'A plain filename ending in .sqlite, with no directory part; the backup is written inside the server\'s data directory.'],
                ], 'required' => ['action'], 'additionalProperties' => false],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
        ];
    }

    /**
     * The `edge_kinds` filter: as many distinct kinds as the dependency
     * relationships there are, so a client can name every one of them.
     *
     * @return array<string, mixed>
     */
    private static function edgeKindsSchema(): array
    {
        return ['type' => 'array', 'maxItems' => count(AbstractArchitectureQueryService::IMPACT_EDGE_KINDS), 'items' => ['type' => 'string']];
    }

    /**
     * Properties shared by every read tool; handled centrally in call(), so
     * handlers' keys() allow-lists never see them.
     *
     * @param bool $withRefresh whether this tool can actually repair a stale
     *        graph before answering. Only a tool that takes a project_id can:
     *        StaleScanRefresher::refreshIfStale() reads that argument and returns
     *        before scanning anything without one, so declaring the option on
     *        a tool that has no project to refresh advertises behaviour the
     *        tool cannot perform, and drags a false readOnlyHint along with it.
     *
     * @return array<string, mixed>
     */
    public static function commonReadProperties(bool $withRefresh = true): array
    {
        $properties = [
            // These three ride on every read tool, so each word here is paid
            // for on every turn of every session: one clause each. The full
            // behaviour is in docs/reference/mcp-tools.md and in the result's
            // own meta (dropped_items, the staleness warning).
            'verbosity' => ['type' => 'string', 'enum' => ['compact', 'full'], 'default' => 'compact', 'description' => 'full returns all evidence; compact a preview.'],
            'max_chars' => ['type' => 'integer', 'minimum' => 4000, 'maximum' => 100000, 'default' => 30000, 'description' => 'Result size budget; evidence is trimmed first.'],
        ];
        if ($withRefresh) {
            $properties['refresh_if_stale'] = ['type' => 'boolean', 'default' => true, 'description' => 'Rescan a stale graph first when it fits the latency budget.'];
        }

        return $properties;
    }

    /**
     * The `timeout_ms` of a walk tool: no fixed default, because an omitted
     * one scales with the graph ({@see GraphSizedBudget}). A schema default
     * would invite a client that fills defaults in to pin every call to it.
     *
     * @return array<string, mixed>
     */
    private static function scaledTimeout(): array
    {
        return [
            'type' => 'integer', 'minimum' => 1, 'maximum' => GraphSizedBudget::CEILING_MS,
            'description' => 'Omitted: scales with the graph, 1000 ms plus 1 per 50 edges, at most 5000.',
        ];
    }

    /**
     * One boundary policy, the same shape wherever a tool accepts policies.
     *
     * `check_architecture`, `quality_gate` and `review_diff` all take the same
     * policy object, and the last reads it straight from knossos.json. Only the
     * first used to describe it: the other two advertised "any object", so an
     * agent reading their schema had no way to learn the keys, and a misspelled
     * `deny_target` looked as valid as the real one.
     *
     * @return array<string, mixed>
     */
    private static function policySchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
                'from_boundary' => ['type' => 'string', 'minLength' => 1],
                'allow_targets' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'minLength' => 1]],
                'deny_targets' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'minLength' => 1]],
                'edge_kinds' => ['type' => 'array', 'maxItems' => count(AbstractArchitectureQueryService::IMPACT_EDGE_KINDS), 'items' => ['type' => 'string', 'minLength' => 1]],
            ],
            'required' => ['id', 'from_boundary'],
            'anyOf' => [['required' => ['allow_targets']], ['required' => ['deny_targets']]],
            'additionalProperties' => false,
        ];
    }

    /**
     * The untested_code schema, kept separate like file_metrics: a list, not a walk from one component.
     *
     * @return array<string, mixed>
     */
    private static function untestedCodeDefinition(): array
    {
        return [
            'name' => 'untested_code',
            'title' => 'Untested code',
            'description' => 'List the files, or the classes and functions, no test reaches through the graph: where a change goes out with nothing checking it. Static, so a test reaching code through a framework or a callback is not seen.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    ...self::commonReadProperties(),
                    'project_id' => ['type' => 'string', 'minLength' => 1],
                    'granularity' => ['type' => 'string', 'enum' => ['files', 'components'], 'default' => 'files', 'description' => 'files lists whole files no test reaches, largest first; components lists each class, function and method.'],
                    'path_prefix' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000, 'description' => 'Only list what sits under this project-relative path.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0],
                    'max_nodes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200000, 'default' => 200000, 'description' => 'Most components the walk from the tests visits.'],
                    'timeout_ms' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60000, 'default' => 5000],
                ],
                'required' => ['project_id'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
        ];
    }

    /**
     * The file_metrics schema, kept separate because it shares no options with the graph queries.
     *
     * @return array<string, mixed>
     */
    private static function fileMetricsDefinition(): array
    {
        return [
            'name' => 'file_metrics',
            'title' => 'File metrics',
            'description' => 'Find the largest or longest files. Use to spot refactor targets without shelling out to wc/find.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    ...self::commonReadProperties(),
                    'project_id' => ['type' => 'string', 'minLength' => 1],
                    'path_contains' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000],
                    'language' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
                    'sort_by' => ['type' => 'string', 'enum' => ['path', 'line_count'], 'default' => 'line_count'],
                    'order' => ['type' => 'string', 'enum' => ['asc', 'desc'], 'default' => 'desc'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0],
                ],
                'required' => ['project_id'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
        ];
    }
}
