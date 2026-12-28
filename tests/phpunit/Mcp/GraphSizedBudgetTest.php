<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Mcp;

use Knossos\Cli\CliCommandContext;
use Knossos\Cli\CliInputLoader;
use Knossos\Cli\CliOptionParser;
use Knossos\Cli\Command\QueryCommand;
use Knossos\Maintenance\DatabaseMaintenanceService;
use Knossos\Mcp\NextStepPlanner;
use Knossos\Mcp\ResultEnricher;
use Knossos\Mcp\ToolCatalog;
use Knossos\Mcp\ToolService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\GraphSizedBudget;
use Knossos\Query\StalenessProbe;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\ProjectScanService;
use Knossos\Store\GraphRepository;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\SyntheticGraph;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * An omitted `timeout_ms` on a walk tool scales with the graph: 1000 ms plus
 * one per 50 edges, clamped to 1000-5000. A flat second truncated
 * check_architecture and architecture_health on graphs of this repository's
 * size (about 156k edges), while a small graph keeps the old second.
 *
 * An explicit value is always honoured, and `bounds.timeout_ms` reports the
 * budget the call actually ran with.
 */
#[Group('mcp')]
final class GraphSizedBudgetTest extends KnossosTestCase
{
    use ToolArgumentProbes;

    /** The tools whose omitted `timeout_ms` scales: those whose schema gives it no fixed default. */
    private const SCALED = [
        'impact_analysis', 'dependency_cycles', 'architecture_health', 'check_architecture',
        'suggest_location', 'change_impact', 'changed_files_impact', 'test_impact',
    ];

    /** A policy over the fixture's own boundaries, so check_architecture needs no knossos.json. */
    private const POLICIES = [['id' => 'p', 'from_boundary' => 'Core', 'deny_targets' => ['@external']]];

    public function testTheBudgetGrowsWithTheEdgesBetweenOneAndFiveSeconds(): void
    {
        self::assertSame(
            [1000, 1000, 1001, 2000, 4121, 5000, 5000],
            array_map(GraphSizedBudget::forEdges(...), [0, 49, 50, 50_000, 156_067, 200_000, 3_000_000]),
        );
        // A walk over the whole graph: a 216k-edge graph gets 9.6 s, enough to read its edges off a cold disk.
        self::assertSame(
            [1000, 1001, 3000, 9633, 20000, 20000],
            array_map(static fn(int $edges): int => GraphSizedBudget::forEdges($edges, true), [0, 25, 50_000, 215_838, 475_000, 3_000_000]),
        );
    }

    public function testExactlyTheWalkToolsLeaveTheirTimeoutToTheGraph(): void
    {
        $scaled = [];
        foreach (ToolCatalog::definitions() as $definition) {
            $spec = ((array) ($definition['inputSchema']['properties'] ?? []))['timeout_ms'] ?? null;
            if (is_array($spec) && !array_key_exists('default', $spec)) {
                $scaled[] = $definition['name'];
                // A whole-graph walk may be asked to wait up to a minute; the others 5 s.
                $maximum = in_array($definition['name'], ['dependency_cycles', 'check_architecture'], true) ? 60000 : 5000;
                self::assertSame([1, $maximum], [$spec['minimum'], $spec['maximum']], $definition['name']);
                self::assertStringContainsString('scales with the graph', (string) ($spec['description'] ?? ''), $definition['name']);
            }
        }

        self::assertSame(self::SCALED, $scaled);
    }

    public function testAnOmittedTimeoutScalesOnABigGraphAndAnExplicitOneIsHonoured(): void
    {
        [$pdo, $project] = $this->bigGraph();
        $edges = (int) $pdo->query('SELECT COUNT(*) FROM edges')->fetchColumn();
        $tools = $this->toolService($pdo);
        self::assertGreaterThan(1900, 1000 + intdiv($edges, 50));

        foreach (ToolCatalog::definitions() as $definition) {
            if (!in_array($definition['name'], self::SCALED, true)) {
                continue;
            }
            $arguments = [...self::requiredArguments($definition, $project), ...(match ($definition['name']) {
                'check_architecture' => ['policies' => self::POLICIES],
                // A file that owns none of the synthetic classes, so the fan-out stays small.
                'changed_files_impact', 'test_impact' => ['files' => ['src/Unscanned.php']],
                default => [],
            })];
            $expected = 1000 + intdiv($edges, in_array($definition['name'], ['dependency_cycles', 'check_architecture'], true) ? 25 : 50);
            // change_impact reports the impact walk it ran under static_impact, or under impact when the target did not resolve.
            $echoed = static function (array $extra) use ($tools, $definition, $arguments): mixed {
                $result = $tools->call($definition['name'], [...$arguments, ...$extra, 'refresh_if_stale' => false]);
                $data = $result->data;

                return $result->bounds['timeout_ms'] ?? ($data['bounds'] ?? $data['static_impact']['bounds'] ?? $data['impact']['bounds'] ?? [])['timeout_ms'] ?? null;
            };

            self::assertSame($expected, $echoed([]), $definition['name'] . ' omitted');
            self::assertSame($expected, $echoed(['timeout_ms' => null]), $definition['name'] . ' null');
            self::assertSame(37, $echoed(['timeout_ms' => 37]), $definition['name'] . ' explicit');
        }
    }

