<?php

declare(strict_types=1);

namespace Knossos\Result;

use InvalidArgumentException;

/** The primary response contract of each public operation, before formatting. */
final class OperationKinds
{
    private const PANE = [
        'projection' => [
            'turn-brief', 'pane-page', 'dashboard', 'dashboard-stored', 'component-detail', 'file-detail', 'file-context',
            'session-changes', 'session-verdict', 'boundary-couplings', 'graph-search', 'branch-diff', 'churn', 'blast-radius',
            'path-between', 'notes',
        ],
        'administration' => ['annotate', 'note-adopt', 'note-move', 'note-check', 'note-confirm', 'notes-export', 'notes-import'],
        'lifecycle' => ['rescan'],
    ];

    private const SURFACES = [
        'resource' => [
            'analytical' => ['summary', 'boundaries'],
            'projection' => ['brief'],
        ],
        'pane' => self::PANE,
        'cli' => [
            'analytical' => [
                'continue-result', 'list-projects', 'list-snapshots', 'snapshot-diff', 'quality-gate', 'architecture-trends',
                'find-component', 'inspect-component', 'list-usages', 'architecture-summary', 'file-metrics',
                'untested-code', 'explain-flow', 'impact-analysis', 'dependency-cycles', 'architecture-health',
                'check-architecture', 'suggest-location', 'file-history', 'change-impact', 'changed-files-impact', 'test-impact',
                'review-diff', 'architecture-context', 'list-boundaries', 'search-architecture', 'list-annotations',
                'creation-brief', 'audit-tests', 'list-test-rules', 'verify-test-doubles', 'check-fixtures',
                'synthesize-mock', 'dead-code', 'diagnostics', 'policies',
            ],
            'projection' => [...self::PANE['projection'], 'export-diagram', 'export-agent-brief', 'session-brief', 'session-diff'],
            'lifecycle' => [
                ...self::PANE['lifecycle'], 'scan', 'watch', 'session-head', 'active-scan', 'record-scan-failure',
                'warm-metrics', 'history-refresh', 'serve', 'web', 'tui',
            ],
            'administration' => [
                ...self::PANE['administration'], 'help', '--help', '-h', 'usage', 'version', '--version',
                'annotate-component', 'allow-root', 'claim', 'autostart', 'self-update', 'enricher', 'config',
                'install-agent-plugin', 'doctor', 'repair-client', 'remove-project', 'move-project', 'export-notes', 'import-notes',
                'cleanup-stale-scans', 'maintain-database',
            ],
            'artifact' => ['export-bundle', 'import-bundle'],
        ],
        'tool' => [
            'analytical' => [
                'continue_result', 'list_projects', 'list_snapshots', 'snapshot_diff', 'quality_gate', 'architecture_trends',
                'find_component', 'inspect_component', 'list_usages', 'architecture_summary', 'file_metrics',
                'untested_code', 'creation_brief', 'audit_tests', 'list_test_rules', 'verify_test_doubles',
                'check_fixtures', 'synthesize_mock', 'file_context', 'list_diagnostics', 'list_annotations',
                'explain_flow', 'impact_analysis', 'dependency_cycles', 'architecture_health', 'check_architecture',
                'suggest_location', 'file_history', 'change_impact', 'changed_files_impact', 'test_impact', 'review_diff',
                'architecture_context', 'list_boundaries', 'search_architecture',
            ],
            'projection' => ['export_agent_brief', 'export_diagram'],
            'lifecycle' => ['scan_project'],
            'administration' => [
                'server_info', 'diagnose_runtime', 'annotate_component', 'remove_project', 'move_project',
                'export_notes', 'import_notes', 'cleanup_stale_scans', 'maintain_database',
            ],
        ],
    ];

    /** Resolve an exact registered name. Resource names are the final URI segment. */
    public static function for(string $surface, string $operation): string
    {
        foreach (self::SURFACES[$surface] ?? [] as $kind => $names) {
            if (in_array($operation, $names, true)) {
                return $kind;
            }
        }

        throw new InvalidArgumentException("Unmapped operation $surface/$operation");
    }
}
