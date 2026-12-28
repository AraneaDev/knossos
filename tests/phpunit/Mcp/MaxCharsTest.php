<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Mcp;

use InvalidArgumentException;
use Knossos\Maintenance\DatabaseMaintenanceService;
use Knossos\Mcp\NextStepPlanner;
use Knossos\Mcp\ResultEnricher;
use Knossos\Mcp\ToolService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\RequestBudget;
use Knossos\Query\StalenessProbe;
use Knossos\Query\StalenessSnapshot;
use Knossos\Result\Answer;
use Knossos\Result\Presentation;
use Knossos\Result\ResultEnvelope;
use Knossos\Scan\ProjectScanService;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

final class MaxCharsTest extends KnossosTestCase
{
    #[Group('mcp')]
    public function testExpiryPreservesANestedReviewVerdictAndCounts(): void
    {
        $rows = array_fill(0, 100, ['name' => str_repeat('x', 60)]);
        $result = new ResultEnvelope('p', 's', 'Reviewed changes.', [
            'change' => ['direct_components' => $rows, 'answer' => Answer::complete()->jsonSerialize()],
        ], answer: Answer::complete(), presentation: ['change.direct_components' => Presentation::list(125, 100)]);
        $budget = RequestBudget::start(1, static fn(): int => 2_000_000, 0);
        $reply = (new ResultEnricher(new StalenessProbe($this->freshTestDatabase())))->enrich($result, 'review_diff', 'full', 2000, budget: $budget);
        self::assertSame('complete', $reply->answer?->state);
        self::assertSame('complete', $reply->data['change']['answer']['state']);
        $shown = count($reply->data['change']['direct_components']);
        self::assertSame(Presentation::list(125, $shown), $reply->presentation['change.direct_components']);
        self::assertSame(100 - $shown, $reply->meta['dropped_items']['change.direct_components']);
        self::assertLessThanOrEqual(2000, strlen(json_encode($reply, \Knossos\Mcp\JsonRpc::WIRE_FLAGS)));
    }

    #[Group('mcp')]
    public function testAllGateChecksOutlastCycleDetailsEvenAfterExpiry(): void
    {
        $checks = [];
        foreach (range(1, 8) as $index) {
            $answer = $index === 8 ? Answer::inconclusive('baseline_has_no_test_findings') : Answer::complete();
            $checks[] = ['metric' => "m$index", 'actual' => 1, 'limit' => 2, 'passed' => $index !== 8, 'answer' => $answer->jsonSerialize()];
        }
        $result = new ResultEnvelope('p', 's', 'Gate incomplete.', [
            'passed' => false, 'checks' => $checks, 'new_cycle_members' => [['size' => 1, 'members' => [['canonical_name' => str_repeat('x', 1100)]]]],
        ], answer: Answer::partial('baseline_has_no_test_findings'), presentation: [
            'checks' => Presentation::list(8, 8), 'new_cycle_members' => Presentation::list(1, 1),
        ]);
        $enricher = new ResultEnricher(new StalenessProbe($this->freshTestDatabase()));
        foreach ([null, RequestBudget::start(1, static fn(): int => 2_000_000, 0)] as $budget) {
            $reply = $enricher->enrich($result, 'quality_gate', 'full', 2000, budget: $budget);
            self::assertSame('partial', $reply->answer?->state);
            self::assertSame($checks, $reply->data['checks']);
            self::assertSame(Presentation::list(8, 8), $reply->presentation['checks']);
            self::assertSame([], $reply->data['new_cycle_members']);
            self::assertLessThanOrEqual(2000, strlen(json_encode($reply, \Knossos\Mcp\JsonRpc::WIRE_FLAGS)));
        }
    }