    public function testASmallGraphKeepsTheSecond(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        self::core($repository, $ids);
        $repository->completeScan($ids['project'], $ids['scan']);

        $bounds = $this->toolService($pdo)->call('check_architecture', [
            'project_id' => $ids['project'],
            'policies' => self::POLICIES,
        ])->data['bounds'] ?? [];

        self::assertSame(1000, $bounds['timeout_ms'] ?? null);
    }

    /**
     * A project's `limits.walk_timeout_ms` replaces the scaled default of an
     * omitted timeout_ms, read from its knossos.json at call time; an explicit
     * timeout_ms still wins.
     */
    public function testAProjectsWalkTimeoutReplacesTheScaledDefault(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        self::core($repository, $ids);
        $repository->completeScan($ids['project'], $ids['scan']);
        $root = self::scratchPath('knossos-stale-walk-budget');
        mkdir($root, 0o700);
        try {
            file_put_contents($root . '/knossos.json', '{"version":1,"limits":{"walk_timeout_ms":42000}}');
            $pdo->prepare('UPDATE projects SET root_realpath = ? WHERE id = ?')->execute([realpath($root), $ids['project']]);
            $tools = $this->toolService($pdo);
            $bounds = static fn(string $tool, array $extra): mixed => $tools->call($tool, ['project_id' => $ids['project'], 'refresh_if_stale' => false, ...$extra])->data['bounds']['timeout_ms'] ?? null;

            self::assertSame(42000, $bounds('dependency_cycles', []));
            self::assertSame(42000, $bounds('check_architecture', ['policies' => self::POLICIES]));
            self::assertSame(1500, $bounds('dependency_cycles', ['timeout_ms' => 1500]));
            self::assertSame(60000, $bounds('dependency_cycles', ['timeout_ms' => 60000]));
            // A tool that accepts at most 5 s runs with that, not with the project's 42.
            self::assertSame(5000, $bounds('impact_analysis', ['symbol' => 'App\\Checkout', 'by_file' => false]));
        } finally {
            $this->removeTempTree($root);
        }
    }

    public function testAnUnknownProjectStillFailsAsUnknown(): void
    {
        [$pdo] = $this->storeFixture();

        self::assertSame(
            'Project not found: project_missing',
            self::errorFrom($this->toolService($pdo), 'dependency_cycles', ['project_id' => 'project_missing']),
        );
    }

    public function testTheCommandLineScalesTheSameWay(): void
    {
        $database = self::scratchPath('knossos-stale-scaled') . '.sqlite';
        [$pdo, $project] = $this->bigGraph((new RuntimeFactory(self::repositoryRoot()))->database($database));
        $expected = 1000 + intdiv((int) $pdo->query('SELECT COUNT(*) FROM edges')->fetchColumn(), 25);
        $run = static function (array $options) use ($database, $project): mixed {
            $context = new CliCommandContext(new CliOptionParser(), new CliInputLoader(), new RuntimeFactory(self::repositoryRoot()), $database);
            ob_start();
            try {
                (new QueryCommand())->run('dependency-cycles', [$project], ['json' => ['']] + $options, $context);

                return json_decode((string) ob_get_contents(), true, 512, JSON_THROW_ON_ERROR)['data']['bounds']['timeout_ms'] ?? null;
            } finally {
                ob_end_clean();
            }
        };
        try {
            self::assertSame([$expected, 1500], [$run([]), $run(['timeout-ms' => ['1500']])]);
        } finally {
            foreach ([$database, $database . '-wal', $database . '-shm'] as $file) {
                @unlink($file);
            }
        }
    }

    /**
     * About 50k edges among 5,000 synthetic classes, beside the fixture's own.
     *
     * @return array{0: PDO, 1: string}
     */
    private function bigGraph(?PDO $pdo = null): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture(null, $pdo);
        SyntheticGraph::seed($pdo, $ids, 5_000, 10);
        self::core($repository, $ids);
        $repository->completeScan($ids['project'], $ids['scan']);

        return [$pdo, $ids['project']];
    }

    /**
     * The boundary {@see self::POLICIES} names.
     *
     * @param array<string, string> $ids
     */
    private static function core(GraphRepository $repository, array $ids): void
    {
        $repository->saveBoundary(StableId::boundary($ids['project'], 'Core', 'explicit'), $ids['project'], 'Core', ['path_prefix' => 'src'], 'explicit', $ids['scan']);
    }

    private function toolService(PDO $pdo): ToolService
    {
        return new ToolService(
            new ProjectScanService($pdo, self::repositoryRoot(), [self::repositoryRoot() . '/tests/Fixtures/mixed']),
            ArchitectureQueryService::forDatabase($pdo),
            new DatabaseMaintenanceService($pdo, ':memory:'),
            new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner()),
        );
    }
}
