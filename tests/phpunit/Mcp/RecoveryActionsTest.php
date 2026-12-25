<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Mcp;

use Knossos\Maintenance\DatabaseMaintenanceService;
use Knossos\Mcp\NextStepPlanner;
use Knossos\Mcp\ResultEnricher;
use Knossos\Mcp\ToolArgumentSpec;
use Knossos\Mcp\ToolService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\RequestBudget;
use Knossos\Query\StalenessProbe;
use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\CountingDriftOracle;
use PHPUnit\Framework\Attributes\DataProvider;

final class RecoveryActionsTest extends KnossosTestCase
{
    /** @return iterable<string, array{string, Answer, array<string, mixed>, string, string, string|null}> */
    public static function cases(): iterable
    {
        $scope = ['working_tree' => true, 'base_ref' => 'main', 'min_confidence' => 'certain', 'edge_kinds' => ['calls'], 'refresh_if_stale' => false];
        $timeout = Answer::inconclusive('time_limit');
        $depth = Answer::partial('depth_horizon');
        yield 'invalid review' => ['review_diff', $timeout, ['files' => ['A.php'], 'base_ref' => 'main'], 'unverified', 'input', null];
        yield 'oversized full health page' => ['architecture_health', $timeout, ['candidate_limit' => 101], 'unverified', 'input', null];
        yield 'matching candidate and parent caps' => ['architecture_health', $timeout, ['candidates_only' => true, 'timeout_ms' => 5000], 'fresh', 'guidance', null];
        yield 'empty context' => ['architecture_context', $timeout, [], 'unverified', 'input', null];
        yield 'context with task' => ['architecture_context', $timeout, ['task_description' => 'A', 'timeout_ms' => 4999, 'max_bytes' => 9000], 'unverified', 'query', 'timeout_ms'];
        yield 'timeout maximum' => ['test_impact', $timeout, $scope + ['timeout_ms' => 5000], 'fresh', 'guidance', null];
        yield 'timeout' => ['test_impact', $timeout, $scope + ['timeout_ms' => 4999], 'fresh', 'query', 'timeout_ms'];
        yield 'ambiguous symbol' => ['impact_analysis', Answer::inconclusive('ambiguous_target'), ['symbol' => 'run'], 'fresh', 'input', null];
        yield 'denied root' => ['test_impact', $timeout, $scope, 'denied', 'guidance', null];
        yield 'stale opt-out' => ['test_impact', Answer::complete(), $scope, 'stale', 'refresh', null];
        yield 'missing graph' => ['test_impact', Answer::inconclusive('missing_graph'), $scope, 'missing', 'refresh', null];
        yield 'missing path' => ['test_impact', Answer::inconclusive('unresolved_files'), ['files' => ['a.php']], 'fresh', 'input', null];
        yield 'depth cap' => ['test_impact', $depth, $scope + ['max_depth' => 12], 'fresh', 'guidance', null];
        yield 'depth retry' => ['test_impact', $depth, $scope + ['max_depth' => 11], 'fresh', 'query', 'max_depth'];
        yield 'impact depth retry' => ['impact_analysis', $depth, ['symbol' => 'A', 'max_depth' => 7, 'refresh_if_stale' => true], 'fresh', 'query', 'max_depth'];
    }

    /** @param array<string, mixed> $args */
    #[DataProvider('cases')]
    public function testSuggestedActionPreservesScope(string $tool, Answer $answer, array $args, string $state, string $kind, ?string $key): void
    {
        $freshness = $state === 'denied' ? ['state' => 'stale', 'reason' => 'root_denied'] : ['state' => $state];
        $result = new ResultEnvelope('p', $state === 'missing' ? '' : 's', 'summary', [], staleness: $freshness, answer: $answer);
        $args += ['project_id' => 'p'];
        $before = serialize([$result, $args]);
        $steps = (new NextStepPlanner())->plan($tool, $result, $args);
        self::assertSame($before, serialize([$result, $args]));
        self::assertCount(1, $steps);
        self::assertSame($steps, $result->with(nextSteps: $steps)->jsonSerialize()['actions']);
        [$action] = $steps;
        self::assertSame($kind, $action['kind']);
        self::assertNotEmpty($action['why']);
        if ($key === null) {
            self::assertArrayNotHasKey('tool', $action);
            self::assertArrayNotHasKey('command', $action);
            self::assertSame($args, $action['args']);
            return;
        }
        self::assertSame($tool, $action['tool']);
        $args[$key] = ToolArgumentSpec::for($tool)->range($key)['maximum'];
        self::assertSame($args, $action['args']);
    }

