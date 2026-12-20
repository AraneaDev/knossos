<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Mcp;

use Knossos\Mcp\NextStepPlanner;
use Knossos\Mcp\ResultEnricher;
use Knossos\Mcp\ToolArgumentSpec;
use Knossos\Query\RequestBudget;
use Knossos\Query\StalenessProbe;
use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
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
        $response = (new ResultEnricher($probe))->enrich($result, 'inspect_component', 'compact');
        self::assertSame(['guidance'], array_column($response->jsonSerialize()['actions'], 'kind'));
        self::assertSame(0, $oracle->calls);
        self::assertSame($before, $pdo->query('SELECT total_changes()')->fetchColumn());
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