    #[Group('mcp')]
    public function testSarifRecoveryKeepsStaleRefreshGuidanceAndOptOut(): void
    {
        $result = new ResultEnvelope('p', 's', 'Gate', [
            'baseline_snapshot' => 'b', 'sarif' => ['runs' => [['message' => str_repeat('x', 3000)]]],
        ], answer: Answer::complete());
        $snapshot = new StalenessSnapshot('p', ['state' => 'stale'], 's');
        $enricher = new ResultEnricher(new StalenessProbe($this->freshTestDatabase()));
        foreach ([[], ['policies' => [['id' => str_repeat('x', 3000)]]]] as $extra) {
            $reply = $enricher->enrich($result, 'quality_gate', 'full', 2000, $snapshot, $extra + ['refresh_if_stale' => false]);
            $wire = $reply->jsonSerialize();
            self::assertSame(['cli', 'refresh'], array_column($wire['actions'], 'kind'));
            self::assertStringContainsString('--sarif', $wire['actions'][0]['command']);
            self::assertFalse($wire['actions'][1]['args']['refresh_if_stale']);
            self::assertSame('stale', $wire['freshness']['state']);
            self::assertLessThanOrEqual(2000, strlen(json_encode($reply, \Knossos\Mcp\JsonRpc::WIRE_FLAGS)));
        }
    }

    #[Group('mcp')]
    public function testMinimalInspectionSpendsBytesOnEvidenceBeforeScannerAttributes(): void
    {
        $component = ['id' => 'id', 'kind' => 'class', 'canonical_name' => 'Demo', 'attributes' => ['scanner' => str_repeat('x', 4000)], 'children' => []];
        $result = new ResultEnvelope('p', 's', 'Inspected Demo.', ['component' => $component], [['path' => 'Demo.php']], answer: Answer::complete());
        $enricher = new ResultEnricher(new StalenessProbe($this->freshTestDatabase()));
        $small = $enricher->enrich($result, 'inspect_component', 'minimal', 2000);
        self::assertSame('complete', $small->answer?->state);
        self::assertSame('Demo', $small->data['component']['canonical_name']);
        self::assertSame($result->evidence, $small->evidence);
        self::assertSame($component, $enricher->enrich($result, 'inspect_component', 'full', 16000)->data['component']);
    }

    #[Group('mcp')]
    public function testUnicodeAndEscapesStayWithinCap(): void
    {
        $legend = [];
        foreach (range(1, 100) as $index) {
            $legend["Name$index"] = ['kind' => 'class', 'signature' => str_repeat("界\"\\\n", 12)];
        }
        $cursor = str_repeat('a', 128);
        $result = new ResultEnvelope('π', 's', 'Ranked matches', [
            'components' => array_keys($legend), 'component_legend' => $legend,
        ], [['path' => '先.php']], meta: ['cursor' => $cursor], answer: Answer::complete());
        $reply = (new ResultEnricher(new StalenessProbe($this->freshTestDatabase())))->enrich($result, 'search_architecture', 'minimal', 2000);
        $size = strlen(json_encode($reply, \Knossos\Mcp\JsonRpc::WIRE_FLAGS));
        self::assertLessThanOrEqual(2000, $size);
        self::assertSame($size, $reply->meta['result_bytes']);
        self::assertSame($cursor, $reply->meta['cursor']);
        self::assertSame('complete', $reply->answer?->state);
        self::assertSame($result->evidence, $reply->evidence);
        self::assertNotEmpty($reply->data['components']);
        self::assertSame($reply->data['components'], array_keys($reply->data['component_legend']));
        self::assertSame(Presentation::list(100, count($reply->data['components'])), $reply->jsonSerialize()['presentation']['components']);
        self::assertSame($reply->jsonSerialize()['presentation'], $reply->presentation);
    }