    public function testTimeoutBeforeDispatchStillOffersRetry(): void
    {
        $result = RequestBudget::start(1, static fn(): int => 0)->exhausted('p');
        $args = ['project_id' => 'p', 'files' => ['a.php'], 'refresh_if_stale' => false];
        $steps = (new NextStepPlanner())->plan('test_impact', $result, $args);
        self::assertCount(1, $steps);
        self::assertSame('query', $steps[0]['kind']);
        self::assertGreaterThan(1, $steps[0]['args']['timeout_ms']);
        self::assertSame($args, array_intersect_key($steps[0]['args'], $args));
    }

    public function testEnrichmentOfDeniedRootDoesNotScanOrProposeAQuery(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $oracle = new CountingDriftOracle();
        $probe = new StalenessProbe($pdo, oracle: $oracle, rootAdmitted: static fn(): bool => false);
        $result = new ResultEnvelope($ids['project'], $ids['scan'], 'summary', ['component' => 'A'], answer: Answer::complete());
        $before = $pdo->query('SELECT total_changes()')->fetchColumn();
        $response = (new ResultEnricher($probe))->enrich($result, 'inspect_component', 'standard');
        self::assertSame(['guidance'], array_column($response->jsonSerialize()['actions'], 'kind'));
        self::assertSame(0, $oracle->calls);
        self::assertSame($before, $pdo->query('SELECT total_changes()')->fetchColumn());
    }

    public function testCandidateDeadlineStaysWithinTheOriginalParentBudget(): void
    {
        $scope = ['project_id' => 'p', 'timeout_ms' => 1000, 'candidate_timeout_ms' => 1, 'candidate_offset' => 25, 'refresh_if_stale' => false];
        $candidate = Answer::inconclusive('time_limit');
        foreach ([true, false] as $only) {
            $args = $scope + ['candidates_only' => $only];
            $data = $only ? ['dead_code_candidates' => []] : ['sections' => ['dead_code_candidates' => $candidate->jsonSerialize()]];
            $result = new ResultEnvelope('p', 's', 'summary', $data, answer: $candidate, bounds: $args);
            [$action] = (new NextStepPlanner())->plan('architecture_health', $result, $args);
            self::assertSame('query', $action['kind']);
            self::assertGreaterThan(1, $action['args']['candidate_timeout_ms']);
            self::assertLessThanOrEqual(1000, $action['args']['candidate_timeout_ms']);
            $args['candidate_timeout_ms'] = $action['args']['candidate_timeout_ms'];
            self::assertSame($args, $action['args']);
        }
    }

    public function testCandidateRetryCompletesOnRealToolWithTheSameResponseOptions(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $now = 0;
        $clock = static function () use (&$now): int {
            return $now += 2_000_000;
        };
        $tools = new ToolService(
            new ProjectScanService($pdo, self::repositoryRoot(), []),
            ArchitectureQueryService::forDatabase($pdo, $clock),
            new DatabaseMaintenanceService($pdo, ':memory:'),
            new ResultEnricher(new StalenessProbe($pdo)),
        );
        $args = ['project_id' => $ids['project'], 'candidates_only' => true, 'timeout_ms' => 1000, 'candidate_timeout_ms' => 1,
            'max_bytes' => 4500, 'response_profile' => 'full', 'refresh_if_stale' => false];
        $first = $tools->call('architecture_health', $args);
        self::assertSame(['time_limit'], $first->answer?->reasons);
        self::assertNotSame('', $first->snapshotId);
        $retry = $first->jsonSerialize()['actions'][0];
        self::assertSame('query', $retry['kind']);
        self::assertGreaterThan(1, $retry['args']['candidate_timeout_ms']);
        $args['candidate_timeout_ms'] = $retry['args']['candidate_timeout_ms'];
        self::assertEquals($args, $retry['args']);
        self::assertSame('complete', $tools->call($retry['tool'], $retry['args'])->answer?->state);
    }

    public function testExpiredAdmissionRaisesParentBeforeCandidateSearchStarts(): void
    {
        $result = RequestBudget::start(1, static fn(): int => 0)->exhausted('p');
        $args = ['timeout_ms' => 1, 'candidates_only' => true, 'candidate_timeout_ms' => 1];
        [$action] = (new NextStepPlanner())->plan('architecture_health', $result, $args);
        self::assertGreaterThan(1, $action['args']['timeout_ms']);
        self::assertSame(1, $action['args']['candidate_timeout_ms']);
    }

    public function testInvalidOrMutatingCallsCannotBecomeRetries(): void
    {
        $result = RequestBudget::start(1, static fn(): int => 0)->exhausted('p');
        foreach ([['unknown', []], ['scan_project', ['path' => '.']], ['impact_analysis', []], ['test_impact', []], ['test_impact', ['files' => ['a.php'], 'limit' => 101]], ['test_impact', ['files' => ['a.php'], 'other' => 1]]] as [$tool, $args]) {
            $steps = (new NextStepPlanner())->plan($tool, $result, $args);
            self::assertNotContains('query', array_column($steps, 'kind'));
        }
    }
}
