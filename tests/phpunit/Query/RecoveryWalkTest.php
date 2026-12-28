<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Cancellation\CancellationToken;
use Knossos\Cancellation\ScanCancelledException;
use Knossos\Git\HistoryIndex;
use Knossos\Maintenance\DatabaseMaintenanceService;
use Knossos\Mcp\ResultEnricher;
use Knossos\Mcp\ToolService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\Direction;
use Knossos\Query\EdgeWalk;
use Knossos\Query\ReportableComponent;
use Knossos\Query\RequestBudget;
use Knossos\Query\StalenessProbe;
use Knossos\Query\StandInExpansion;
use Knossos\Query\TestReachSearch;
use Knossos\Query\UnseenDispatch;
use Knossos\Scan\ProjectScanService;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\Group;

#[Group('query')]
final class RecoveryWalkTest extends KnossosTestCase
{
    public function testSelectedRouteCarriesTheWeakestLink(): void
    {
        [$pdo, $project] = $this->graph();
        $result = ArchitectureQueryService::forDatabase($pdo)->services()->changeQueries->testImpact($project, ['src/Checkout.php'], edgeKinds: ['calls']);
        self::assertSame(['Direct.php', 'Deep.php', 'Weak.php'], array_column($result->data['test_files'], 'path'));
        self::assertSame(['probable', 'probable', 'possible'], array_column($result->data['test_files'], 'path_confidence'));
        self::assertSame([1, 2, 1], array_column($result->data['test_files'], 'distance'));
    }

    public function testPublicReportsRetainEvidenceWithoutReadsAfterExpiry(): void
    {
        $readsAfter = [];
        foreach (['rings', 'tests', 'change'] as $report) {
            [$pdo, $project, $reads, $checkout] = $this->graph();
            $clock = static fn(): int => $reads->count === 0 ? 0 : 100_000_000;
            $queries = ArchitectureQueryService::forDatabase($pdo, $clock, historyIndex: new HistoryIndex(null, []))->services()->forRequest(RequestBudget::start(100, $clock));
            $result = match ($report) {
                'rings' => $queries->impactAnalysis($project, $checkout, edgeKinds: ['calls'], minConfidence: 'probable', rings: true, byFile: false),
                'tests' => $queries->services()->changeQueries->testImpact($project, ['src/Checkout.php'], edgeKinds: ['calls'], minConfidence: 'probable'),
                'change' => $queries->services()->changeQueries->changeImpact($project, $checkout, 30, 50, 4, 10, ['calls'], 'probable', 100),
            };
            self::assertSame('partial', $result->answer?->state);
            self::assertSame(1, $reads->count);
            match ($report) {
                'rings' => self::assertSame(1, $result->data['rings'][0]['tests']),
                'tests' => self::assertSame([[
                    'path' => 'Direct.php', 'via' => ['Direct'], 'test' => 'Direct', 'reason_code' => 'structural',
                    'distance' => 1, 'path_confidence' => 'probable', 'start_line' => 1, 'edge_kind' => 'calls', 'target_id' => $checkout,
                ]], $result->data['test_files']),
                'change' => self::assertSame(['src/Checkout.php', 'Direct.php'], array_column($result->data['risk_ranking'], 'relative_path')),
            };
            if ($report === 'change') {
                self::assertSame([null, null], array_column($result->data['risk_ranking'], 'fan_in'));
            }
            $readsAfter[$report] = $reads->afterEdge;
        }
        self::assertSame(['rings' => [], 'tests' => [], 'change' => []], $readsAfter);
    }

    public function testStandaloneChangeImpactSharesTheBudgetWithItsWalk(): void
    {
        [$pdo, $project, $reads, $checkout] = $this->graph();
        $clock = static fn(): int => $reads->count === 0 ? 0 : 101_000_000;
        $queries = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->changeQueries;
        $result = $queries->changeImpact($project, $checkout, 30, 50, 4, 10, ['calls'], 'probable', 100);
        self::assertSame('partial', $result->answer?->state);
        self::assertSame(['src/Checkout.php', 'Direct.php'], array_column($result->data['risk_ranking'], 'relative_path'));
        self::assertSame([null, null], array_column($result->data['risk_ranking'], 'fan_in'));
        self::assertSame([], $reads->afterEdge);
    }

