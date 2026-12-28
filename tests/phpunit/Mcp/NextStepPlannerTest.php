<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Mcp;

use Knossos\Maintenance\DatabaseMaintenanceService;
use Knossos\Mcp\NextStepPlanner;
use Knossos\Mcp\ResultEnricher;
use Knossos\Mcp\ToolArgumentPreflight;
use Knossos\Mcp\ToolBindings;
use Knossos\Mcp\ToolCatalog;
use Knossos\Mcp\ToolService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\StalenessProbe;
use Knossos\Result\ResultEnvelope;
use Knossos\Scan\ProjectScanService;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The planner turns a finished tool result into follow-up suggestions. Its whole
 * contract is "suggest the obvious next call, or say nothing" — so the cases below
 * pin both halves: what it must suggest, and when it must stay silent.
 */
final class NextStepPlannerTest extends KnossosTestCase
{
    private NextStepPlanner $planner;

    protected function setUp(): void
    {
        $this->planner = new NextStepPlanner();
    }

    public function testAmbiguousFindSuggestsInspectingTheTopCandidate(): void
    {
        $steps = $this->plan('find_component', ['components' => [
            ['canonical_name' => 'App\\Checkout'],
            ['canonical_name' => 'App\\CheckoutController'],
        ]]);

        self::assertCount(1, $steps);
        self::assertSame('inspect_component', $steps[0]['tool']);
        self::assertSame('App\\Checkout', $steps[0]['args']['component']);
        self::assertNotSame('', $steps[0]['why']);
    }

    public function testUnambiguousFindSuggestsNothing(): void
    {
        // One match needs no disambiguation, so the boundary is "fewer than two".
        self::assertSame([], $this->plan('find_component', ['components' => [['canonical_name' => 'App\\Only']]]));
    }

