<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Result;

use InvalidArgumentException;
use Knossos\Cli\CliHelpRenderer;
use Knossos\Cli\Command\CliCommandSet;
use Knossos\Cli\Command\QueryCommand;
use Knossos\Mcp\ResourceService;
use Knossos\Mcp\ToolCatalog;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\GraphSearchService;
use Knossos\Query\PaneCommands;
use Knossos\Result\OperationKinds;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

#[Group('quality')]
final class OperationKindsTest extends KnossosTestCase
{
    // Surface, producer, reader, exercising PHPUnit fixture, contract, names.
    private const MATRIX = [
        ['cli', 'QueryCommand', 'CLI JSON and text', 'Query/FileHistory', 'analytical', 'file-history'],
        ['tool', 'ToolService', 'MCP client', 'Query/FileHistory', 'analytical', 'file_history'],
        ['cli', 'QueryCommand', 'CLI JSON and text', 'Mcp/Continuation', 'analytical', 'continue-result'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/Continuation', 'analytical', 'continue_result'],
        ['cli', 'MetaCommand', 'terminal', 'Cli/Commands', 'administration', 'help --help -h version --version'],
        ['cli', 'MetaCommand', 'terminal', 'Cli/CommandRouter', 'administration', 'usage'],
        ['cli', 'ScanCommand', 'terminal', 'Cli/ScanCommand', 'lifecycle', 'scan'],
        ['cli', 'WatchCommand', 'terminal', 'Cli/WatchCommand', 'lifecycle', 'watch'],
        ['cli', 'BundleCommand', 'bundle client', 'Cli/Commands', 'artifact', 'export-bundle import-bundle'],
        ['cli', 'QueryCommand', 'CLI JSON and text', 'Cli/QueryCommandContract', 'analytical',
            'list-projects list-snapshots snapshot-diff quality-gate architecture-trends find-component inspect-component list-usages architecture-summary file-metrics explain-flow impact-analysis dependency-cycles architecture-health check-architecture suggest-location change-impact changed-files-impact test-impact review-diff architecture-context list-boundaries search-architecture list-annotations'],
        ['cli', 'QueryCommand', 'CLI JSON and text', 'Result/OperationKinds', 'analytical', 'untested-code'],
        ['cli', 'QueryCommand', 'CLI JSON and text', 'Cli/CreationBriefCommand', 'analytical', 'creation-brief'],
        ['cli', 'QueryCommand', 'CLI JSON and text', 'Cli/TestFidelityCommandContract', 'analytical', 'audit-tests list-test-rules verify-test-doubles check-fixtures synthesize-mock'],
        ['cli', 'QueryCommand', 'formatted export', 'Cli/QueryCommandContract', 'projection', 'export-diagram export-agent-brief'],
        ['cli', 'QueryCommand', 'CLI JSON and text', 'Cli/QueryCommandContract', 'administration', 'annotate-component'],
        ['cli', 'ProjectListCommand', 'CLI JSON and text', 'Cli/ProjectListCommand', 'analytical', 'dead-code diagnostics policies'],
        ['cli', 'SessionCommand', 'session hook', 'Cli/SessionCommand', 'projection', 'session-brief'],
        ['cli', 'SessionDiffCommand', 'session hook', 'Query/SessionDiffService', 'projection', 'session-diff'],
        ['cli', 'SessionDiffCommand', 'session hook', 'Query/SessionDiffService', 'lifecycle', 'session-head'],
        ['cli', 'ActiveScanCommand', 'scan hook', 'Cli/ActiveScanCommand', 'lifecycle', 'active-scan'],
        ['cli', 'RootsCommand', 'launcher', 'Cli/RootsCommand', 'administration', 'allow-root'],
        ['cli', 'ClaimCommand', 'launcher', 'Cli/ClaimCommand', 'administration', 'claim'],
        ['cli', 'RecordScanFailureCommand', 'scan hook', 'Cli/RecordScanFailureCommand', 'lifecycle', 'record-scan-failure'],
        ['cli', 'HistoryCommand', 'launcher', 'Git/HistoryLifecycle', 'lifecycle', 'history-refresh'],
        ['cli', 'WarmMetricsCommand', 'launcher', 'Cli/WarmMetricsCommand', 'lifecycle', 'warm-metrics'],
        ['cli', 'AutostartCommand', 'launcher', 'Cli/AutostartCommand', 'administration', 'autostart'],
        ['cli', 'SelfUpdateCommand', 'launcher', 'Cli/SelfUpdateCommand', 'administration', 'self-update'],
        ['cli', 'EnricherCommand', 'launcher', 'Cli/EnricherCommand', 'administration', 'enricher'],
        ['cli', 'ConfigCommand', 'pane', 'Cli/ConfigCommand', 'administration', 'config'],
        ['cli', 'ClientRepairCommand', 'terminal', 'Install/ClientRepair', 'administration', 'repair-client'],
        ['cli', 'PluginCommand', 'launcher', 'Cli/PluginCommand', 'administration', 'install-agent-plugin'],
        ['cli', 'MaintenanceCommand', 'terminal', 'Cli/Commands', 'administration', 'doctor remove-project cleanup-stale-scans maintain-database'],
        ['cli', 'MaintenanceCommand', 'terminal', 'Cli/MoveProjectCommand', 'administration', 'move-project'],
        ['cli', 'MaintenanceCommand', 'notes client', 'Cli/NotesTransferCommand', 'administration', 'export-notes import-notes'],
        ['cli', 'ServeCommand', 'MCP client', 'Cli/Commands', 'lifecycle', 'serve'],
        ['cli', 'WebCommand', 'browser', 'Cli/WebCommand', 'lifecycle', 'web'],
        ['cli', 'TuiCommand', 'terminal', 'Cli/TuiCommand', 'lifecycle', 'tui'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/ServerEnvironmentTools', 'administration', 'server_info diagnose_runtime'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/Mcp', 'lifecycle', 'scan_project'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/Mcp', 'analytical',
            'list_projects list_snapshots snapshot_diff quality_gate find_component inspect_component architecture_summary list_diagnostics list_annotations explain_flow impact_analysis dependency_cycles architecture_health check_architecture suggest_location change_impact changed_files_impact architecture_context list_boundaries search_architecture'],
        ['tool', 'ToolService', 'MCP client', 'Query/Query', 'analytical', 'architecture_trends'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/MaxChars', 'analytical', 'list_usages'],
        ['tool', 'ToolService', 'MCP client', 'Result/OperationKinds', 'analytical', 'file_metrics untested_code'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/GraphSizedBudget', 'analytical', 'test_impact'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/ToolBindings', 'analytical', 'review_diff'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/CreationBriefTool', 'analytical', 'creation_brief'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/AuditTestsTool', 'analytical', 'audit_tests list_test_rules'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/VerifyTestDoublesTool', 'analytical', 'verify_test_doubles'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/CheckFixturesTool', 'analytical', 'check_fixtures'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/SynthesizeMockTool', 'analytical', 'synthesize_mock'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/FileContextTool', 'analytical', 'file_context'],
        ['tool', 'ToolService', 'MCP client', 'Query/AgentBrief', 'projection', 'export_agent_brief'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/Mcp', 'projection', 'export_diagram'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/Mcp', 'administration', 'annotate_component remove_project cleanup_stale_scans maintain_database'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/MoveProjectTool', 'administration', 'move_project'],
        ['tool', 'ToolService', 'MCP client', 'Mcp/NotesTransferTool', 'administration', 'export_notes import_notes'],
        ['resource', 'ResourceService', 'MCP JSON reader', 'Mcp/ResourcesPrompts', 'analytical', 'summary boundaries'],
        ['resource', 'ResourceService', 'Markdown reader', 'Mcp/ResourcesPrompts', 'projection', 'brief'],
        ['pane', 'PaneCommands', 'hooks/lib/envelopes.ts', 'Query/PaneCommands', 'projection',
            'turn-brief pane-page dashboard dashboard-stored component-detail file-detail file-context churn blast-radius path-between notes'],
        ['pane', 'PaneCommands', 'hooks/lib/envelopes.ts', 'Cli/BriefCommand', 'projection', 'session-changes boundary-couplings graph-search branch-diff'],
        ['pane', 'PaneCommands', 'hooks/lib/verdict.ts', 'Query/Verdict/SessionVerdictService', 'projection', 'session-verdict'],
        ['pane', 'PaneCommands', 'hooks/lib/envelopes.ts', 'Cli/BriefCommand', 'lifecycle', 'rescan'],
        ['pane', 'PaneCommands', 'hooks/lib/envelopes.ts', 'Query/PaneCommands', 'administration', 'annotate note-adopt note-move note-check note-confirm'],
        ['pane', 'PaneCommands', 'hooks/lib/envelopes.ts', 'Query/PaneNotesTransfer', 'administration', 'notes-export notes-import'],
    ];

    public function testEveryRegisteredOperationHasExactlyOneOwner(): void
    {
        $expected = [];
        foreach (self::MATRIX as [$surface, $producer, $reader, $fixture, $kind, $names]) {
            $source = (string) file_get_contents(dirname(__DIR__) . '/' . $fixture . 'Test.php');
            if ($fixture === 'Result/OperationKinds') {
                // Exclude the matrix itself when checking this class's binding fixture.
                $source = explode("\n    public function testUntestedCodeBindings()", $source, 2)[1];
            }
            self::assertNotSame('', $reader);
            foreach (explode(' ', $names) as $name) {
                $literal = $surface === 'resource' ? "/$name\"" : "'$name'";
                self::assertTrue(str_contains($source, $literal), "$fixture must exercise $surface/$name");
                self::assertArrayNotHasKey($name, $expected[$surface] ?? []);
                $expected[$surface][$name] = [$producer, $kind];
                if ($surface === 'pane') {
                    self::assertArrayNotHasKey($name, $expected['cli']);
                    $expected['cli'][$name] = ['BriefCommand', $kind];
                }
            }
        }

        $registered = $this->registered();
        $classified = (new ReflectionClass(OperationKinds::class))->getConstant('SURFACES');
        self::assertEqualsCanonicalizing(array_keys($registered), array_keys($classified));
        foreach ($expected as $surface => $entries) {
            // Flatten without deduplicating so a second classification fails.
            $names = array_merge(...array_values($classified[$surface]));
            self::assertEqualsCanonicalizing(array_keys($entries), $names, $surface);
            self::assertEqualsCanonicalizing(array_keys($entries), array_keys($registered[$surface]), $surface);
            foreach ($entries as $name => [$producer, $kind]) {
                self::assertSame([$producer], $registered[$surface][$name], "$surface/$name");
                self::assertSame($kind, OperationKinds::for($surface, $name), "$surface/$name");
            }
        }
    }

    public function testNewToolRequiresAnExplicitOwner(): void
    {
        $tools = [...ToolCatalog::definitions(), ['name' => 'fake_tool']];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('tool/fake_tool');
        foreach ($tools as $tool) {
            OperationKinds::for('tool', $tool['name']);
        }
    }

    /** @return array<string, array<string, list<string>>> */
    private function registered(): array
    {
        $registered = [];
        foreach (ToolCatalog::definitions() as $tool) {
            $registered['tool'][$tool['name']][] = 'ToolService';
        }
        foreach (PaneCommands::commands() as $name) {
            $registered['pane'][$name][] = 'PaneCommands';
        }
        [$pdo, , $root] = $this->seedProjectWithFiles(['Example.php']);
        try {
            $resources = new ResourceService(ArchitectureQueryService::forDatabase($pdo));
            foreach ($resources->list()['resources'] as $resource) {
                $registered['resource'][basename($resource['uri'])][] = 'ResourceService';
            }
        } finally {
            $this->removeTempTree($root);
        }

        // CliCommand exposes only supports(). Check every literal in each
        // registered handler (including private lists) and every pane alias.
        foreach (CliCommandSet::all(new CliHelpRenderer(), 'test') as $command) {
            $class = new ReflectionClass($command);
            $source = (string) file_get_contents((string) $class->getFileName());
            preg_match_all('/[\'"]([-a-zA-Z0-9_:]+)[\'"]/', $source, $matches);
            $names = array_filter(array_unique([...$matches[1], ...PaneCommands::commands()]), $command->supports(...));
            self::assertNotEmpty($names, $class->getName());
            foreach ($names as $name) {
                $registered['cli'][$name][] = $class->getShortName();
            }
        }

        return $registered;
    }

    public function testUnknownSurfaceCannotBorrowARegisteredName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('notification/scan_project');
        OperationKinds::for('notification', 'scan_project');
    }

    public function testToolNamesCannotLeakAcrossSurfaces(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cli/quality_gate');
        OperationKinds::for('cli', 'quality_gate');
    }

    // Producer + legacy key + cause. Multiple causes on the same field
    // require separate fixtures at cutover, e.g. a result cut vs a timeout.
    private const MIGRATION = [
        'traversal' => [
            'status' => 'QualityGateQueryService ReviewDiffService ReviewSection ProjectFindings TurnTestFindings TestFindingsDiff FileContextQueryService BranchDiffService TurnBriefService',
            'truncated' => 'ResultEnvelope ProjectListCommand ProcessGitWorkingTreeProvider BlastRadiusService BoundaryCouplingsService BoundaryMatrix ChangeImpactQueryService ChurnService DashboardService DeadCodeCandidates DependencyCycleQuery WalkDriftOracle FileTestReach FileViolationQuery GraphSearchService PathBetweenService ProjectFindings QualityGateQueryService ReviewDiffService SessionChangesService FixtureCheckService TurnBriefService ScanLedger ScanLedgerSpan FixtureFiles',
            'cycle_scan_truncated candidates_truncated' => 'ArchitectureHealthQuery',
            'dead_code_truncated hubs_truncated trend_truncated' => 'DashboardService',
            'within_type_truncated' => 'DashboardService DependencyCycleQuery',
            'tests_truncated' => 'SessionChangesService TurnBriefService',
            'files_truncated' => 'SessionChangesService',
            'added_files_truncated' => 'StalenessProbe',
        ],
        'pagination' => [
            'truncated' => 'ResultEnvelope NotesService GraphSearchService',
            'available_truncated' => 'QualityGateQueryService',
        ],
        'presentation' => [
            'status' => 'ArchitectureContextService BudgetedResult SourceExcerptReader',
            'truncated' => 'ResultEnvelope ProjectListCommand BoundaryLabels BranchDiffService ChurnService ComponentDetailService DashboardService DeadCodeMarks DependencyCycleQuery FileDetailService FileTestReach QualityGateQueryService ReviewDiffService SessionDiffService TestFindingsDiff TurnTestFindings',
            'declared_truncated inferred_truncated' => 'BoundaryLabels ProjectFindings',
            'boundaries_truncated' => 'BoundaryMatrix DashboardService',
            'files_truncated' => 'ComponentQueryService PolicyScope ProjectFindings SessionChangesService',
            'drifted_truncated' => 'DashboardFreshness DashboardService',
            'fan_in_truncated nodes_truncated' => 'DashboardService',
            'kinds_truncated languages_truncated' => 'ProjectFindings',
            'scans_truncated' => 'SessionChangesService',
            'tests_truncated' => 'SessionChangesService TurnBriefService',
            'changes_truncated' => 'SnapshotDiffQuery',
            'by_production_file_truncated list_truncated' => 'DashboardTestFindings',
            'log_truncated' => 'DatabaseMaintenanceService',
        ],
        'command state' => [
            'status' => 'GraphBundleService PortableGraphImporter ActiveScanCommand AutostartCommand BriefCommand ClaimCommand ClientDiagnostics ClientRepair ConfigCommand ConfigurationEditor SelfUpdateCommand SessionDiffCommand SessionVerdictService HistoryCommand WarmMetricsCommand WatchCommand SelfUpdater HttpEndpoint BlastRadiusService BoundaryCouplingsService BranchDiffService ChurnService ComponentDetailService DashboardService FileContextService FileDetailService GraphSearchService NotesService PaneCommands PanePages PaneProject PathBetweenService ProjectCatalogQueryService PageRows RescanService SessionChangesService SessionDiffService SnapshotResolver TurnBriefService DoctorService ScanTarget SqliteScanLifecycle SqliteSnapshotArchive SharedWatch',
            'component_status' => 'GraphSearchService NotesService',
        ],
    ];

    public function testUntestedCodeBindings(): void
    {
        [$tools, $project, $root] = $this->buildToolServiceWithScan('turn-brief');
        try {
            self::assertSame('path_prefix', QueryCommand::optionArguments('untested-code')['path']);
            foreach (['untested_code', 'file_metrics'] as $tool) {
                self::assertSame($project, $tools->call($tool, ['project_id' => $project])->projectId);
            }
        } finally {
            $this->removeTempTree($root);
        }
    }

    public function testClientStatusesDescribeAdministrationOfTheSameMissingLauncher(): void
    {
        $home = self::scratchDirectory();
        $settings = $home . '/.claude.json';
        $original = json_encode(['mcpServers' => ['knossos' => [
            'command' => "$home/missing/tools/mcp-serve",
            'env' => ['KNOSSOS_DATA_DIR' => $home, 'KNOSSOS_ROOTS_FILE' => "$home/roots.json"],
        ]]], JSON_THROW_ON_ERROR);
        file_put_contents($settings, $original);
        $cli = ['env', '-i', "HOME=$home", "KNOSSOS_DATA_DIR=$home", 'PATH=' . getenv('PATH'), PHP_BINARY, self::repositoryRoot() . '/bin/knossos'];
        [$exit, $stdout] = $this->runFixtureCommandOutput([...$cli, 'doctor', '--clients', '--json']);
        self::assertSame(1, $exit);
        $diagnosis = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR)['clients']['claude'];
        self::assertSame('missing', $diagnosis['launcher']);
        self::assertSame('error', $diagnosis['status']);
        [$exit, $stdout] = $this->runFixtureCommandOutput([...$cli, 'repair-client', 'claude', '--json']);
        self::assertSame(0, $exit);
        self::assertSame('preview', json_decode($stdout, true, flags: JSON_THROW_ON_ERROR)['status']);
        self::assertSame($original, file_get_contents($settings));
        foreach (['ClientDiagnostics.status', 'ClientRepair.status'] as $field) {
            self::assertSame(['command state'], self::migrationFixtures()[$field] ?? []);
        }
    }

    public function testGraphSearchCandidateBoundAndDisplaySliceHaveDifferentMeanings(): void
    {
        // Scattered letters bypass core pagination. Both fuzzy searches show
        // 20 files, but only qz exceeds the 400-row candidate read.
        $paths = [];
        foreach (range(1, 400) as $index) {
            $paths[] = "QuietZone$index.php";
        }
        $paths[] = 'QuietZipperExtra.php';
        [$pdo, , $root] = $this->seedProjectWithFiles($paths);
        try {
            $search = new GraphSearchService($pdo);
            $bounded = $search->search($root, 'qz');
            $sliced = $search->search($root, 'qzo');
            $paged = $search->search($root, 'QuietZone');
            self::assertTrue($paged['truncated'], 'pagination');
            self::assertCount(GraphSearchService::LIMIT, $sliced['results']);
            self::assertSame($sliced['results'], $bounded['results']);
            self::assertFalse($sliced['truncated'], 'presentation');
            self::assertTrue($bounded['truncated'], 'traversal');
            self::assertSame(['traversal', 'pagination'], self::migrationFixtures()['GraphSearchService.truncated']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** @return array<string, list<string>> */
    private static function migrationFixtures(): array
    {
        $fixtures = [];
        foreach (self::MIGRATION as $meaning => $groups) {
            foreach ($groups as $fields => $writers) {
                foreach (explode(' ', $fields) as $field) {
                    foreach (explode(' ', $writers) as $writer) {
                        $fixtures["$writer.$field"][] = $meaning;
                    }
                }
            }
        }

        return $fixtures;
    }

    public function testEveryLegacyFieldWriterHasMigrationFixtures(): void
    {
        $fixtures = self::migrationFixtures();
        // Permit retiring legacy writers without retiring their migration cases.
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::repositoryRoot() . '/src'));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all("/'((?:\\w+_)?(?:truncated|status))'(?:\\s*=>|\\]\\s*=(?!=))/", $source, $matches);
            foreach (array_unique($matches[1]) as $field) {
                self::assertArrayHasKey($file->getBasename('.php') . '.' . $field, $fixtures);
            }
        }
    }
}