    public function testRiskNeedsNoFurtherReadsWhenTheFanInCountUsesTheRemainingTime(): void
    {
        [$pdo, $project, $reads, $checkout] = $this->graph();
        $clock = static fn(): int => isset($reads->fanIn) ? 100_000_000 : 0;
        $queries = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->forRequest(RequestBudget::start(100, $clock));
        $result = $queries->services()->changeQueries->changeImpact($project, $checkout, 30, 50, 4, 10, ['calls'], 'probable', 100);
        self::assertGreaterThan(0, $result->data['risk_ranking'][0]['fan_in']);
        self::assertSame($reads->fanIn, $reads->total);
    }

    public function testChangeReachFetchesOnlyTheRemainingEdgeAllowance(): void
    {
        [$pdo, $project, $reads, $checkout] = $this->graph();
        $pdo->exec("WITH RECURSIVE copies(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM copies WHERE i<1001)
            INSERT INTO edges (id, project_id, kind, source_id, target_id, origin, confidence, owner_key, last_scan_id)
            SELECT 'copy-'||i, project_id, kind, source_id, target_id, origin, confidence, owner_key, last_scan_id
            FROM edges, copies WHERE kind='calls' AND confidence='probable'");
        $clock = static fn(): int => 0;
        $budget = RequestBudget::start(100, $clock);
        $budget->charge('edges', $budget->allowance('edges') - 1);
        $queries = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->forRequest($budget);
        $result = $queries->services()->impactQueries->changeReach($project, [['id' => $checkout, 'kind' => 'class']], 4, ['calls'], 'probable', $budget->deadline(100));
        self::assertSame(['edge_limit'], $result['truncation_reasons']);
        self::assertCount(1, $result['dependants']);
        self::assertSame([1], $reads->pages);

        // A capped impact page also debits the row that proves it overflowed.
        $budget = RequestBudget::start(100, static fn(): int => 91_000_000, 0);
        $budget->charge('edges', $budget->allowance('edges') - 501);
        $queries = ArchitectureQueryService::forDatabase($pdo, static fn(): int => 91_000_000)->services()->forRequest($budget);
        $queries->impactAnalysis($project, $checkout, edgeKinds: ['calls'], minConfidence: 'probable', byFile: false);
        self::assertSame(0, $budget->allowance('edges'));
    }

    /** @return array{PDO, string, object, string, string} */
    private function propertyGraph(): array
    {
        [$pdo, $project, $reads, $checkout] = $this->graph();
        $property = StableId::symbol($project, 'php', 'class', 'Weak');
        $pdo->prepare("UPDATE nodes SET kind='property' WHERE id=?")->execute([$property]);
        $pdo->prepare("UPDATE edges SET kind='contains', source_id=?, target_id=? WHERE source_id=? AND kind='calls'")->execute([$checkout, $property, $property]);
        $pdo->prepare("UPDATE edges SET confidence='certain' WHERE target_id=? AND kind='calls'")->execute([$checkout]);
        return [$pdo, $project, $reads, $checkout, $property];
    }

    public function testImpactFiltersInferredOwnerCallsAtTheirEffectiveConfidence(): void
    {
        [$pdo, $project, , $checkout, $property] = $this->propertyGraph();
        $queries = ArchitectureQueryService::forDatabase($pdo);
        foreach ([[$checkout, 'certain', ['certain', 'certain']], [$property, 'probable', ['probable', 'probable']], [$property, 'certain', []]] as [$target, $minimum, $expected]) {
            $result = $queries->impactAnalysis($project, $target, edgeKinds: ['calls'], minConfidence: $minimum, byFile: false);
            self::assertSame($expected, array_column($result->data['dependants'], 'path_confidence'));
        }
    }

    public function testTestReachFiltersInferredOwnerCallsAndTheirHorizon(): void
    {
        [$pdo, $project, , $checkout, $property] = $this->propertyGraph();
        $search = new TestReachSearch($pdo, static fn(): int => 0);
        $direct = StableId::symbol($project, 'php', 'class', 'Direct');
        $deep = StableId::symbol($project, 'php', 'class', 'Deep');
        self::assertSame([$direct => 1, $deep => 2], $search->search($project, [$checkout], 4, ['calls'], 3, 100)['tests']);
        self::assertSame([$property => 0], $search->search($project, [$property], 4, ['calls'], 3, 100)['tests']);
        self::assertFalse($search->search($project, [$property], 0, ['calls'], 3, 100)['depth_horizon']);
        $result = $search->search($project, [$property], 4, ['calls'], 2, 100);
        self::assertSame([$property => 0, $direct => 1, $deep => 2], $result['tests']);
        self::assertSame(['probable', 'probable'], array_column($result['support'], 'path_confidence'));
    }

    public function testCertainConstructionKeepsItsConfidenceThroughTheClass(): void
    {
        [$pdo, $project, , $checkout, $constructor] = $this->propertyGraph();
        $pdo->prepare("UPDATE nodes SET kind='method', display_name='__construct' WHERE id=?")->execute([$constructor]);
        $pdo->prepare("UPDATE edges SET kind='references' WHERE target_id=? AND kind='constructs'")->execute([$constructor]);
        $pdo->prepare("UPDATE edges SET kind='constructs' WHERE target_id=? AND kind='calls'")->execute([$checkout]);
        $impact = ArchitectureQueryService::forDatabase($pdo)->impactAnalysis($project, $constructor, maxDepth: 1, edgeKinds: ['constructs'], minConfidence: 'certain', byFile: false);
        self::assertSame(['certain'], array_column($impact->data['dependants'], 'path_confidence'));
        $result = (new TestReachSearch($pdo, static fn(): int => 0))->search($project, [$constructor], 4, ['constructs'], 3, 100);
        self::assertSame(['certain'], array_column($result['support'], 'path_confidence'));
    }

    /** @return array{PDO, string, string, string} */
    private function sharedOwnerGraph(): array
    {
        [$pdo, $project, , $checkout, $property] = $this->propertyGraph();
        $constructor = StableId::symbol($project, 'php', 'class', 'Excluded');
        $pdo->prepare("UPDATE nodes SET kind='method', display_name='__construct' WHERE id=?")->execute([$constructor]);
        $pdo->prepare("UPDATE edges SET kind='contains', source_id=?, target_id=? WHERE source_id=? AND kind='references'")->execute([$checkout, $constructor, $constructor]);
        $pdo->prepare("UPDATE edges SET kind='constructs' WHERE source_id=? AND kind='launches'")->execute([StableId::symbol($project, 'php', 'class', 'Launch')]);
        return [$pdo, $project, $property, $constructor];
    }

    public function testSharedOwnerOnlyPreservesCertaintyForConstruction(): void
    {
        [$pdo, $project, $property, $constructor] = $this->sharedOwnerGraph();
        $result = (new TestReachSearch($pdo, static fn(): int => 0))->search($project, [$property, $constructor], 1, ['constructs', 'calls'], 2, 100);
        self::assertSame('certain', $result['support'][StableId::symbol($project, 'php', 'class', 'Launch')]['path_confidence']);
        self::assertSame('probable', $result['support'][StableId::symbol($project, 'php', 'class', 'Direct')]['path_confidence']);
    }

    public function testStructuralPropertyDoesNotBorrowCertaintyFromAWiredConstructor(): void
    {
        [$pdo, $project, $property, $constructor] = $this->sharedOwnerGraph();
        $id = static fn(string $name): string => StableId::symbol($project, 'php', 'class', $name);
        // Direct is reached by Deep and the composition root. Each leads to one member.
        $this->addCall($pdo, $property, $id('Deep'));
        $this->addCall($pdo, $constructor, $id('Root'));
        $result = (new TestReachSearch($pdo, static fn(): int => 0))->search($project, [$id('Direct')], 3, ['constructs', 'calls'], 2, 100);
        self::assertSame('wiring', $result['support'][$constructor]['reason_code']);
        self::assertSame('structural', $result['support'][$property]['reason_code']);
        self::assertSame('structural', $result['support'][$id('Launch')]['reason_code']);
        self::assertSame('probable', $result['support'][$id('Launch')]['path_confidence']);
    }

    public function testEarlierConstructionReadLeavesOrdinaryOwnerCallsAvailable(): void
    {
        [$pdo, $project, $property, $constructor] = $this->sharedOwnerGraph();
        $this->addCall($pdo, $property, $constructor);
        $result = (new TestReachSearch($pdo, static fn(): int => 0))->search($project, [$constructor], 2, ['constructs', 'calls'], 2, 100);
        self::assertSame(1, $result['tests'][$property]);
        $direct = StableId::symbol($project, 'php', 'class', 'Direct');
        self::assertSame(2, $result['tests'][$direct] ?? null);
        self::assertSame('probable', $result['support'][$direct]['path_confidence']);
    }

    private function addCall(PDO $pdo, string $source, string $target): void
    {
        $pdo->prepare("INSERT INTO edges (id, project_id, kind, source_id, target_id, origin, confidence, owner_key, last_scan_id)
            SELECT ?, project_id, 'calls', ?, ?, origin, 'certain', owner_key, last_scan_id FROM edges LIMIT 1")
            ->execute(["call-$source-$target", $source, $target]);
    }

    public function testLateRecoveryCannotReadThroughAPropertyOwner(): void
    {
        foreach ([2, 3] as $minimumRank) {
            [$pdo, $project, $reads, , $property] = $this->propertyGraph();
            $clock = static fn(): int => isset($reads->roots) ? 91_000_000 : 0;
            $budget = RequestBudget::start(100, $clock);
            $result = (new TestReachSearch($pdo, $clock))->search($project, [$property], 4, ['calls'], $minimumRank, $budget->deadline(100), budget: $budget);
            self::assertSame('direct_only', $result['recovery']['strategy']);
            self::assertSame([$property => 0], $result['tests']);
        }
    }

    public function testRustTraitLookupCannotDisplaceTheDirectPage(): void
    {
        [$pdo, $project, $reads, $checkout] = $this->graph();
        $pdo->prepare("UPDATE nodes SET language = 'rust', kind = 'method', canonical_name = ?, attributes_json = ? WHERE id = ?")
            ->execute(['crate::Calls::<impl Visit>::visit', '{"impl_trait":"Visit"}', $checkout]);
        $clock = static fn(): int => isset($reads->traitLookup) ? 100_000_000 : 0;
        $budget = RequestBudget::start(100, $clock);
        $result = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->forRequest($budget)
            ->services()->impactQueries->impactAnalysis($project, $checkout, edgeKinds: ['calls'], minConfidence: 'probable', byFile: false);
        self::assertSame('partial', $result->answer?->state);
        self::assertSame(['Direct'], array_column(array_column($result->data['dependants'], 'node'), 'display_name'));
        self::assertSame(1, $reads->count);
        self::assertSame($reads->traitLookup, $reads->total);
    }

    public function testAnonymousOverrideStopsBeforeReadingSupertypes(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $owner = 'php:file:src/Checkout.php';
        $pdo->prepare("UPDATE nodes SET canonical_name = '{anonymous}@1' WHERE id = ?")->execute([$ids['checkout']]);
        $pdo->prepare("UPDATE nodes SET origin = 'derived' WHERE id = ?")->execute([$ids['invoice']]);
        $method = StableId::symbol($project, 'php', 'method', '{anonymous}@1::visit');
        $repository->saveNode($method, $project, 'php', 'method', '{anonymous}@1::visit', 'visit', null, $ids['file'], 1, 1, 'ast', 'certain', ['overrides' => true], $owner, $ids['scan']);
        foreach (['contains' => $method, 'extends' => $ids['invoice']] as $kind => $target) {
            $id = StableId::edge($project, $kind, $ids['checkout'], $target, 'reach');
            $repository->saveEdge($id, $project, $kind, $ids['checkout'], $target, $ids['file'], 1, 1, 'ast', 'certain', [], $owner, $ids['scan']);
        }
        $repository->completeScan($project, $ids['scan']);
        $reads = (object) ['count' => 0, 'total' => 0, 'afterEdge' => []];
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecoveryReadCounter::class, [$reads]]);
        $budget = RequestBudget::start(100, static fn(): int => isset($reads->overrideLookup) ? 100_000_000 : 0);
        $dispatch = new UnseenDispatch($pdo);
        self::assertSame([], $dispatch->ofMethods($project, [$method], $budget));
        self::assertSame($reads->overrideLookup, $reads->total);
        self::assertSame([$method => [$ids['checkout']]], $dispatch->ofMethods($project, [$method]));
    }