    public function testInspectSuggestsImpactAnalysis(): void
    {
        $steps = $this->plan('inspect_component', ['component' => 'App\\Checkout']);

        self::assertCount(1, $steps);
        self::assertSame('impact_analysis', $steps[0]['tool']);
        self::assertSame('App\\Checkout', $steps[0]['args']['symbol']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function hubDossiers(): iterable
    {
        yield 'flagged at the top level' => [['component' => 'App\\Checkout', 'is_hub' => true]];
        yield 'flagged inside the dossier' => [['component' => ['canonical_name' => 'App\\Checkout', 'is_hub' => true]]];
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('hubDossiers')]
    public function testHubDossierAlsoSuggestsACycleCheck(array $data): void
    {
        $steps = $this->plan('inspect_component', $data);

        self::assertCount(2, $steps);
        self::assertSame('impact_analysis', $steps[0]['tool']);
        self::assertSame('dependency_cycles', $steps[1]['tool']);
    }

    public function testNonHubDossierDoesNotSuggestACycleCheck(): void
    {
        $steps = $this->plan('inspect_component', ['component' => 'App\\Checkout', 'is_hub' => false]);

        self::assertCount(1, $steps);
        self::assertSame('impact_analysis', $steps[0]['tool']);
    }

    public function testImpactSuggestsTracingTheFlowFromADependant(): void
    {
        $steps = $this->plan('impact_analysis', [
            'target' => 'App\\Checkout',
            'dependants' => [['node' => ['canonical_name' => 'App\\Invoice']]],
        ]);

        self::assertCount(1, $steps);
        self::assertSame('explain_flow', $steps[0]['tool']);
        self::assertSame('App\\Checkout', $steps[0]['args']['to']);
        self::assertSame('App\\Invoice', $steps[0]['args']['from']);
    }

    public function testRouteIdentitySurvivesANameCollisionWithTheTarget(): void
    {
        $route = 'route_' . str_repeat('a', 24);
        $target = 'symbol_' . str_repeat('b', 24);
        $steps = $this->plan('impact_analysis', [
            'target' => ['id' => $target, 'canonical_name' => 'checkout'],
            'dependants' => [[
                'node' => ['id' => $route, 'canonical_name' => 'checkout'],
                'via' => ['kind' => 'routes_to', 'target_id' => $target],
            ]],
        ]);
        self::assertSame($route, $steps[0]['args']['from']);
        self::assertSame($target, $steps[0]['args']['to']);
    }

    public function testImpactSkipsUnusableAndUnsupportedDependantsForAFlow(): void
    {
        $steps = $this->planner->plan('impact_analysis', new ResultEnvelope('p1', 's1', 'summary', [
            'target' => 'Invoice',
            'dependants' => [
                ['node' => ' '],
                ['node' => 'Invoice'],
                ['node' => 'Model', 'via' => ['kind' => 'extends']],
                ['node' => 'Checkout', 'via' => ['kind' => 'calls']],
            ],
        ]), ['edge_kinds' => ['extends', 'calls']]);

        self::assertSame('explain_flow', $steps[0]['tool']);
        self::assertSame('Checkout', $steps[0]['args']['from']);
        self::assertSame(['calls'], $steps[0]['args']['edge_kinds']);
    }

    public function testImpactWithoutAnExplicitFilterStillChecksTheRelationship(): void
    {
        $steps = $this->plan('impact_analysis', [
            'target' => 'Invoice',
            'dependants' => [['node' => 'Model', 'via' => ['kind' => 'extends']]],
        ]);
        self::assertSame('inspect_component', $steps[0]['tool']);
        self::assertSame('Model', $steps[0]['args']['component']);
    }

    public function testImpactRequiresAProjectAndADistinctNamedDependant(): void
    {
        $data = ['target' => 'Invoice', 'dependants' => ['Invoice', ' ']];
        self::assertSame([], $this->plan('impact_analysis', $data));
        $data['dependants'][] = 'Checkout';
        self::assertSame([], $this->planner->plan('impact_analysis', new ResultEnvelope('', 's1', 'summary', $data)));
    }

    public function testImpactOnlyTracesMembersThatFlowExpandsAndSkipsFrameworkStandIns(): void
    {
        $data = [
            'target' => ['id' => 'invoice', 'canonical_name' => 'Invoice', 'kind' => 'module'],
            'dependants' => [[
                'node' => 'Checkout', 'via' => ['kind' => 'calls', 'target_id' => 'member', 'member_depth' => 1], 'via_member' => 'Invoice.send',
            ]],
        ];
        self::assertSame('inspect_component', $this->plan('impact_analysis', $data)[0]['tool']);
        $data['target']['kind'] = 'class';
        self::assertSame('explain_flow', $this->plan('impact_analysis', $data)[0]['tool']);
        unset($data['dependants'][0]['via_member']);
        self::assertSame('inspect_component', $this->plan('impact_analysis', $data)[0]['tool']);
    }

    public function testNestedMemberCallerReplaysAsInspectionAndDirectMemberAsFlow(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $parent = null;
        foreach (['Outer' => 'class', 'Outer.Inner' => 'class', 'Outer.Inner.run' => 'method'] as $name => $kind) {
            $id = StableId::symbol($project, 'php', $kind, $name);
            $repository->saveNode($id, $project, 'php', $kind, $name, $name, $parent, $ids['file'], 1, 10, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
            if ($parent !== null) {
                $repository->saveEdge(StableId::edge($project, 'contains', $parent, $id, $name), $project, 'contains', $parent, $id, $ids['file'], 1, 1, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
            }
            $parent = $id;
        }
        $edge = StableId::edge($project, 'calls', $ids['checkout'], $id, 'src/Checkout.php:13');
        $repository->saveEdge($edge, $project, 'calls', $ids['checkout'], $id, $ids['file'], 13, 13, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
        $repository->completeScan($project, $ids['scan']);
        $tools = new ToolService(
            new ProjectScanService($pdo, self::repositoryRoot(), []),
            ArchitectureQueryService::forDatabase($pdo),
            new DatabaseMaintenanceService($pdo, ':memory:'),
            new ResultEnricher(new StalenessProbe($pdo), $this->planner),
        );
        $scope = ['project_id' => $project, 'refresh_if_stale' => false];
        $outer = $tools->call('impact_analysis', $scope + ['by_file' => false, 'symbol' => 'Outer']);
        self::assertSame('Outer.Inner.run', $outer->data['dependants'][0]['via_member']);
        $inspect = $outer->nextSteps[0];
        self::assertSame('inspect_component', $inspect['tool']);
        self::assertSame($ids['checkout'], $inspect['args']['component']);
        $tools->call($inspect['tool'], $inspect['args']);

        $inner = $tools->call('impact_analysis', $scope + ['by_file' => false, 'symbol' => 'Outer.Inner']);
        $flow = $inner->nextSteps[0];
        self::assertSame('explain_flow', $flow['tool']);
        self::assertSame(StableId::symbol($project, 'php', 'class', 'Outer.Inner'), $flow['args']['to']);
        $replay = $tools->call($flow['tool'], $flow['args']);
        self::assertSame($edge, $replay->data['paths'][0]['hops'][0]['edge_id']);
    }

    public function testHealthSuggestsInspectingTheTopHotspot(): void
    {
        $steps = $this->plan('architecture_health', [
            'static_hotspots' => [['canonical_name' => 'App\\Hot'], ['canonical_name' => 'App\\Warm']],
        ]);

        self::assertCount(1, $steps);
        self::assertSame('inspect_component', $steps[0]['tool']);
        self::assertSame('App\\Hot', $steps[0]['args']['component']);
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function resultsWithNoUsableFollowUp(): iterable
    {
        yield 'tool with no plan' => ['architecture_summary', []];
        yield 'find whose top candidate cannot be named' => ['find_component', ['candidates' => [['score' => 0.9], ['score' => 0.7]]]];
        yield 'inspect with no component' => ['inspect_component', []];
        yield 'inspect naming a non-string scalar' => ['inspect_component', ['component' => 42]];
        // An object must be rejected by the is_array guard, not indexed like an array
        // (which would be a fatal error rather than "no suggestion").
        yield 'inspect naming an object' => ['inspect_component', ['component' => new \stdClass()]];
        yield 'inspect naming an empty string' => ['inspect_component', ['component' => '']];
        yield 'impact with no dependants' => ['impact_analysis', ['target' => 'App\\Checkout']];
        yield 'impact whose dependant cannot be named' => ['impact_analysis', ['target' => 'App\\Checkout', 'impacted' => [['score' => 1]]]];
        yield 'impact with no target' => ['impact_analysis', ['impacted' => [['name' => 'App\\Invoice']]]];
        yield 'health with no hotspots' => ['architecture_health', []];
        yield 'health whose hotspot cannot be named' => ['architecture_health', ['hotspots' => [['score' => 1]]]];
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('resultsWithNoUsableFollowUp')]
    public function testSuggestsNothingWhenThereIsNoUsableFollowUp(string $tool, array $data): void
    {
        // Emitting a call the planner knows cannot succeed is worse than silence.
        self::assertSame([], $this->plan($tool, $data));
    }

    public function testNamesAreResolvedThroughNestedWrappers(): void
    {
        // The queries return names under several shapes; all must resolve.
        foreach ([
            ['component' => ['node' => ['canonical_name' => 'App\\Nested']]],
            ['component' => ['name' => 'App\\Nested']],
            ['component' => ['display_name' => 'App\\Nested']],
        ] as $data) {
            $steps = $this->plan('inspect_component', $data);
            self::assertSame('App\\Nested', $steps[0]['args']['symbol']);
        }
    }

    public function testCanonicalNameWinsOverOtherNameKeys(): void
    {
        $steps = $this->plan('inspect_component', [
            'component' => ['display_name' => 'Checkout', 'name' => 'checkout', 'canonical_name' => 'App\\Checkout'],
        ]);

        self::assertSame('App\\Checkout', $steps[0]['args']['symbol']);
    }

    public function testFindAcceptsTheSyntheticCandidatesShape(): void
    {
        // Both the real `components` key and the `candidates` shape must work; if the
        // fallback silently produced an empty list this would report no suggestion.
        $steps = $this->plan('find_component', ['candidates' => [
            ['name' => 'App\\Checkout'],
            ['name' => 'App\\CheckoutController'],
        ]]);

        self::assertCount(1, $steps);
        self::assertSame('App\\Checkout', $steps[0]['args']['component']);
    }

    public function testMalformedCandidateListIsTreatedAsAbsent(): void
    {
        self::assertSame([], $this->plan('find_component', ['candidates' => 'not-a-list']));
    }

    public function testImpactPrefersTheRealTargetKeyOverTheSyntheticOne(): void
    {
        // `target` is what the query emits; `symbol` is the test-only shape. When both
        // are present the real key must win, not merely "one of them".
        $steps = $this->plan('impact_analysis', [
            'target' => 'App\\Real',
            'symbol' => 'App\\Synthetic',
            'dependants' => [['node' => ['canonical_name' => 'App\\Invoice']]],
        ]);

        self::assertSame('App\\Real', $steps[0]['args']['to']);
    }

    public function testDossierWithoutTheHubFlagIsNotTreatedAsAHub(): void
    {
        // A component array that simply omits `is_hub` must not be assumed to be one.
        $steps = $this->plan('inspect_component', ['component' => ['canonical_name' => 'App\\Plain']]);

        self::assertCount(1, $steps);
        self::assertSame('impact_analysis', $steps[0]['tool']);
    }

    public function testNamesResolveThroughANestedComponentWrapper(): void
    {
        // `component` and `node` are both unwrapped when looking for a name.
        $steps = $this->plan('inspect_component', ['component' => ['component' => ['canonical_name' => 'App\\Deep']]]);

        self::assertSame('App\\Deep', $steps[0]['args']['symbol']);
    }

    /** A scan needs an authorized path that a catalogue lookup cannot supply. */
    public function testEmptyCatalogueGuidesTheAgentWithoutIssuingAScan(): void
    {
        $data = ['projects' => [], 'pagination' => ['offset' => 0]];
        $steps = $this->plan('list_projects', $data);
        self::assertCount(1, $steps);
        self::assertSame('guidance', $steps[0]['kind']);
        self::assertSame([], $steps[0]['args']);
        self::assertStringContainsString('scan_project', $steps[0]['why']);
        self::assertStringContainsString('allowed root', $steps[0]['why']);
        self::assertArrayNotHasKey('tool', $steps[0]);
        self::assertArrayNotHasKey('shell', $steps[0]);
        $data['pagination']['offset'] = 1;
        self::assertSame([], $this->plan('list_projects', $data));
        self::assertSame([], $this->plan('list_projects', ['projects' => [['id' => 'p1']], 'pagination' => ['offset' => 0]]));
    }

    public function testFullScanSuggestsTheOrientationPluginAndIncrementalDoesNot(): void
    {
        // `mode` is a proxy for "first scan", not a synonym; pin both the positive
        // and negative case so the arm cannot regress to firing unconditionally.
        $full = $this->plan('scan_project', ['mode' => 'full']);

        self::assertSame('knossos install-agent-plugin', $full[0]['shell'] ?? null);
        self::assertTrue(str_contains($full[0]['why'], 'session'));
        self::assertMatchesRegularExpression('/optional.*Claude Code only/i', $full[0]['why']);
        self::assertSame([], $this->plan('scan_project', ['mode' => 'incremental']));
    }

    public function testTheOrientationPluginStepIsNotPresentedAsATool(): void
    {
        // It never was one: no `install_agent_plugin` is registered anywhere in
        // ToolCatalog, so an agent working through next_steps mechanically
        // called a tool that does not exist. Pinned as an absence, because the
        // shape is what carries the meaning here.
        $step = $this->plan('scan_project', ['mode' => 'full'])[0];

        self::assertArrayNotHasKey('tool', $step);
        self::assertArrayNotHasKey('args', $step);
        self::assertArrayHasKey('shell', $step);
    }

    public function testEveryStepThatNamesAToolNamesARegisteredOne(): void
    {
        // The defect this pins is one an agent finds by calling: a next step
        // that names a tool the catalog has never heard of. Every `tool` the
        // planner can emit is checked against the real registry rather than
        // against a list copied beside it.
        $registered = array_column(ToolCatalog::definitions(), 'name');
        $emitted = [
            ...$this->plan('find_component', ['components' => [['canonical_name' => 'A'], ['canonical_name' => 'B']]]),
            ...$this->plan('inspect_component', ['component' => 'A', 'is_hub' => true]),
            ...$this->plan('impact_analysis', ['target' => 'A', 'dependants' => [['canonical_name' => 'B']]]),
            ...$this->plan('architecture_health', ['hotspots' => [['canonical_name' => 'A']]]),
            ...$this->plan('scan_project', ['mode' => 'full']),
        ];

        self::assertNotSame([], $emitted);
        foreach ($emitted as $step) {
            if (!isset($step['tool'])) {
                continue;
            }
            self::assertContains($step['tool'], $registered);
        }
    }

    public function testEveryStepCarriesTheArgumentsItsToolRequires(): void
    {
        // A step an agent calls as written must not fail on a missing
        // argument: every project tool requires project_id, and the steps
        // once left it out, so following one mechanically was an error.
        $emitted = [
            ...$this->plan('find_component', ['components' => [['canonical_name' => 'A'], ['canonical_name' => 'B']]]),
            ...$this->plan('inspect_component', ['component' => 'A', 'is_hub' => true]),
            ...$this->plan('impact_analysis', ['target' => 'A', 'dependants' => [['canonical_name' => 'B']]]),
            ...$this->plan('architecture_health', ['hotspots' => [['canonical_name' => 'A']]]),
        ];

        self::assertNotSame([], $emitted);
        foreach ($emitted as $step) {
            if (!isset($step['tool'])) {
                continue;
            }
            ToolBindings::read($step['tool'], $step['args']);
            ToolArgumentPreflight::check($step['tool'], $step['args']);
            $required = (array) (ToolCatalog::schemaFor($step['tool'])['required'] ?? []);
            self::assertSame([], array_values(array_diff($required, array_keys($step['args']))), $step['tool'] . ' step misses required arguments.');
            self::assertSame('p1', $step['args']['project_id'] ?? null, 'The step targets the project the result came from.');
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    private function plan(string $tool, array $data): array
    {
        return $this->planner->plan($tool, new ResultEnvelope('p1', 's1', 'summary', $data));
    }
}
