<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Cancellation\CancellationToken;
use Knossos\Cancellation\ScanCancelledException;
use Knossos\Git\DirtyPathSet;
use Knossos\Git\GitWorkingTreeProvider;
use Knossos\Maintenance\DatabaseMaintenanceService;
use Knossos\Mcp\ResultEnricher;
use Knossos\Mcp\ToolService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\Drift\GitDriftOracle;
use Knossos\Query\QueryBounds;
use Knossos\Query\RequestBudget;
use Knossos\Query\StalenessProbe;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Query\Drift\CapturingGitRunner;
use PHPUnit\Framework\Attributes\Group;

#[Group('query')]
final class RequestBudgetTest extends KnossosTestCase
{
    public function testAdmissionAndFormattingShareOneDeadline(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $now = 0;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $budget = RequestBudget::start(5, $clock);
        $now = 4_000_000;
        self::assertSame(1, $budget->remainingMs());
        self::assertSame(4_750_000, $budget->deadline(50));
        self::assertFalse($budget->claimFallback());
        $now = 5_000_000;
        self::assertSame(0, $budget->remainingMs());
        $now = 0;
        $queries = ArchitectureQueryService::forDatabase($pdo, $clock);
        $tools = new ToolService(
            new ProjectScanService($pdo, self::repositoryRoot(), [self::repositoryRoot() . '/tests/Fixtures/mixed']),
            $queries,
            new DatabaseMaintenanceService($pdo, ':memory:'),
            new ResultEnricher(new StalenessProbe($pdo)),
        );
        $args = ['project_id' => $ids['project'], 'symbol' => 'App\\InvoiceService', 'refresh_if_stale' => false, 'timeout_ms' => 5];
        $token = new CancellationToken(static function () use (&$now): bool {
            $now = 5_000_000;
            return false;
        });
        $pdo->exec('PRAGMA busy_timeout = 112');
        $result = $tools->call('impact_analysis', $args, $token);
        self::assertSame(['time_limit'], $result->answer?->reasons);
        self::assertSame('unverified', $result->staleness['state']);
        self::assertSame(112, (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn());
        self::assertSame('complete', $tools->call('impact_analysis', $args)->answer?->state);

        $token->cancel();
        $this->expectException(ScanCancelledException::class);
        $tools->call('impact_analysis', $args, $token);
    }

    public function testFallbackAndWorkAllowancesAreShared(): void
    {
        $clock = static fn(): int => 0;
        self::assertFalse(RequestBudget::start(1, $clock)->claimFallback());
        $budget = RequestBudget::start(1000, $clock);
        self::assertSame(975_000_000, $budget->deadline(5000));
        self::assertSame(1_000_000, $budget->deadline(1));
        self::assertTrue($budget->claimFallback());
        self::assertFalse($budget->claimFallback());
        self::assertTrue($budget->charge('edges', QueryBounds::MAX_EDGES));
        self::assertFalse($budget->charge('edges', 1));
        self::assertTrue($budget->charge('nodes', 1));
        self::assertFalse($budget->charge('nodes', QueryBounds::MAX_NODES));
        self::assertTrue($budget->charge('paths', 1));
    }

    public function testReviewCannotReplenishImpactWorkForCycles(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $clock = static fn(): int => 0;
        $pdo->prepare('UPDATE nodes SET file_id = NULL WHERE id = ?')->execute([$ids['checkout']]);
        $budget = RequestBudget::start(500, $clock);
        $budget->charge('edges', QueryBounds::MAX_EDGES - 1);
        $review = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->forRequest($budget)
            ->services()->reviewQueries->reviewDiff($ids['project'], files: ['src/Checkout.php'], policies: [], budgets: []);
        self::assertNotEmpty($review->data['change']['direct_components']);
        self::assertSame(0, $budget->allowance('edges'));
        self::assertLessThan(QueryBounds::MAX_NODES, $budget->allowance('nodes'));
        self::assertLessThan(QueryBounds::MAX_NODES, $budget->allowance('paths'));
        self::assertContains('edge_limit', $review->data['cycles_touching_change']['answer']['reasons']);
    }

    public function testGitOnlyReceivesWholeMillisecondsLeftAfterAdmission(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $now = 0;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $git = new class implements GitWorkingTreeProvider {
            /** @var list<int> */
            public array $waits = [];

            public function changes(string $projectRoot, ?string $baseRef, int $maxFiles, int $timeoutMs): array
            {
                $this->waits[] = $timeoutMs;
                return ['paths' => [], 'renames' => [], 'truncated' => false];
            }
        };
        $budget = RequestBudget::start(20, $clock);
        $queries = ArchitectureQueryService::forDatabase($pdo, $clock, gitWorkingTree: $git)->services()->forRequest($budget);
        $now = 14_500_000;
        $queries->services()->changeQueries->testImpact($ids['project'], workingTree: true);
        $now = 19_000_000;
        $late = $queries->services()->changeQueries->testImpact($ids['project'], workingTree: true);
        self::assertSame([4], $git->waits);
        self::assertContains('time_limit', $late->answer->reasons ?? []);
    }

    public function testDriftCommandsShareTheRequestClock(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $pdo->prepare('UPDATE scans SET git_head = ?, dirty_paths_json = ? WHERE id = ?')
            ->execute([str_repeat('a', 40), DirtyPathSet::of([])->encode(), $ids['scan']]);
        $runner = new CapturingGitRunner();
        $now = 0;
        $budget = RequestBudget::start(20, static function () use (&$now): int {
            return $now += 1_000_000;
        });
        (new GitDriftOracle($pdo, $runner, $budget))->drift($ids['project'], $ids['scan'], '/workspace/fixture-shop', null);
        self::assertSame([18, 17, 16, 15], $runner->timeouts);
    }
}