    public function testImpactKeepsTheCompletedPageWhenTimeRunsOut(): void
    {
        foreach ([0, 91_000_000] as $initial) {
            [$pdo, $project, $reads, $checkout] = $this->graph();
            $clock = static fn(): int => $reads->count === 0 ? $initial : 100_000_000;
            $budget = RequestBudget::start(100, $clock, 0);
            $result = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->forRequest($budget)
                ->services()->impactQueries->impactAnalysis($project, $checkout, edgeKinds: ['calls'], minConfidence: 'probable', byFile: false);
            self::assertSame('partial', $result->answer?->state);
            self::assertSame(['Direct'], array_column(array_column($result->data['dependants'], 'node'), 'display_name'));
            self::assertSame($initial === 0 ? null : 1, $result->data['recovery']['recovered_dependants'] ?? null);
            self::assertSame(1, $reads->count);
            self::assertSame([], $reads->afterEdge);
        }
    }

    public function testNoClassificationReadAfterEdgeExpiry(): void
    {
        [$pdo, $project, $reads, $checkout] = $this->graph();
        $clock = static fn(): int => $reads->count === 0 ? 0 : 100_000_000;
        $budget = RequestBudget::start(100, $clock);
        $result = (new TestReachSearch($pdo, $clock))->search($project, [$checkout], 4, ['calls'], 2, $budget->deadline(100), budget: $budget);
        self::assertSame([StableId::symbol($project, 'php', 'class', 'Direct') => 1], $result['tests']);
        self::assertSame(['time_limit'], $result['truncation_reasons']);
        self::assertSame([], $reads->afterEdge);
    }

