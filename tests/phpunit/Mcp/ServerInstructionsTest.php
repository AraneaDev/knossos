<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Mcp;

use Knossos\Maintenance\DatabaseMaintenanceService;
use Knossos\Mcp\McpDispatcher;
use Knossos\Mcp\NextStepPlanner;
use Knossos\Mcp\PromptService;
use Knossos\Mcp\ResultEnricher;
use Knossos\Mcp\ToolService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\SessionBriefRenderer;
use Knossos\Query\StalenessProbe;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The server instructions are the one text about Knossos a subagent sees, so
 * they name the task that calls for each tool. A tool renamed later must not
 * leave them pointing at a name the server no longer lists.
 */
final class ServerInstructionsTest extends KnossosTestCase
{
    /** The tools the instructions route tasks to. */
    private const ROUTED_TOOLS = [
        'list_usages', 'impact_analysis', 'creation_brief', 'suggest_location', 'explain_flow',
        'verify_test_doubles', 'audit_tests', 'find_component', 'review_diff', 'changed_files_impact', 'test_impact', 'scan_project', 'list_projects',
    ];

    /** Discovery and both workflows teach agents to check the owner before changing a signature. */
    #[Group('mcp')]
    public function testSignatureChangeChecksAreDiscoverable(): void
    {
        $tools = $this->tools();
        $discover = (new McpDispatcher($tools))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'server/discover']);
        $instructions = $discover['result']['instructions'];
        $prompts = new PromptService();
        foreach ([
            $instructions,
            $prompts->get('orient', [])['messages'][0]['content']['text'],
            $prompts->get('review_diff', [])['messages'][0]['content']['text'],
        ] as $text) {
            self::assertMatchesRegularExpression('/before.*signature.*find_component.*owning type.*verify_test_doubles.*after.*audit_tests/i', $text);
            foreach (['list_projects', 'scan_project', 'test_impact'] as $name) {
                self::assertStringContainsString($name, $text);
            }
            self::assertStringContainsString('allowed root', $text);
            self::assertStringContainsString('list_projects with path', $text);
            self::assertStringContainsString('knossos://', $text);
            self::assertStringContainsString('session-brief', $text);
            self::assertStringContainsString('recommend tests', $text);
            self::assertStringNotContainsString('then run the full suite', $text);
            self::assertStringNotContainsString('mcp__', $text);
        }
        foreach (['PHP', 'Python', 'JavaScript', 'TypeScript', 'Rust'] as $language) {
            self::assertStringContainsString($language, $instructions);
        }
        self::assertMatchesRegularExpression('/optional.*Claude Code only.*install-agent-plugin/i', $instructions);
    }

    #[Group('mcp')]
    public function testInstructionsNameOnlyToolsTheServerLists(): void
    {
        $server = new McpDispatcher($this->tools());
        $init = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => McpDispatcher::PROTOCOL_VERSION]]);
        $server->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        $instructions = $init['result']['instructions'];
        $listed = array_column($server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => []])['result']['tools'], 'name');

        foreach (self::ROUTED_TOOLS as $tool) {
            assertSame(true, str_contains($instructions, $tool), "instructions do not name {$tool}");
            assertSame(true, in_array($tool, $listed, true), "instructions name {$tool}, which tools/list does not have");
        }
        assertSame(true, str_contains($instructions, 'subagent'), $instructions);
    }

    /**
     * Every tool-shaped name in the instructions and in the brief's pointer is
     * one the server lists, so a rename cannot leave either sending agents to
     * a tool that is gone, even one ROUTED_TOOLS forgot.
     */
    #[Group('mcp')]
    public function testEveryToolNameInTheSteeringTextIsListed(): void
    {
        $server = new McpDispatcher($this->tools());
        $init = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => McpDispatcher::PROTOCOL_VERSION]]);
        $server->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        $listed = array_column($server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => []])['result']['tools'], 'name');

        foreach (['instructions' => $init['result']['instructions'], 'pointer' => SessionBriefRenderer::POINTER] as $where => $text) {
            self::assertStringContainsString('Use native search alone', $text);
            self::assertMatchesRegularExpression('/declared static.*one definition/s', $text);
            preg_match_all('/(?<![\w])[a-z]+(?:_[a-z]+)+(?![\w])/', $text, $names);
            $names = array_diff($names[0], ['project_id', 'include_roots', 'max_depth']);
            assertSame(true, $names !== [], "no tool names found in the {$where}");
            foreach ($names as $name) {
                assertSame(true, in_array($name, $listed, true), "the {$where} names {$name}, which tools/list does not have");
            }
        }
    }

    /** A client may register the server under any name, so the text never spells out the prefixed tool name. */
    #[Group('mcp')]
    public function testSteeringTextDoesNotAssumeTheServerName(): void
    {
        $init = (new McpDispatcher($this->tools()))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => McpDispatcher::PROTOCOL_VERSION]]);

        assertSame(false, str_contains($init['result']['instructions'], 'mcp__knossos__'));
        assertSame(false, str_contains(SessionBriefRenderer::POINTER, 'mcp__knossos__'));
    }

    #[Group('mcp')]
    public function testDiscoverCarriesTheSameInstructionsAsInitialize(): void
    {
        $init = (new McpDispatcher($this->tools()))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => McpDispatcher::PROTOCOL_VERSION]]);
        $discover = (new McpDispatcher($this->tools()))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'server/discover']);

        assertSame($init['result']['instructions'], $discover['result']['instructions']);
    }

    private function tools(): ToolService
    {
        [$pdo] = $this->storeFixture();

        return new ToolService(
            new ProjectScanService($pdo, self::repositoryRoot(), [self::repositoryRoot() . '/tests/Fixtures/mixed']),
            ArchitectureQueryService::forDatabase($pdo),
            new DatabaseMaintenanceService($pdo, ':memory:'),
            new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner()),
        );
    }
}