    #[Group('mcp')]
    public function testOversizeMachineExportIsOmittedWholeWithRecovery(): void
    {
        $artifact = ['runs' => [['results' => array_fill(0, 100, str_repeat('界', 10))]]];
        $result = new ResultEnvelope('p', 's', 'Gate', ['baseline_snapshot' => 'b', 'sarif' => $artifact], answer: Answer::complete());
        $enricher = new ResultEnricher(new StalenessProbe($this->freshTestDatabase()));
        self::assertSame($artifact, $enricher->enrich($result, 'quality_gate', 'full', 16000)->data['sarif']);
        $small = $enricher->enrich($result, 'quality_gate', 'minimal', 2000);
        self::assertArrayNotHasKey('sarif', $small->data);
        self::assertSame(['sarif'], $small->meta['omitted_artifacts']);
        self::assertStringContainsString('--sarif', $small->nextSteps[0]['shell']);
        self::assertLessThanOrEqual(2000, strlen(json_encode($small, \Knossos\Mcp\JsonRpc::WIRE_FLAGS)));
        $huge = $result->withWarnings([str_repeat('x', 4000)]);
        $error = $enricher->enrich($huge, 'quality_gate', 'minimal', 2000);
        self::assertSame(['response_budget'], $error->answer?->reasons);
        self::assertSame(['sarif'], $error->meta['omitted_artifacts']);
        self::assertStringContainsString('--sarif', $error->nextSteps[0]['shell']);
    }

    #[Group('mcp')]
    public function testUnresolvedPathsRespectTheBudgetWithoutLosingTheirVerdict(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $tools = new ToolService(
            new ProjectScanService($pdo, self::repositoryRoot(), [self::repositoryRoot() . '/tests/Fixtures/mixed']),
            ArchitectureQueryService::forDatabase($pdo),
            new DatabaseMaintenanceService($pdo, ':memory:'),
            new ResultEnricher(new StalenessProbe($pdo)),
        );
        $files = array_map(static fn(int $i): string => sprintf('src/%092d.php', $i), range(1, 50));
        $result = $tools->call('test_impact', ['project_id' => $ids['project'], 'files' => $files, 'max_bytes' => 4000, 'refresh_if_stale' => false])->jsonSerialize();
        $shown = count($result['data']['unresolved_files']);
        self::assertLessThanOrEqual(4000, strlen(json_encode($result, \Knossos\Mcp\JsonRpc::WIRE_FLAGS)));
        assertSame(['state' => 'inconclusive', 'reasons' => ['unresolved_files']], $result['answer']);
        assertSame(['found' => 50, 'shown' => $shown, 'more' => true], $result['presentation']['unresolved_files']);
        assertSame(array_slice($files, 0, $shown), $result['data']['unresolved_files']);
        assertContains('smaller batches', implode(' ', $result['warnings']));
        self::assertGreaterThan(0, $shown);
        self::assertSame('input', $result['actions'][0]['kind']);
        self::assertStringContainsString('paths', $result['actions'][0]['why']);
        self::assertArrayNotHasKey('files', $result['actions'][0]['args']);
        self::assertFalse($result['actions'][0]['args']['refresh_if_stale']);
    }

    #[Group('mcp')]
    public function testExpiredFormattingStillBoundsRepeatedPathsAndRetainsCounts(): void
    {
        $enricher = new ResultEnricher(new StalenessProbe($this->freshTestDatabase()));
        $files = array_map(static fn(int $i): string => sprintf('src/%092d.php', $i), range(1, 50));
        $budget = RequestBudget::start(1, static fn(): int => 2_000_000, 0);
        $data = ['changed_files' => $files, 'unresolved_files' => $files];
        $result = new ResultEnvelope(
            'p',
            's',
            'summary',
            $data,
            answer: Answer::inconclusive('unresolved_files'),
            presentation: array_fill_keys(array_keys($data), Presentation::list(50, 50)),
        );
        $reply = $enricher->enrich($result, 'test_impact', 'full', 4000, arguments: ['files' => $files], budget: $budget)->jsonSerialize();
        self::assertLessThanOrEqual(4000, strlen(json_encode($reply, \Knossos\Mcp\JsonRpc::WIRE_FLAGS)));
        self::assertSame(['unresolved_files'], $reply['answer']['reasons']);
        self::assertSame('input', $reply['actions'][0]['kind']);
        foreach (array_keys($data) as $key) {
            $shown = count($reply['data'][$key]);
            self::assertSame(Presentation::list(50, $shown), $reply['presentation'][$key]);
            self::assertSame(50 - $shown, $reply['meta']['dropped_items'][$key]);
        }
    }

