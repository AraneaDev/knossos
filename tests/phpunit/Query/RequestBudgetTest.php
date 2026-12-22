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
        $args = ['project_id' => $ids['project'], 'symbol' => 'App\\InvoiceService', 'refresh_if_stale' => false, 'timeout_ms' => 5, 'max_bytes' => 4500, 'response_profile' => 'full'];
        $token = new CancellationToken(static function () use (&$now): bool {
            $now = 5_000_000;
            return false;
        });
        $pdo->exec('PRAGMA busy_timeout = 112');
        $result = $tools->call('impact_analysis', $args, $token);
        self::assertSame(['time_limit'], $result->answer?->reasons);
        self::assertSame('unverified', $result->staleness['state']);
        self::assertSame(4500, $result->nextSteps[0]['args']['max_bytes'] ?? null);
        self::assertSame('full', $result->nextSteps[0]['args']['response_profile'] ?? null);
        self::assertSame(112, (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn());
        self::assertSame('complete', $tools->call('impact_analysis', $args)->answer?->state);

        $token->cancel();
        $this->expectException(ScanCancelledException::class);
        $tools->call('impact_analysis', $args, $token);
    }

    public function testOnlyLockContentionBecomesAnUnverifiedDeadlineAnswer(): void
    {
        $database = 'sqlite:' . self::scratchPath();
        $writer = new \PDO($database);
        $reader = new \PDO($database);
        $reader->exec('PRAGMA busy_timeout = 150');
        $writer->exec('CREATE TABLE records (id INTEGER PRIMARY KEY)');
        $writer->exec('BEGIN EXCLUSIVE');
        $budget = RequestBudget::start(10, static fn(): int => 0);
        try {
            $result = $budget->run($reader, static function () use ($reader): never {
                $reader->query('SELECT * FROM records');
                self::fail('An exclusive writer should block the query.');
            }, 'project');
        } finally {
            $writer->exec('ROLLBACK');
        }
        self::assertSame('project', $result->projectId);
        self::assertSame('', $result->snapshotId);
        self::assertSame('inconclusive', $result->answer?->state);
        self::assertSame(['time_limit'], $result->answer->reasons);
        self::assertSame('unverified', $result->staleness['state']);
        self::assertSame(10, $result->bounds['timeout_ms']);
        self::assertSame(150, (int) $reader->query('PRAGMA busy_timeout')->fetchColumn());

        $error = self::captureThrown(static fn() => $budget->run($reader, static function () use ($reader): never {
            $reader->query('SELECT * FROM missing_table');
            self::fail('Missing tables must cause a SQL error.');
        }), \PDOException::class);
        self::assertStringContainsString('missing_table', $error->getMessage());
        self::assertSame(150, (int) $reader->query('PRAGMA busy_timeout')->fetchColumn());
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
        $audit = $queries->services()->testFidelityQueries->auditTests($ids['project'], scope: 'git-diff');
        self::assertSame(['time_limit'], $audit->answer?->reasons);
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

    public function testAnExpiredContextStartsNoMoreSections(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $clock = static fn(): int => 10_000_000;
        $budget = RequestBudget::start(5, $clock, 0);
        $result = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->forRequest($budget)
            ->services()->contextQueries->architectureContext($ids['project'], 'checkout', ['src/Checkout.php']);
        self::assertSame(['time_limit'], $result->answer?->reasons);
        self::assertSame('inconclusive', $result->data['sections']['change_impact']['state']);
        self::assertSame(0, $result->data['budget']['dossiers_included']);
    }

    public function testExpiredDirectoryEnumerationCannotCertifyFreshness(): void
    {
        [$pdo, $project, $root] = $this->seedProjectWithFiles(['src/a.php']);
        try {
            $scan = $pdo->query('SELECT active_scan_id FROM projects')->fetchColumn();
            $reads = 0;
            $budget = RequestBudget::start(5, static function () use (&$reads): int {
                return ++$reads > 3 ? 10_000_000 : 0;
            });
            $oracle = new \Knossos\Query\Drift\WalkDriftOracle($pdo, budget: $budget);
            self::assertNull($oracle->drift($project, $scan, $root, '2020-01-01'));
        } finally {
            $this->removeTempTree($root);
        }
    }

    public function testCliContentionIsBoundedWhileOpeningTheDatabase(): void
    {
        $path = self::scratchPath('locked.sqlite');
        $owner = new \PDO('sqlite:' . $path);
        $owner->exec('CREATE TABLE present (id INTEGER); BEGIN EXCLUSIVE');
        $context = new \Knossos\Cli\CliCommandContext(new \Knossos\Cli\CliOptionParser(), new \Knossos\Cli\CliInputLoader(), new \Knossos\Runtime\RuntimeFactory(self::repositoryRoot()), $path);
        $start = hrtime(true);
        ob_start();
        try {
            (new \Knossos\Cli\Command\QueryCommand())->run('test-impact', ['p', 'src/a.php'], ['json' => [''], 'timeout-ms' => ['10'], 'response-profile' => ['minimal']], $context);
        } finally {
            $output = ob_get_clean();
            $owner->exec('ROLLBACK');
        }
        self::assertLessThan(500_000_000, hrtime(true) - $start);
        $reply = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['time_limit'], $reply['answer']['reasons']);
        self::assertSame('minimal', $reply['meta']['response_profile']);
        self::assertSame(strlen(trim($output)), $reply['meta']['result_bytes']);
        self::assertLessThanOrEqual(2000, $reply['meta']['result_bytes']);
    }

    public function testMcpBoundsRootLookupAndRestoresTheWaitAfterContention(): void
    {
        $path = self::scratchPath('locked-mcp.sqlite');
        $owner = new \PDO('sqlite:' . $path);
        $owner->exec('CREATE TABLE projects (id TEXT, root_realpath TEXT)');
        $pdo = new \PDO('sqlite:' . $path);
        $pdo->exec('PRAGMA busy_timeout = 1000');
        $tools = new ToolService(
            new ProjectScanService($pdo, self::repositoryRoot(), [self::repositoryRoot()]),
            ArchitectureQueryService::forDatabase($pdo),
            new DatabaseMaintenanceService($pdo, $path),
            new ResultEnricher(new StalenessProbe($pdo)),
            new \Knossos\Runtime\ServerEnvironment(new \Knossos\Roots\AllowedRoots([self::repositoryRoot()]), $path, self::repositoryRoot(), $pdo),
        );
        $owner->exec('BEGIN EXCLUSIVE');
        $start = hrtime(true);
        try {
            $result = $tools->call('test_impact', ['project_id' => 'p', 'files' => ['a.php'], 'timeout_ms' => 10, 'max_bytes' => 8000, 'response_profile' => 'full']);
        } finally {
            $owner->exec('ROLLBACK');
        }
        self::assertLessThan(500_000_000, hrtime(true) - $start);
        self::assertSame(['time_limit'], $result->answer?->reasons);
        self::assertSame('query', $result->nextSteps[0]['kind'] ?? null);
        self::assertSame(['a.php'], $result->nextSteps[0]['args']['files']);
        self::assertGreaterThan(10, $result->nextSteps[0]['args']['timeout_ms']);
        self::assertSame(strlen(json_encode($result, \Knossos\Mcp\JsonRpc::WIRE_FLAGS)), $result->meta['result_bytes']);
        self::assertSame(8000, $result->nextSteps[0]['args']['max_bytes'] ?? null);
        self::assertSame('full', $result->nextSteps[0]['args']['response_profile'] ?? null);
        self::assertSame(1000, (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn());
    }

    public function testDriftCannotCertifyFreshnessAfterGitSpendsTheAllowance(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $pdo->prepare('UPDATE scans SET git_head = ?, dirty_paths_json = ? WHERE id = ?')
            ->execute([str_repeat('a', 40), DirtyPathSet::of([])->encode(), $ids['scan']]);
        $now = 0;
        $budget = RequestBudget::start(20, static function () use (&$now): int {
            return $now;
        });
        $runner = new \Knossos\Tests\Phpunit\Git\RecordingGitRunner(static function (array $command) use (&$now): string {
            if (in_array('--cached', $command, true)) {
                $now = 20_000_000;
            }
            return "src/Checkout.php\0";
        });
        $drift = (new GitDriftOracle($pdo, $runner, $budget))->drift($ids['project'], $ids['scan'], '/workspace/fixture-shop', null);
        self::assertNull($drift);
    }
}
