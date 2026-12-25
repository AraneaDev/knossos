<?php

declare(strict_types=1);

namespace Knossos\Mcp;

/**
 * MCP prompts: canned instructions that drive the existing tools through the
 * workflows agents otherwise re-derive each session. Pure data, no state.
 */
final readonly class PromptService
{
    /** Project selection and recovery shared with server discovery. */
    public const PROJECT = 'First call list_projects with path set to the absolute active worktree directory' . self::RECOVERY;
    private const RECOVERY = ' under an allowed root. Ask if ambiguous. Confirm any ancestor match. Read knossos://{project_id}/brief or use knossos session-brief <path> locally. For missing or stale graphs, use scan_project only with permission on that worktree.';

    /** Route checks to the owning type even when the edited symbol is a method. */
    public const CHECKS = 'Before changing a signature, use find_component to locate the owning type and pass its canonical name as symbol to verify_test_doubles. After editing, refresh the graph with permission and run audit_tests. Use test_impact with the changed files to recommend tests. Run tests only within authorized verification scope.';

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return [
            [
                'name' => 'orient',
                'title' => 'Orient in a scanned project',
                'description' => 'Identify the active worktree and survey its architecture before coding.',
                'arguments' => [
                    ['name' => 'path', 'description' => 'Absolute project path under an allowed root. Defaults to the active worktree.', 'required' => false],
                ],
            ],
            [
                'name' => 'review_diff',
                'title' => 'Review a change set architecturally',
                'description' => 'Map changed files to impacted components, boundary violations, and budget breaches.',
                'arguments' => [
                    ['name' => 'base_ref', 'description' => 'Git ref to diff against; omit to review uncommitted working-tree changes.', 'required' => false],
                ],
            ],
        ];
    }

    /**
     * One prompt's messages, or null when the name is unknown.
     *
     * @param array<string, string> $arguments
     * @return array<string, mixed>|null
     */
    public function get(string $name, array $arguments): ?array
    {
        return match ($name) {
            'orient' => [
                'description' => 'Architecture orientation workflow',
                'messages' => [self::user(self::orientText($arguments['path'] ?? null))],
            ],
            'review_diff' => [
                'description' => 'Architectural change review workflow',
                'messages' => [self::user(self::reviewDiffText($arguments['base_ref'] ?? null))],
            ],
            default => null,
        };
    }

    /**
     * Wrap text as a user message, the only role these prompts use.
     *
     * @return array<string, mixed>
     */
    private static function user(string $text): array
    {
        return ['role' => 'user', 'content' => ['type' => 'text', 'text' => $text]];
    }
    /** The orientation workflow: scan, survey, then report with cited evidence. */

    private static function orientText(?string $path): string
    {
        $scanLine = $path === null
            ? self::PROJECT
            : 'First call list_projects with path ' . json_encode($path, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . self::RECOVERY;
        $checks = self::CHECKS;
        return <<<TEXT
            Orient yourself in this codebase using the Knossos architecture graph instead of reading the source tree.

            1. {$scanLine}
            2. Call architecture_summary for the component/relationship/language overview.
            3. Call list_boundaries to learn how the codebase is partitioned.
            4. Call architecture_health (defaults exclude test helpers and external symbols) for the key hubs and risk spots.

            Before edits, check list_usages and impact_analysis. {$checks}

            Then report: the major modules and boundaries, the main entry points, the most depended-on components, and anything architecture_health flags. Cite the evidence paths the tools return.
            TEXT;
    }
    /** Review the selected changes and check test fidelity for signature edits. */

    private static function reviewDiffText(?string $baseRef): string
    {
        $target = $baseRef === null
            ? 'the uncommitted working tree (omit base_ref)'
            : sprintf('the changes since "%s" (pass base_ref: "%s")', $baseRef, $baseRef);
        $project = self::PROJECT;
        $checks = self::CHECKS;
        return <<<TEXT
            Review the architectural blast radius of {$target} using the Knossos graph.

            1. {$project}
            2. Call review_diff: one call returns the impacted components, boundary-policy violations touching the change, the quality-gate delta, and any dependency cycles the change participates in. Policies and budgets default to the project's knossos.json.
            3. {$checks}

            Then report: what the change can break (with the evidence edges), any policy violations, and any budget regressions. Impact is a conservative static blast radius. Say so when reporting.
            TEXT;
    }
}