    #[Group('mcp')]
    public function testRetryKeepsEveryArgumentOrBecomesManualGuidance(): void
    {
        $enricher = new ResultEnricher(new StalenessProbe($this->freshTestDatabase()));
        $files = array_map(static fn(int $i): string => sprintf('src/%092d.php', $i), range(1, 50));
        $now = 0;
        $budget = RequestBudget::start(1, static function () use (&$now): int {
            return $now;
        });
        $now = 2_000_000;
        $timeout = $budget->exhausted('p');
        foreach ([4000, 12000] as $limit) {
            $args = ['project_id' => 'p', 'files' => $files, 'timeout_ms' => 1, 'max_bytes' => $limit,
                'response_profile' => 'full', 'refresh_if_stale' => false, 'min_confidence' => 'certain', 'edge_kinds' => ['calls']];
            foreach ([null, $budget] as $remaining) {
                $reply = $enricher->enrich($timeout, 'test_impact', 'full', $limit, arguments: $args, budget: $remaining)->jsonSerialize();
                self::assertLessThanOrEqual($limit, strlen(json_encode($reply, \Knossos\Mcp\JsonRpc::WIRE_FLAGS)));
                self::assertSame(['state' => 'inconclusive', 'reasons' => ['time_limit']], $reply['answer']);
                [$action] = $reply['actions'];
                if ($limit === 4000) {
                    self::assertSame('guidance', $action['kind']);
                    self::assertArrayNotHasKey('tool', $action);
                    self::assertArrayNotHasKey('files', $action['args']);
                    self::assertStringContainsString('original', $action['why']);
                    self::assertStringContainsString('timeout_ms', $action['why']);
                    continue;
                }
                self::assertSame('query', $action['kind']);
                self::assertSame('test_impact', $action['tool']);
                self::assertGreaterThan(1, $action['args']['timeout_ms']);
                $expected = $args;
                $expected['timeout_ms'] = $action['args']['timeout_ms'];
                self::assertSame($expected, $action['args']);
            }
        }
    }