    public function testStandInExpansionStopsAtTheFirstExpiredChunk(): void
    {
        [$pdo, $project, $reads, $checkout] = $this->graph();
        $clock = static fn(): int => $reads->total === 0 ? 0 : 100_000_000;
        $budget = RequestBudget::start(100, $clock);
        $ids = [$checkout, ...array_map('strval', range(1, 600))];
        StandInExpansion::of($pdo, $project, $ids, ['constructs'], $budget);
        self::assertSame(1, $reads->total);
    }

    public function testInheritanceExpansionChargesTheParentAllowance(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $method = StableId::symbol($project, 'php', 'method', 'Checkout::run');
        $owner = 'php:file:src/Checkout.php';
        $repository->saveNode($method, $project, 'php', 'method', 'Checkout::run', 'run', null, $ids['file'], 1, 1, 'ast', 'certain', [], $owner, $ids['scan']);
        foreach (['contains' => $method, 'extends' => $ids['invoice']] as $kind => $target) {
            $id = StableId::edge($project, $kind, $ids['checkout'], $target, 'reach');
            $repository->saveEdge($id, $project, $kind, $ids['checkout'], $target, $ids['file'], 1, 1, 'ast', 'certain', [], $owner, $ids['scan']);
        }
        $repository->completeScan($project, $ids['scan']);
        $reads = (object) ['count' => 0, 'total' => 0, 'afterEdge' => []];
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecoveryReadCounter::class, [$reads]]);
        $budget = RequestBudget::start(100, static fn(): int => 0);
        $budget->charge('edges', $budget->allowance('edges') - 1);
        StandInExpansion::of($pdo, $project, [$method], ['calls'], $budget);
        self::assertSame(0, $budget->allowance('edges'));
        self::assertSame(2, $reads->total, 'Only the method owner and its first ancestor page fit.');
    }

    public function testDirectRecoveryDoesNotSpendItsWindowExpandingStandIns(): void
    {
        [$pdo, $project, $reads, $checkout] = $this->graph();
        $clock = static fn(): int => $reads->total > 2 ? 100_000_000 : 91_000_000;
        $budget = RequestBudget::start(100, $clock, 0);
        $result = (new TestReachSearch($pdo, $clock))->search($project, [$checkout], 4, ['calls'], 2, $budget->deadline(100), budget: $budget);
        self::assertSame([StableId::symbol($project, 'php', 'class', 'Direct') => 1], $result['tests']);
        self::assertSame(1, $reads->count);
    }

    public function testOnlyOneDirectFallback(): void
    {
        [$pdo, $project, $reads] = $this->graph();
        $clock = static fn(): int => 91_000_000;
        $budget = RequestBudget::start(100, $clock, 0);
        $queries = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->forRequest($budget);
        $result = $queries->services()->changeQueries->testImpact($project, ['src/Checkout.php'], edgeKinds: ['calls', 'launches'], minConfidence: 'probable');
        self::assertSame(['Launch.php', 'Direct.php'], array_column($result->data['test_files'], 'path'));
        self::assertSame([0, 1], array_column($result->data['test_files'], 'distance'));
        self::assertSame('partial', $result->answer?->state);
        self::assertSame(['strategy' => 'direct_only', 'recovered_tests' => 2, 'remaining_reasons' => ['time_limit']], $result->data['recovery']);
        self::assertSame(1, $reads->count);
        self::assertFalse($budget->claimFallback());
        $again = $queries->services()->changeQueries->testImpact($project, ['src/Checkout.php']);
        self::assertSame('inconclusive', $again->answer?->state);
        self::assertSame(1, $reads->count);
    }

    public function testLaunchContinuationKeepsWiringAndCompletedChunk(): void
    {
        [$pdo, $project, $reads] = $this->graph();
        $clock = static fn(): int => $reads->count > 0 ? 91_000_000 : 0;
        $budget = RequestBudget::start(100, $clock);
        $result = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->forRequest($budget)
            ->services()->changeQueries->testImpact($project, ['src/Checkout.php'], edgeKinds: ['calls', 'launches'], minConfidence: 'probable');
        self::assertSame(['Launch.php', 'Direct.php'], array_column($result->data['test_files'], 'path'));
        self::assertSame(['Wired.php'], array_column($result->data['test_files_via_wiring'], 'path'));
        self::assertSame(2, $reads->count);
        self::assertSame(1, $result->data['recovery']['recovered_tests']);
        self::assertSame('partial', $result->answer?->state);
    }

    public function testSpentAndCompleteDoNotRetry(): void
    {
        foreach ([0, 1, PHP_INT_MAX] as $stop) {
            [$pdo, $project, $reads] = $this->graph();
            $clock = static fn(): int => $reads->count >= $stop ? 100_000_000 : 0;
            $budget = RequestBudget::start(100, $clock, 0);
            $result = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->forRequest($budget)
                ->services()->changeQueries->testImpact($project, ['src/Checkout.php'], edgeKinds: ['calls'], minConfidence: 'probable');
            self::assertSame(['inconclusive', 'partial', 'complete'][min($stop, 2)], $result->answer?->state);
            self::assertSame(min($stop, 3), $reads->count);
            self::assertArrayNotHasKey('recovery', $result->data);
            self::assertSame(array_slice(['Direct.php', 'Deep.php'], 0, min($stop, 2)), array_column($result->data['test_files'], 'path'));
            if ($stop === PHP_INT_MAX) {
                self::assertTrue($budget->claimFallback());
            }
        }
    }

    public function testImpactKeepsTheOriginalHopAndFilter(): void
    {
        [$pdo, $project, $reads] = $this->graph();
        $clock = static fn(): int => 91_000_000;
        $budget = RequestBudget::start(100, $clock, 0);
        $result = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->forRequest($budget)
            ->services()->changeQueries->changedFilesImpact($project, ['src/Checkout.php'], edgeKinds: ['calls'], minConfidence: 'probable');
        self::assertSame('partial', $result->answer?->state);
        self::assertSame(1, $reads->count);
        self::assertSame(['strategy' => 'direct_only', 'recovered_dependants' => 1, 'remaining_reasons' => ['time_limit']], $result->data['recovery']);
        self::assertSame('Direct', $result->data['impacted_components'][0]['node']['display_name']);
        self::assertSame('probable', $result->data['impacted_components'][0]['path_confidence']);
        self::assertSame('calls', $result->data['impacted_components'][0]['via']['kind']);
        self::assertFalse($budget->claimFallback());
    }

    public function testFallbackContinuesFromNextComponent(): void
    {
        [$pdo, $project, $reads] = $this->graph();
        $clock = static fn(): int => $reads->count === 0 ? 0 : 91_000_000;
        $budget = RequestBudget::start(100, $clock);
        $result = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->forRequest($budget)
            ->services()->changeQueries->changedFilesImpact($project, ['src/Checkout.php'], edgeKinds: ['calls'], minConfidence: 'probable');
        self::assertSame(['Checkout', 'Direct'], array_column(array_column($result->data['impacted_components'], 'node'), 'display_name'));
        self::assertSame(2, $reads->count);
        self::assertSame(1, $result->data['recovery']['recovered_dependants']);
        self::assertSame('partial', $result->answer?->state);
    }

    public function testDirectComponentsPrecedeDeeperWork(): void
    {
        [$pdo, $project, $reads] = $this->graph();
        $clock = static fn(): int => 0;
        $budget = RequestBudget::start(100, $clock);
        $budget->charge('nodes', $budget->allowance('nodes') - 2);
        $result = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->forRequest($budget)
            ->services()->changeQueries->changedFilesImpact($project, ['src/Checkout.php'], edgeKinds: ['calls'], minConfidence: 'probable');
        self::assertSame(['Checkout', 'Direct'], array_column(array_column($result->data['impacted_components'], 'node'), 'display_name'));
        self::assertSame(2, $reads->count);
        self::assertSame(['node_limit'], $result->answer?->reasons);
        self::assertArrayNotHasKey('recovery', $result->data);
    }

    public function testExhaustedCountersAndEmptyRecoveryAreInconclusive(): void
    {
        foreach (['nodes', 'edges', 'paths', null] as $counter) {
            [$pdo, $project, $reads] = $this->graph();
            $clock = static fn(): int => 91_000_000;
            $budget = RequestBudget::start(100, $clock, 0);
            if ($counter !== null) {
                $budget->charge($counter, $budget->allowance($counter));
            }
            $result = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->forRequest($budget)
                ->services()->changeQueries->changedFilesImpact($project, ['src/Checkout.php'], edgeKinds: ['imports']);
            self::assertSame('inconclusive', $result->answer?->state);
            self::assertSame($counter === null ? 1 : 0, $reads->count);
            self::assertSame($counter === null ? 0 : null, $result->data['recovery']['recovered_dependants'] ?? null);
        }
    }

    public function testEdgeWalkSavesTheAdmittedSubsetOfALargeFrontier(): void
    {
        [$pdo, $project, , $checkout] = $this->graph();
        $budget = RequestBudget::start(100, static fn(): int => 0);
        $budget->charge('nodes', $budget->allowance('nodes') - 1);
        $links = EdgeWalk::reach($pdo, $project, ['calls'], Direction::Incoming, [$checkout, 'unread'], 4, '', $budget);
        self::assertSame([$checkout], array_keys($links));
        self::assertSame(0, $budget->allowance('nodes'));
    }

    public function testCancellationBeforeClaimPreventsRead(): void
    {
        [$pdo, $project, $reads] = $this->graph();
        $now = 0;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $tools = new ToolService(
            new ProjectScanService($pdo, self::repositoryRoot(), [self::repositoryRoot() . '/tests/Fixtures/mixed']),
            ArchitectureQueryService::forDatabase($pdo, $clock),
            new DatabaseMaintenanceService($pdo, ':memory:'),
            new ResultEnricher(new StalenessProbe($pdo)),
        );
        $polls = 0;
        $token = new CancellationToken(static function () use (&$now, &$polls): bool {
            $now = 91_000_000;
            return ++$polls > 2;
        });
        try {
            $tools->call('impact_analysis', ['project_id' => $project, 'symbol' => 'App\Checkout', 'timeout_ms' => 100, 'refresh_if_stale' => false], $token);
            self::fail('Cancellation must propagate.');
        } catch (ScanCancelledException) {
            self::assertSame(0, $reads->count);
        }
    }

    public function testEdgeWalkStopsAtSharedAllowance(): void
    {
        [$pdo, $project, , $checkout] = $this->graph();
        $budget = RequestBudget::start(100, static fn(): int => 0);
        $budget->charge('edges', $budget->allowance('edges') - 1);
        $links = EdgeWalk::reach($pdo, $project, ['calls'], Direction::Incoming, [$checkout], 4, '', $budget);
        self::assertCount(1, $links[$checkout]);
        self::assertSame(0, $budget->allowance('edges'));
    }

    /** @return array{PDO, string, object{count: int, total: int, afterEdge: list<string>, traitLookup?: int}, string} */
    private function graph(): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $scan = $ids['scan'];
        $nodes = ['Checkout' => $ids['checkout']];
        foreach (['Direct', 'Deep', 'Excluded', 'Weak', 'Launch', 'Root', 'Wired'] as $name) {
            $file = StableId::file($project, "$name.php");
            $repository->saveFile($file, $project, "$name.php", hash('sha256', $name), 100, 1, 'php', '0.1.0', $scan);
            $id = $nodes[$name] = StableId::symbol($project, 'php', 'class', $name);
            $repository->saveNode($id, $project, 'php', 'class', $name, $name, null, $file, 1, 1, 'ast', 'certain', [], "php:file:$name.php", $scan);
            if ($name !== 'Root') {
                $repository->saveClassification(StableId::classification($project, $id, ReportableComponent::TEST_ROLE, 'test.roles'), $project, $id, ReportableComponent::TEST_ROLE, 'derived', 'probable', 'test.roles', $file, 1, 1, [], $scan);
            }
        }
        $edge = static function (string $from, string $to, string $kind = 'calls', string $rank = 'certain') use ($nodes, $repository, $ids, $project, $scan): void {
            $repository->saveEdge(StableId::edge($project, $kind, $nodes[$from], $nodes[$to], 'reach'), $project, $kind, $nodes[$from], $nodes[$to], $ids['file'], 1, 1, 'ast', $rank, [], 'php:file:src/Checkout.php', $scan);
        };
        $edge('Direct', 'Checkout', 'calls', 'probable');
        $edge('Deep', 'Direct');
        $edge('Weak', 'Checkout', 'calls', 'possible');
        $edge('Excluded', 'Checkout', 'references');
        $edge('Launch', 'Checkout', 'launches');
        $edge('Root', 'Checkout', 'launches');
        $edge('Wired', 'Root');
        foreach (['Direct', 'Deep', 'Excluded', 'Weak', 'Launch', 'Wired'] as $service) {
            $edge('Root', $service, 'constructs');
        }
        $repository->completeScan($project, $scan);
        $reads = (object) ['count' => 0, 'total' => 0, 'afterEdge' => []];
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecoveryReadCounter::class, [$reads]]);
        return [$pdo, $project, $reads, $ids['checkout']];
    }
}

final class RecoveryReadCounter extends PDOStatement
{
    protected function __construct(private object $reads) {}

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);
        if (str_contains($this->queryString, 'AS page_key')) {
            $this->reads->pages[] = count($rows);
        }
        return $rows;
    }

    public function execute(?array $params = null): bool
    {
        ++$this->reads->total;
        if (str_contains($this->queryString, 'AS dependent_files')) {
            $this->reads->fanIn ??= $this->reads->total;
        }
        if (str_contains($this->queryString, 'HAVING COUNT(DISTINCT CASE')) {
            $this->reads->roots = true;
        }
        if (str_contains($this->queryString, '$.impl_trait')) {
            $this->reads->traitLookup ??= $this->reads->total;
        }
        if (str_contains($this->queryString, '$.overrides')) {
            $this->reads->overrideLookup ??= $this->reads->total;
        }
        if ($this->reads->count > 0) {
            $this->reads->afterEdge[] = substr($this->queryString, 0, 55);
        }
        if (str_starts_with($this->queryString, 'SELECT e.target_id, e.source_id, e.kind') || str_contains($this->queryString, 'target.display_name AS target_name FROM edges e JOIN nodes source')) {
            ++$this->reads->count;
        }
        return parent::execute($params);
    }
}
