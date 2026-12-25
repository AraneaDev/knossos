<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Result;

use Knossos\Cli\CliCommandContext;
use Knossos\Cli\CliInputLoader;
use Knossos\Cli\CliOptionParser;
use Knossos\Cli\Command\QueryCommand;
use Knossos\Mcp\McpDispatcher;
use Knossos\Mcp\McpServerAssembly;
use Knossos\Roots\AllowedRoots;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;

final class SurfaceParityTest extends KnossosTestCase
{
    private function context(): CliCommandContext
    {
        return new CliCommandContext(new CliOptionParser(), new CliInputLoader(), new RuntimeFactory(self::repositoryRoot()), ':memory:');
    }

    /**
     * @param list<string> $args
     * @param array<string, list<string>> $options
     * @return array<string, mixed>
     */
    private function cli(CliCommandContext $context, string $command, array $args, array $options = [], int $status = 0): array
    {
        ob_start();
        try {
            $exit = (new QueryCommand())->run($command, $args, ['json' => ['']] + $options, $context);
            $result = json_decode((string) ob_get_contents(), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            ob_end_clean();
        }
        assertSame($status, $exit);
        return $result;
    }

    public function testFlowFilterAndResponseProfileReachBothClients(): void
    {
        $context = $this->context();
        [$pdo, $repository, $ids] = $this->storeFixture(pdo: $context->database());
        $project = $ids['project'];
        $repository->completeScan($project, $ids['scan']);
        $cli = $this->cli($context, 'explain-flow', [$project, $ids['checkout'], $ids['invoice']], [
            'profile' => ['prod'], 'response-profile' => ['detailed'], 'max-bytes' => ['100000'],
        ]);
        $server = new McpServerAssembly($pdo, self::repositoryRoot(), ':memory:', new AllowedRoots([]));
        $mcp = $server->tools->call('explain_flow', [
            'project_id' => $project, 'from' => $ids['checkout'], 'to' => $ids['invoice'],
            'profile' => 'prod', 'response_profile' => 'detailed', 'max_bytes' => 100000,
        ])->jsonSerialize();
        foreach ([$cli, $mcp] as $answer) {
            self::assertSame('prod', $answer['data']['profile_filter']['requested']);
            self::assertSame('detailed', $answer['meta']['response_profile']);
            self::assertNotEmpty($answer['data']['paths']);
        }
        self::assertSame($cli['data']['paths'], $mcp['data']['paths']);
    }

    public function testSelfBudgetingProducersUseTheEffectiveLimit(): void
    {
        $context = $this->context();
        [$pdo, $repository, $ids] = $this->storeFixture(pdo: $context->database());
        $project = $ids['project'];
        $repository->completeScan($project, $ids['scan']);
        $server = new McpServerAssembly($pdo, self::repositoryRoot(), ':memory:', new AllowedRoots([]));
        foreach (['architecture_context' => ['task_description' => 'refunds'], 'export_agent_brief' => []] as $tool => $arguments) {
            $options = ['response-profile' => ['detailed'], 'max-bytes' => ['100000']];
            if ($tool === 'architecture_context') {
                $options['task'] = ['refunds'];
            }
            $cli = $this->cli($context, str_replace('_', '-', $tool), [$project], $options);
            $mcp = $server->tools->call($tool, $arguments + [
                'project_id' => $project, 'response_profile' => 'detailed', 'max_bytes' => 100000,
            ])->jsonSerialize();
            foreach ([$cli, $mcp] as $result) {
                self::assertSame('detailed', $result['meta']['response_profile']);
                self::assertSame(16000, $result['data']['budget']['max_bytes'] ?? $result['data']['max_bytes']);
            }
        }
    }

    public function testSameSnapshotSameVerdict(): void
    {
        $context = $this->context();
        [$pdo, $repository, $ids] = $this->storeFixture(pdo: $context->database());
        $project = $ids['project'];
        $server = (new McpServerAssembly($pdo, self::repositoryRoot(), ':memory:', new AllowedRoots([])))->dispatcher();
        $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => McpDispatcher::PROTOCOL_VERSION]]);
        $server->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        $repository->completeScan($project, $ids['scan']);
        foreach (['unverified', 'stale'] as $state) {
            if ($state === 'stale') {
                $repository->createScan(StableId::scan($project, 'newer'), $project, 'full', hash('sha256', 'scanner'));
            }
            $cli = $this->cli($context, 'architecture-summary', [$project]);
            $call = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'architecture_summary', 'arguments' => ['project_id' => $project, 'refresh_if_stale' => false]]])['result'];
            $resource = $server->handle(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'resources/read', 'params' => ['uri' => "knossos://$project/summary"]])['result'];
            $text = json_decode($call['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
            $structured = json_decode(json_encode($call['structuredContent'], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            assertSame($structured, $text);
            foreach ([$cli, $text, json_decode($resource['contents'][0]['text'], true, flags: JSON_THROW_ON_ERROR)] as $result) {
                assertSame(2, $result['schema_version'] ?? null);
                assertSame($ids['scan'], $result['snapshot_id']);
                assertSame(['state' => 'complete', 'reasons' => []], $result['answer']);
                assertSame($state, $result['freshness']['state']);
                self::assertStringStartsWith('Snapshot only', $result['summary']);
                assertSame([], array_intersect(['truncated', 'staleness', 'next_steps'], array_keys($result)));
            }
        }
    }

    public function testMissingGraphRequiresAScan(): void
    {
        $context = $this->context();
        [$pdo, , $ids] = $this->storeFixture(pdo: $context->database());
        $result = $this->cli($context, 'architecture-summary', [$ids['project']], status: 2);
        assertSame(['state' => 'inconclusive', 'reasons' => ['missing_graph']], $result['answer']);
        assertSame('not_applicable', $result['freshness']['state']);
        assertContains('scan', $result['summary']);
        $server = new McpServerAssembly($pdo, self::repositoryRoot(), ':memory:', new AllowedRoots([]));
        $call = $server->tools->call('architecture_summary', ['project_id' => $ids['project'], 'refresh_if_stale' => false]);
        $resource = $server->resources()->read('knossos://' . $ids['project'] . '/summary');
        assertSame($result['answer'], $call->jsonSerialize()['answer']);
        assertSame($result['answer'], json_decode($resource['contents'][0]['text'], true, flags: JSON_THROW_ON_ERROR)['answer']);
    }

    public function testSarifIncludesPolicyViolationsBeyondThePolicyDisplayPage(): void
    {
        $context = $this->context();
        [$pdo, $repository, $ids] = $this->storeFixture(pdo: $context->database());
        $project = $ids['project'];
        $repository->completeScan($project, $ids['scan']);
        $repository->archiveActiveSnapshot($project, hash('sha256', '{}'), 2);
        $scan = StableId::scan($project, 'second');
        $repository->createScan($scan, $project, 'full', hash('sha256', 'scanner'));
        foreach (['checkout', 'invoice'] as $name) {
            $boundary = StableId::boundary($project, $name, 'explicit');
            $repository->saveBoundary($boundary, $project, $name, ['path_prefix' => $name], 'explicit', $scan);
            $repository->saveBoundaryMembership($boundary, $project, $ids[$name], $scan);
        }
        foreach (range(1, 120) as $line) {
            $edge = StableId::edge($project, 'calls', $ids['checkout'], $ids['invoice'], "more:$line");
            $repository->saveEdge($edge, $project, 'calls', $ids['checkout'], $ids['invoice'], $ids['file'], $line, $line, 'ast', 'certain', [], 'php:file:src/Checkout.php', $scan);
        }
        $repository->completeScan($project, $scan);
        $tools = (new McpServerAssembly($pdo, self::repositoryRoot(), ':memory:', new AllowedRoots([])))->tools;
        $result = $tools->call('quality_gate', [
            'project_id' => $project, 'baseline_snapshot' => $ids['scan'], 'budgets' => ['boundary_violations' => 100],
            'policies' => [['id' => 'deny', 'from_boundary' => 'checkout', 'deny_targets' => ['invoice']]],
            'refresh_if_stale' => false, 'sarif' => true, 'response_profile' => 'full', 'max_bytes' => 100_000,
        ])->jsonSerialize();
        assertSame(false, $result['data']['passed']);
        self::assertGreaterThan(100, $result['data']['metrics']['boundary_violations']);
        self::assertCount($result['data']['metrics']['boundary_violations'], $result['data']['sarif']['runs'][0]['results']);
    }

    public function testFailingGateExportsAllFindingsAndMcpOmitsWholeArtifact(): void
    {
        $context = $this->context();
        [$pdo, $repository, $ids] = $this->storeFixture(pdo: $context->database());
        $project = $ids['project'];
        $repository->completeScan($project, $ids['scan']);
        $repository->archiveActiveSnapshot($project, hash('sha256', '{}'), 2);
        $scan = StableId::scan($project, 'second');
        $repository->createScan($scan, $project, 'full', hash('sha256', 'scanner'));
        foreach (range(1, 230) as $index) {
            $repository->saveDiagnostic("problem$index", $project, $scan, null, 'error', 'BROKEN', str_repeat('error', 50), null, null, 'test');
        }
        $repository->completeScan($project, $scan);
        $file = self::scratchPath('budgets');
        file_put_contents($file, '{"error_diagnostics":0}');
        $result = $this->cli($context, 'quality-gate', [$project, $ids['scan']], ['budgets' => [$file], 'sarif' => [''], 'response-profile' => ['minimal'], 'max-bytes' => ['2000']], 1);
        foreach (['github', 'gitlab'] as $ci) {
            assertContains("jq '.data.sarif' artifacts/quality-gate.json > artifacts/knossos.sarif", (string) file_get_contents(self::repositoryRoot() . "/docs/examples/$ci-architecture.yml"));
            $sarif = $result['data']['sarif'];
            self::assertGreaterThan(30000, strlen(json_encode($sarif, JSON_THROW_ON_ERROR)));
            self::assertCount(230, array_filter($sarif['runs'][0]['results'], static fn(array $r): bool => $r['ruleId'] === 'knossos.BROKEN'));
        }
        $server = new McpServerAssembly($pdo, self::repositoryRoot(), ':memory:', new AllowedRoots([]));
        $response = $server->tools->call('quality_gate', [
            'project_id' => $project, 'baseline_snapshot' => $ids['scan'], 'budgets' => ['error_diagnostics' => 0],
            'refresh_if_stale' => false, 'sarif' => true, 'max_bytes' => 4000,
        ])->jsonSerialize();
        self::assertArrayNotHasKey('sarif', $response['data']);
        assertSame(['sarif'], $response['meta']['omitted_artifacts']);
        assertContains('quality-gate', $response['actions'][0]['command']);
        assertSame(false, $response['data']['passed']);
        self::assertLessThanOrEqual(4000, $response['meta']['result_bytes']);
    }
}