    #[Group('mcp')]
    public function testEnricherTrimsLargestListToFitBudget(): void
    {
        $pdo = $this->freshTestDatabase();
        $enricher = new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner());
        $rows = array_map(static fn(int $i): array => ['name' => 'component_' . $i, 'padding' => str_repeat('x', 200)], range(1, 100));
        $envelope = new ResultEnvelope('project_x', 'scan_x', 'ok', ['components' => $rows, 'bounds' => ['limit' => 100]]);
        $result = $enricher->enrich($envelope, 'search_architecture', 'standard', 4000);
        assertSame(true, $result->truncated);
        assertSame(true, strlen((string) json_encode($result->jsonSerialize(), JSON_UNESCAPED_SLASHES)) <= 4000);
        assertSame(true, $result->meta['dropped_items']['components'] > 0);
        assertSame(4000, $result->meta['max_bytes']);
        // Determinism: same input, same output.
        assertSame($result->jsonSerialize(), $enricher->enrich($envelope, 'search_architecture', 'standard', 4000)->jsonSerialize());
        // No budget: untouched.
        assertSame(100, count($enricher->enrich($envelope, 'search_architecture', 'standard')->data['components']));
    }

    /**
     * The list an answer pages through gives way last: architecture_health's
     * candidates, sorted first alphabetically, used to lose half a page to a
     * budget the hubs and hotspots beside them could have paid, with nothing
     * but `dropped_items` saying so. Cut at last, the page's cursor resumes at
     * the first candidate it left out.
     */
    #[Group('mcp')]
    public function testThePagedListIsTrimmedLastAndResumesWhereItWasCut(): void
    {
        $pdo = $this->freshTestDatabase();
        $enricher = new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner());
        $rows = static fn(string $prefix): array => array_map(static fn(int $i): array => ['name' => $prefix . $i, 'padding' => str_repeat('x', 100)], range(1, 30));
        $envelope = new ResultEnvelope('project_x', 'scan_x', 'ok', [
            'hubs' => $rows('hub_'), 'static_hotspots' => $rows('hot_'), 'dead_code_candidates' => $rows('dead_'),
            'pagination' => ['list' => 'dead_code_candidates', 'offset' => 40, 'next_offset' => 70],
        ]);

        $roomy = $enricher->enrich($envelope, 'architecture_health', 'standard', 6000);
        assertSame(30, count($roomy->data['dead_code_candidates']));
        assertSame(70, $roomy->data['pagination']['next_offset']);
        assertSame(false, isset($roomy->meta['dropped_items']['dead_code_candidates']));

        $tight = $enricher->enrich($envelope, 'architecture_health', 'standard', 2500);
        $shown = count($tight->data['dead_code_candidates']);
        assertSame(true, $shown < 30);
        assertSame([], $tight->data['hubs']);
        assertSame([], $tight->data['static_hotspots']);
        assertSame(40 + $shown, $tight->data['pagination']['next_offset']);
    }

    #[Group('mcp')]
    public function testEnricherTrimsNestedListsToFitBudget(): void
    {
        $pdo = $this->freshTestDatabase();
        $enricher = new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner());
        $rows = array_map(static fn(int $i): array => ['name' => 'component_' . $i, 'padding' => str_repeat('x', 200)], range(1, 100));
        $envelope = new ResultEnvelope('project_x', 'scan_x', 'ok', [
            'change' => ['status' => 'complete', 'direct_components' => $rows, 'impacted_components' => $rows],
            'bounds' => ['limit' => 100],
        ]);
        $result = $enricher->enrich($envelope, 'review_diff', 'standard', 4000);
        assertSame(true, $result->truncated);
        assertSame(true, strlen((string) json_encode($result->jsonSerialize(), JSON_UNESCAPED_SLASHES)) <= 4000);
        assertSame(true, ($result->meta['dropped_items']['change.direct_components'] ?? 0) > 0);
        assertSame(true, ($result->meta['dropped_items']['change.impacted_components'] ?? 0) > 0);
        self::assertSame([], $result->warnings);
        // Determinism: same input, same output.
        assertSame($result->jsonSerialize(), $enricher->enrich($envelope, 'review_diff', 'standard', 4000)->jsonSerialize());
    }

    #[Group('mcp')]
    public function testEnricherTrimsListsInsideListElementsToFitBudget(): void
    {
        $pdo = $this->freshTestDatabase();
        $enricher = new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner());
        $roles = array_map(static fn(int $i): array => ['role' => 'role_' . $i, 'padding' => str_repeat('x', 200)], range(1, 100));
        // impact_analysis shape: entry_points is a list whose elements each nest a roles list.
        $envelope = new ResultEnvelope('project_x', 'scan_x', 'ok', [
            'entry_points' => [['node' => ['name' => 'Entry'], 'roles' => $roles]],
            'bounds' => ['limit' => 100],
        ]);
        $result = $enricher->enrich($envelope, 'impact_analysis', 'standard', 4000);
        assertSame(true, strlen((string) json_encode($result->jsonSerialize(), JSON_UNESCAPED_SLASHES)) <= 4000);
        assertSame(true, ($result->meta['dropped_items']['entry_points.0.roles'] ?? 0) > 0);
        self::assertSame([], $result->warnings);
    }

    #[Group('mcp')]
    public function testEnricherTrimsEvidenceListToFitBudget(): void
    {
        $pdo = $this->freshTestDatabase();
        $enricher = new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner());
        $evidence = array_map(static fn(int $i): array => ['path' => 'src/File' . $i . '.php', 'padding' => str_repeat('e', 200)], range(1, 100));
        // full profile keeps the evidence intact, so the budget must be met by
        // trimming the evidence list itself (there is no large data list here).
        $envelope = new ResultEnvelope('project_x', 'scan_x', 'ok', ['bounds' => ['limit' => 100]], $evidence);
        $result = $enricher->enrich($envelope, 'impact_analysis', 'full', 4000);
        assertSame(true, strlen((string) json_encode($result->jsonSerialize(), JSON_UNESCAPED_SLASHES)) <= 4000);
        assertSame(true, ($result->meta['dropped_items']['evidence'] ?? 0) > 0);
        assertSame(true, count($result->evidence) < 100);
        assertSame(count($result->evidence), $result->meta['evidence_shown']);
    }

    #[Group('mcp')]
    public function testEnricherTrimsSingleElementDominantList(): void
    {
        $pdo = $this->freshTestDatabase();
        $enricher = new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner());
        // A payload dominated by one single-element list must still be trimmable,
        // rather than reported as an unmet budget.
        $envelope = new ResultEnvelope('project_x', 'scan_x', 'ok', ['items' => [['blob' => str_repeat('z', 6000)]]]);
        $result = $enricher->enrich($envelope, 'search_architecture', 'standard', 4000);
        assertSame(0, count($result->data['items']));
        assertSame(true, ($result->meta['dropped_items']['items'] ?? 0) > 0);
        self::assertSame([], $result->warnings);
    }

    #[Group('mcp')]
    public function testEnricherSurfacesUnmetBudgetWhenNoListIsTrimmable(): void
    {
        $pdo = $this->freshTestDatabase();
        $enricher = new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner());
        $envelope = new ResultEnvelope('project_x', 'scan_x', 'ok', ['bounds' => ['limit' => 100, 'blob' => str_repeat('y', 6000)]]);
        $result = $enricher->enrich($envelope, 'search_architecture', 'standard', 4000);
        self::assertSame(['response_budget'], $result->answer?->reasons);
        self::assertStringContainsString('full', $result->nextSteps[0]['why']);
        self::assertLessThanOrEqual(4000, strlen(json_encode($result, \Knossos\Mcp\JsonRpc::WIRE_FLAGS)));
        assertSame(4000, $result->meta['max_bytes']);
        assertSame(false, array_key_exists('dropped_items', $result->meta));
    }

    /**
     * The budget must cost decoration before it costs findings.
     *
     * Victim selection went by list length alone, and legends are the longest
     * thing in a bounded result, so trimming emptied the payload while every
     * legend entry survived. dependency_cycles came back saying "Found 16
     * dependency cycle components" over `cycles: []` — a summary flatly
     * contradicting the data a caller actually reads.
     */
    #[Group('mcp')]
    public function testLegendsAreTrimmedBeforeTheFindingsTheyAnnotate(): void
    {
        $pdo = $this->freshTestDatabase();
        $enricher = new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner());
        $cycles = array_map(
            static fn(int $i): array => ['size' => 2, 'members' => ['App\\A' . $i, 'App\\B' . $i]],
            range(1, 16),
        );
        $legend = [];
        foreach (range(1, 60) as $i) {
            $legend['App\\Component' . $i] = ['kind' => 'class', 'confidence' => 'certain', 'padding' => str_repeat('x', 120)];
        }
        $envelope = new ResultEnvelope('project_x', 'scan_x', 'Found 16 dependency cycle components.', [
            'cycles' => $cycles,
            'component_legend' => $legend,
            'bounds' => ['limit' => 20],
        ]);

        $result = $enricher->enrich($envelope, 'dependency_cycles', 'standard', 4000);

        assertSame(true, strlen((string) json_encode($result->jsonSerialize(), JSON_UNESCAPED_SLASHES)) <= 4000);
        // The findings survive; the legend that merely annotates them pays first.
        assertSame(true, count($result->data['cycles']) > 0);
        assertSame(true, ($result->meta['dropped_items']['component_legend'] ?? 0) > 0);
    }

    /**
     * Notes are what a fresh session most needs and cannot rebuild; a legend
     * and evidence only repeat what the payload already names. Notes shared
     * the first tier with them, so inspect_component came back with notes: []
     * while its legend survived.
     */
    #[Group('mcp')]
    public function testLegendsAndEvidenceAreTrimmedBeforeNotes(): void
    {
        $pdo = $this->freshTestDatabase();
        $enricher = new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner());
        $legend = [];
        // More notes than legend entries: trimming by size alone takes the notes first.
        foreach (range(1, 4) as $i) {
            $legend['App\\Member' . $i] = ['kind' => 'method', 'confidence' => 'certain', 'origin' => 'ast', 'attributes' => ['note' => str_repeat('y', 700)]];
        }
        $notes = array_map(static fn(int $i): array => ['component' => 'App\\N' . $i, 'kind' => 'note', 'author' => 'model', 'text' => str_repeat('x', 200), 'written' => '2026-10-15', 'stale' => false, 'stale_reason' => null], range(1, 8));
        $evidence = array_map(static fn(int $i): array => ['path' => 'src/E' . $i . '.php', 'start_line' => $i, 'end_line' => $i], range(1, 3));
        $envelope = new ResultEnvelope('project_x', 'scan_x', 'Inspected App\\Thing.', ['component' => ['canonical_name' => 'App\\Thing'], 'notes' => $notes, 'component_legend' => $legend], $evidence);

        $result = $enricher->enrich($envelope, 'inspect_component', 'standard', 4000);

        assertSame(8, count($result->data['notes']), 'The notes outlast the legend and the evidence.');
        assertSame(true, ($result->meta['dropped_items']['component_legend'] ?? 0) > 0);
    }

    /** Notes annotate the answer they ride on: under a budget they pay before the findings do. */
    #[Group('mcp')]
    public function testNotesAreTrimmedBeforeTheFindingsTheyAnnotate(): void
    {
        $pdo = $this->freshTestDatabase();
        $enricher = new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner());
        $usages = array_map(static fn(int $i): array => ['path' => 'src/A' . $i . '.php', 'start_line' => $i], range(1, 30));
        $notes = array_map(static fn(int $i): array => ['component' => 'App\\N' . $i, 'kind' => 'note', 'author' => 'model', 'text' => str_repeat('x', 290), 'written' => '2026-10-13', 'stale' => false, 'stale_reason' => null], range(1, 10));
        $envelope = new ResultEnvelope('project_x', 'scan_x', 'Found 30 usage sites.', ['usages' => $usages, 'notes' => $notes, 'bounds' => ['limit' => 100]]);

        $result = $enricher->enrich($envelope, 'list_usages', 'standard', 4000);

        assertSame(30, count($result->data['usages']));
        assertSame(true, ($result->meta['dropped_items']['notes'] ?? 0) > 0);
    }

    /**
     * A caller who names no budget still gets a bounded result.
     *
     * Without a default, response size was bounded by the graph rather than by
     * anything the host could accept: changed_files_impact over a ten-file diff
     * serialized to ~70,000 characters and the client rejected the whole frame,
     * so the caller received nothing instead of a trimmed answer that reports
     * what it dropped.
     */
    #[Group('mcp')]
    public function testAToolCallWithoutMaxBytesIsStillBudgeted(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        foreach (range(1, 400) as $index) {
            $name = sprintf('App\\Generated\\VeryLongComponentName%04d', $index);
            $node = StableId::symbol($ids['project'], 'php', 'class', $name);
            $repository->saveNode($node, $ids['project'], 'php', 'class', $name, sprintf('VeryLongComponentName%04d', $index), null, $ids['file'], $index, $index + 5, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
            $repository->saveEdge(StableId::edge($ids['project'], 'calls', $node, $ids['checkout'], (string) $index), $ids['project'], 'calls', $node, $ids['checkout'], $ids['file'], $index, $index, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
        }
        $repository->completeScan($ids['project'], $ids['scan']);
        $tools = new ToolService(
            new ProjectScanService($pdo, self::repositoryRoot(), [self::repositoryRoot() . '/tests/Fixtures/mixed']),
            ArchitectureQueryService::forDatabase($pdo),
            new DatabaseMaintenanceService($pdo, ':memory:'),
            new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner()),
        );

        $usages = ['project_id' => $ids['project'], 'symbol' => 'App\\Checkout', 'limit' => 400];
        $result = $tools->call('list_usages', $usages);

        // Below the 4096 bytes at which some clients cut a tool result.
        assertSame(true, $result->meta['result_bytes'] <= 4000);
        assertSame(4000, $result->meta['max_bytes']);
        $wire = $result->jsonSerialize();
        assertSame('complete', $wire['answer']['state']);
        assertSame(['found' => 400, 'shown' => count($wire['data']['usages']), 'more' => true], $wire['presentation']['usages']);
        assertSame(strlen(json_encode($wire, \Knossos\Mcp\JsonRpc::WIRE_FLAGS)), $wire['meta']['result_bytes']);
        assertSame(true, $result->truncated);
        // An explicit budget still wins: raising it returns what the default trimmed.
        $wider = $tools->call('list_usages', $usages + ['response_profile' => 'full', 'max_bytes' => 100_000]);
        assertSame(true, $wider->meta['result_bytes'] > 30_000);
        assertSame(true, count($wider->data['usages']) > count($result->data['usages']));
    }

    #[Group('mcp')]
    public function testTrimmingConvergesInAFewPassesRatherThanOnePerDroppedItem(): void
    {
        // 800 items against a 4000-char budget: one item per pass meant ~780
        // full re-encodes of a shrinking payload plus two whole-tree walks each.
        $pdo = $this->freshTestDatabase();
        $passes = 0;
        $enricher = new ResultEnricher(
            new StalenessProbe($pdo),
            new NextStepPlanner(),
            static function (ResultEnvelope $candidate) use (&$passes): int {
                ++$passes;

                return strlen((string) json_encode($candidate->jsonSerialize(), JSON_UNESCAPED_SLASHES));
            },
        );
        $rows = array_map(static fn(int $i): array => ['name' => 'component_' . $i, 'padding' => str_repeat('x', 40)], range(1, 800));
        $envelope = new ResultEnvelope('project_x', 'scan_x', 'ok', ['components' => $rows]);

        $result = $enricher->enrich($envelope, 'search_architecture', 'standard', 4000);

        assertSame(true, strlen((string) json_encode($result->jsonSerialize(), JSON_UNESCAPED_SLASHES)) <= 4000);
        // The lower bound guards the seam itself: PHP silently discards a surplus
        // argument to a userland constructor, so an enricher that never wired the
        // measurer would leave the count at zero and satisfy the upper bound
        // without measuring anything.
        assertSame(true, $passes > 0);
        assertSame(true, $passes < 25);
    }

    #[Group('mcp')]
    public function testReportedResultBytesIncludesTheMetaBlock(): void
    {
        $pdo = $this->freshTestDatabase();
        $enricher = new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner());
        $envelope = new ResultEnvelope('project_x', 'scan_x', 'ok', ['components' => [1, 2, 3]]);

        $result = $enricher->enrich($envelope, 'search_architecture', 'standard', 30_000);

        assertSame(
            strlen((string) json_encode($result->jsonSerialize(), JSON_UNESCAPED_SLASHES)),
            $result->meta['result_bytes'],
        );
    }

    #[Group('mcp')]
    public function testToolServiceStripsAndValidatesMaxBytes(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $tools = new ToolService(
            new ProjectScanService($pdo, self::repositoryRoot(), [self::repositoryRoot() . '/tests/Fixtures/mixed']),
            ArchitectureQueryService::forDatabase($pdo),
            new DatabaseMaintenanceService($pdo, ':memory:'),
            new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner()),
        );
        $result = $tools->call('architecture_summary', ['project_id' => $ids['project'], 'max_bytes' => 4000]);
        assertSame(true, $result->meta['result_bytes'] <= 4000);
        assertThrows(fn() => $tools->call('architecture_summary', ['project_id' => $ids['project'], 'max_bytes' => 10]), InvalidArgumentException::class);
        // Context accepts the same byte option.
        assertSame($ids['project'], $tools->call('architecture_context', ['project_id' => $ids['project'], 'task_description' => 'checkout billing', 'max_bytes' => 5000])->projectId);
    }
}
