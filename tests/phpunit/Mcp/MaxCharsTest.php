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
        $result = $tools->call('test_impact', ['project_id' => $ids['project'], 'files' => $files, 'max_chars' => 4000, 'refresh_if_stale' => false])->jsonSerialize();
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
            $args = ['project_id' => 'p', 'files' => $files, 'timeout_ms' => 1, 'max_chars' => $limit,
                'verbosity' => 'full', 'refresh_if_stale' => false, 'min_confidence' => 'certain', 'edge_kinds' => ['calls']];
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
        $result = $enricher->enrich($envelope, 'search_architecture', 'compact', 4000);
        assertSame(true, $result->truncated);
        assertSame(true, strlen((string) json_encode($result->jsonSerialize(), JSON_UNESCAPED_SLASHES)) <= 4000);
        assertSame(true, $result->meta['dropped_items']['components'] > 0);
        assertSame(4000, $result->meta['max_chars']);
        // Determinism: same input, same output.
        assertSame($result->jsonSerialize(), $enricher->enrich($envelope, 'search_architecture', 'compact', 4000)->jsonSerialize());
        // No budget: untouched.
        assertSame(100, count($enricher->enrich($envelope, 'search_architecture', 'compact')->data['components']));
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

        $roomy = $enricher->enrich($envelope, 'architecture_health', 'compact', 6000);
        assertSame(30, count($roomy->data['dead_code_candidates']));
        assertSame(70, $roomy->data['pagination']['next_offset']);
        assertSame(false, isset($roomy->meta['dropped_items']['dead_code_candidates']));

        $tight = $enricher->enrich($envelope, 'architecture_health', 'compact', 2500);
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
        $result = $enricher->enrich($envelope, 'review_diff', 'compact', 4000);
        assertSame(true, $result->truncated);
        assertSame(true, strlen((string) json_encode($result->jsonSerialize(), JSON_UNESCAPED_SLASHES)) <= 4000);
        assertSame(true, ($result->meta['dropped_items']['change.direct_components'] ?? 0) > 0);
        assertSame(true, ($result->meta['dropped_items']['change.impacted_components'] ?? 0) > 0);
        assertSame(false, in_array('The max_chars budget could not be fully met by trimming result lists.', $result->warnings, true));
        // Determinism: same input, same output.
        assertSame($result->jsonSerialize(), $enricher->enrich($envelope, 'review_diff', 'compact', 4000)->jsonSerialize());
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
        $result = $enricher->enrich($envelope, 'impact_analysis', 'compact', 4000);
        assertSame(true, strlen((string) json_encode($result->jsonSerialize(), JSON_UNESCAPED_SLASHES)) <= 4000);
        assertSame(true, ($result->meta['dropped_items']['entry_points.0.roles'] ?? 0) > 0);
        assertSame(false, in_array('The max_chars budget could not be fully met by trimming result lists.', $result->warnings, true));
    }

    #[Group('mcp')]
    public function testEnricherTrimsEvidenceListToFitBudget(): void
    {
        $pdo = $this->freshTestDatabase();
        $enricher = new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner());
        $evidence = array_map(static fn(int $i): array => ['path' => 'src/File' . $i . '.php', 'padding' => str_repeat('e', 200)], range(1, 100));
        // full verbosity keeps the evidence intact, so the budget must be met by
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
        $result = $enricher->enrich($envelope, 'search_architecture', 'compact', 4000);
        assertSame(0, count($result->data['items']));
        assertSame(true, ($result->meta['dropped_items']['items'] ?? 0) > 0);
        assertSame(false, in_array('The max_chars budget could not be fully met by trimming result lists.', $result->warnings, true));
    }

    #[Group('mcp')]
    public function testEnricherSurfacesUnmetBudgetWhenNoListIsTrimmable(): void
    {
        $pdo = $this->freshTestDatabase();
        $enricher = new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner());
        $envelope = new ResultEnvelope('project_x', 'scan_x', 'ok', ['bounds' => ['limit' => 100, 'blob' => str_repeat('y', 6000)]]);
        $result = $enricher->enrich($envelope, 'search_architecture', 'compact', 4000);
        assertSame(true, in_array('The max_chars budget could not be fully met by trimming result lists.', $result->warnings, true));
        assertSame(4000, $result->meta['max_chars']);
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

        $result = $enricher->enrich($envelope, 'dependency_cycles', 'compact', 4000);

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

        $result = $enricher->enrich($envelope, 'inspect_component', 'compact', 4000);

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

        $result = $enricher->enrich($envelope, 'list_usages', 'compact', 4000);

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
    public function testAToolCallWithoutMaxCharsIsStillBudgeted(): void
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

        $usages = ['project_id' => $ids['project'], 'symbol' => 'App\\Checkout', 'limit' => 400, 'verbosity' => 'full'];
        $result = $tools->call('list_usages', $usages);

        assertSame(true, $result->meta['result_bytes'] <= 30_000);
        assertSame(30_000, $result->meta['max_chars']);
        $wire = $result->jsonSerialize();
        assertSame('complete', $wire['answer']['state']);
        assertSame(['found' => 400, 'shown' => count($wire['data']['usages']), 'more' => true], $wire['presentation']['usages']);
        assertSame(strlen(json_encode($wire, \Knossos\Mcp\JsonRpc::WIRE_FLAGS)), $wire['meta']['result_bytes']);
        assertSame(true, $result->truncated);
        // An explicit budget still wins: raising it returns what the default trimmed.
        $wider = $tools->call('list_usages', $usages + ['max_chars' => 100_000]);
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

        $result = $enricher->enrich($envelope, 'search_architecture', 'compact', 4000);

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

        $result = $enricher->enrich($envelope, 'search_architecture', 'compact', 30_000);

        assertSame(
            strlen((string) json_encode($result->jsonSerialize(), JSON_UNESCAPED_SLASHES)),
            $result->meta['result_bytes'],
        );
    }

    #[Group('mcp')]
    public function testToolServiceStripsAndValidatesMaxChars(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $tools = new ToolService(
            new ProjectScanService($pdo, self::repositoryRoot(), [self::repositoryRoot() . '/tests/Fixtures/mixed']),
            ArchitectureQueryService::forDatabase($pdo),
            new DatabaseMaintenanceService($pdo, ':memory:'),
            new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner()),
        );
        $result = $tools->call('architecture_summary', ['project_id' => $ids['project'], 'max_chars' => 4000]);
        assertSame(true, $result->meta['result_bytes'] <= 4000);
        assertThrows(fn() => $tools->call('architecture_summary', ['project_id' => $ids['project'], 'max_chars' => 10]), InvalidArgumentException::class);
        // architecture_context keeps its own max_chars semantics (handler validates).
        assertSame($ids['project'], $tools->call('architecture_context', ['project_id' => $ids['project'], 'task_description' => 'checkout billing', 'max_chars' => 5000])->projectId);
    }
}
