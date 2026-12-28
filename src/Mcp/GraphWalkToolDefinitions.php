<?php

declare(strict_types=1);

namespace Knossos\Mcp;

use Knossos\Enrichment\Profiles;
use Knossos\Query\GraphSizedBudget;
use Knossos\Query\QueryBounds;
use Knossos\Scanner\Protocol\ConfidenceRank;

/**
 * The graph walk tools' definitions: explain_flow, impact_analysis,
 * dependency_cycles and architecture_health. Kept out of {@see ToolCatalog},
 * which is at its length cap, in the order the catalogue lists them.
 */
final readonly class GraphWalkToolDefinitions
{
    /** The read-only counterpart to a ranked graph query.
     * @return array<string, mixed>
     */
    public static function continuation(): array
    {
        return [
            'name' => 'continue_result',
            'title' => 'Continue result',
            'description' => 'Read the next retained rows for one section of the original snapshot. Use a cursor from its actions within ten minutes. Does not rescan or extend a search.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    ...ToolCatalog::commonReadProperties(false),
                    'project_id' => ['type' => 'string', 'minLength' => 1],
                    'cursor' => ['type' => 'string', 'minLength' => 1],
                ],
                'required' => ['project_id', 'cursor'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
        ];
    }

    /** The behavioural annotations every walk shares, as the catalogue declares a read tool's. */
    private const ANNOTATIONS = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];

    /**
     * The definitions, each walk with its edge kinds and a timeout that scales with the graph.
     *
     * @return list<array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            [
                'name' => 'explain_flow',
                'title' => 'Explain flow',
                'description' => 'Answer \'how does A reach B?\' Traces evidence-backed static paths between two components, more reliable than grepping call sites across layers.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...ToolCatalog::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'from' => ['type' => 'string', 'minLength' => 1],
                        'to' => ['type' => 'string', 'minLength' => 1],
                        'max_depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12, 'default' => 6],
                        'max_paths' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 5],
                        'edge_kinds' => ToolCatalog::edgeKindsSchema(),
                        'min_confidence' => ['type' => 'string', 'enum' => ConfidenceRank::enum(), 'default' => 'possible'],
                        'timeout_ms' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5000, 'default' => 3000],
                        'both_directions' => ['type' => 'boolean', 'default' => false, 'description' => 'When from reaches to by no route, look from to to from as well; the answer then says reversed.'],
                        'profile' => ['type' => 'string', 'pattern' => Profiles::PATTERN, 'description' => 'Follow only paths valid in this profile (an enricher edge attribute, such as a brand): an enricher edge tagged only with other profiles is not followed, and unprofiled edges always are. Without it, the first profiled edge a path crosses binds that path.'],
                    ],
                    'required' => ['project_id', 'from', 'to'],
                    'additionalProperties' => false,
                ],
                'annotations' => self::ANNOTATIONS,
            ],
            [
                'name' => 'impact_analysis',
                'title' => 'Impact analysis',
                'description' => 'Before editing a symbol, find everything that depends on it. Answers \'what breaks if I change this?\' by following real static references, so it is more complete than grepping for callers. One call with max_depth names the callers of callers too, per file with line and distance.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...ToolCatalog::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'symbol' => ['type' => 'string', 'minLength' => 1],
                        'max_depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 8, 'default' => 6],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 100],
                        'edge_kinds' => ToolCatalog::edgeKindsSchema(),
                        'min_confidence' => ['type' => 'string', 'enum' => ConfidenceRank::enum(), 'default' => 'possible'],
                        'timeout_ms' => ToolCatalog::scaledTimeout(),
                        'seed_members' => ['type' => 'boolean', 'default' => true, 'description' => 'Start from a class\'s or module\'s members too, so a caller of a static method counts; each dependant found that way names the member as via_member.'],
                        'rings' => ['type' => 'boolean', 'default' => false, 'description' => 'Add rings: the dependants counted one hop out, two, and three or more, tests counted apart, by path confidence.'],
                        'by_file' => ['type' => 'boolean', 'default' => true, 'description' => 'Keep the default to get every caller: all of them by name and line, grouped per file, tests counted, whatever limit says. False returns raw edge records, which are cut after about ten.'],
                    ],
                    'required' => ['project_id', 'symbol'],
                    'additionalProperties' => false,
                ],
                'annotations' => self::ANNOTATIONS,
            ],
            [
                'name' => 'dependency_cycles',
                'title' => 'Dependency cycles',
                'description' => 'Find circular dependencies. Use before a refactor to see which modules are tangled, instead of tracing imports by hand. Lists the largest cycles first, a page at a time: pass pagination.next_offset as offset for the next. Standard names every member of each cycle; response_profile full adds the relationships that close it.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...ToolCatalog::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'edge_kinds' => ToolCatalog::edgeKindsSchema(),
                        'min_confidence' => ['type' => 'string', 'enum' => ConfidenceRank::enum(), 'default' => 'possible'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
                        'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0, 'description' => 'Skip this many cycles, largest first; bounds.cycles_total counts them all.'],
                        'max_nodes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => QueryBounds::MAX_NODES, 'default' => QueryBounds::MAX_NODES],
                        'max_edges' => ['type' => 'integer', 'minimum' => 1, 'maximum' => QueryBounds::MAX_EDGES, 'default' => QueryBounds::MAX_EDGES],
                        'timeout_ms' => ToolCatalog::scaledTimeout(GraphSizedBudget::MAX_MS),
                        'include_self_loops' => ['type' => 'boolean', 'default' => false, 'description' => 'Include single-symbol self-recursion; excluded by default because recursion is not an architectural cycle.'],
                        'within_type' => ['type' => 'boolean', 'default' => false, 'description' => 'Also list cycles whose members all sit in one class, interface, trait or enum, after the others, each marked within_type with its type; single-symbol recursion stays out.'],
                        'include_facades' => ['type' => 'boolean', 'default' => false, 'description' => 'Keep the edges a re-export facade adds: re_exports edges and imports between a module and its own ancestor (a parent re-exporting its children while they import shared items back through it). Left out by default, so a real cycle between siblings stands out.'],
                        'include_deferred_imports' => ['type' => 'boolean', 'default' => false, 'description' => 'Keep imports that run only when the code around them is called, such as a Python import inside a function body. Left out by default: they close no cycle when the modules load.'],
                    ],
                    'required' => ['project_id'],
                    'additionalProperties' => false,
                ],
                'annotations' => self::ANNOTATIONS,
            ],
            [
                'name' => 'architecture_health',
                'title' => 'Architecture health',
                'description' => 'Rank the structural hotspots, hubs, god classes, and likely-dead code. Use to decide where cleanup or extra test coverage pays off most.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        ...ToolCatalog::commonReadProperties(),
                        'project_id' => ['type' => 'string', 'minLength' => 1],
                        'edge_kinds' => ToolCatalog::edgeKindsSchema(),
                        'min_confidence' => ['type' => 'string', 'enum' => ConfidenceRank::enum(), 'default' => 'possible'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
                        'max_nodes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => QueryBounds::MAX_NODES, 'default' => QueryBounds::MAX_NODES],
                        'max_edges' => ['type' => 'integer', 'minimum' => 1, 'maximum' => QueryBounds::MAX_EDGES, 'default' => QueryBounds::MAX_EDGES],
                        'timeout_ms' => ToolCatalog::scaledTimeout(),
                        'include_external' => ['type' => 'boolean', 'default' => false, 'description' => 'Include external/unresolved symbols (builtins, vendor targets) in hubs and hotspots.'],
                        'include_tests' => ['type' => 'boolean', 'default' => false, 'description' => 'Include test-role components in hubs and hotspots.'],
                        'candidate_confidence' => ['type' => 'string', 'enum' => ['probable', 'possible'], 'default' => 'possible', 'description' => 'Report only dead-code candidates at this confidence or above; probable leaves out framework-invoked members.'],
                        'candidate_offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0, 'description' => 'Skip this many dead-code candidates, to page past the first page; pagination.next_offset says where the next page starts, also when max_bytes cut this one short.'],
                        'candidate_limit' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000, 'default' => 0, 'description' => 'How many dead-code candidates one page lists; 0 means the value of limit. At most 100, or 1000 with candidates_only. Set it to page through the candidates without paging the hubs and hotspots too.'],
                        'candidates_only' => ['type' => 'boolean', 'default' => false, 'description' => 'Answer with the dead-code candidates alone, each as component, kind, path, line, reachability, confidence and reason_code, plus their tallies: no hubs, hotspots or histogram are computed or sent, and candidate_limit may go to 1000.'],
                        'path_prefix' => ['type' => 'string', 'maxLength' => 1000, 'description' => 'Only list dead-code candidates under this project-relative path; the candidate counts then describe that part.'],
                        'include_annotated' => ['type' => 'boolean', 'default' => false, 'description' => 'Also list the candidates a false_positive or intentional annotation hid, each with its annotation and hidden_by_annotation.'],
                        'include_untyped_receiver' => ['type' => 'boolean', 'default' => false, 'description' => 'Also list the candidates whose only ground for doubt is a call by their name on a receiver the scan could not type (reason_code untyped_receiver), after every other candidate; left out by default and counted in bounds.excluded_untyped_receiver.'],
                        'god_class_offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0, 'description' => 'Skip this many god classes, to page past the first page of limit; bounds.god_classes.next_offset says where the next page starts.'],
                        'include_examples' => ['type' => 'boolean', 'default' => false, 'description' => 'Also judge example code (examples/, example/, samples/, demo/ outside a source root, docs/**/examples/) as dead-code candidates; left out by default and counted in bounds.excluded_example_components.'],
                        'candidate_timeout_ms' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60000, 'default' => 5000, 'description' => 'Time budget for finding dead-code candidates across the whole project, separate from timeout_ms, which bounds the hub walk. When it runs out, bounds.candidate_truncation_reasons holds time_limit.'],
                    ],
                    'required' => ['project_id'],
                    'additionalProperties' => false,
                ],
                'annotations' => self::ANNOTATIONS,
            ],
        ];
    }
}
