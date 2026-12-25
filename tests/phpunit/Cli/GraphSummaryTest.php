<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Cli;

use Knossos\Cli\CliCommandContext;
use Knossos\Cli\CliInputLoader;
use Knossos\Cli\CliOptionParser;
use Knossos\Cli\Command\QueryCommand;
use Knossos\Mcp\NextStepPlanner;
use Knossos\Mcp\ResultEnricher;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\StalenessProbe;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/** CLI summaries must agree with the structured graph coverage. */
final class GraphSummaryTest extends KnossosTestCase
{
    /** Large cycle details and a short flow listing do not stop either graph search. */
    #[Group('cli')]
    public function testGraphSummariesSeparateDisplayLimitsFromSearchCoverage(): void
    {
        $database = self::scratchPath('knossos-graph-summary') . '.sqlite';
        $runtime = new RuntimeFactory(self::repositoryRoot());
        try {
            [$pdo, $repository, $ids] = $this->storeFixture(null, $runtime->database($database));
            $project = $ids['project'];
            $nodes = [];
            for ($i = 0; $i < 102; ++$i) {
                $name = 'Ring' . $i;
                $nodes[] = $id = StableId::symbol($project, 'php', 'class', $name);
                $repository->saveNode($id, $project, 'php', 'class', $name, $name, null, $ids['file'], 1, 2, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
            }
            $bridge = array_pop($nodes);
            $edges = [[$ids['checkout'], $bridge], [$bridge, $ids['invoice']]];
            foreach ($nodes as $i => $source) {
                $edges[] = [$source, $nodes[($i + 1) % 101]];
                $edges[] = [$source, $nodes[($i + 2) % 101]];
            }
            foreach ($edges as [$source, $target]) {
                $edge = StableId::edge($project, 'calls', $source, $target, 'ring');
                $repository->saveEdge($edge, $project, 'calls', $source, $target, $ids['file'], 1, 1, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
            }
            $repository->completeScan($project, $ids['scan']);
            $context = new CliCommandContext(new CliOptionParser(), new CliInputLoader(), $runtime, $database);
            ob_start();
            try {
                (new QueryCommand())->run('explain-flow', [$project, $ids['checkout'], $ids['invoice']], ['response-profile' => ['full'], 'json' => [''], 'max-paths' => ['1']], $context);
                $flow = json_decode((string) ob_get_contents(), true, 512, JSON_THROW_ON_ERROR);
                ob_clean();
                (new QueryCommand())->run('dependency-cycles', [$project], ['response-profile' => ['full'], 'json' => ['']], $context);
                $cycles = json_decode((string) ob_get_contents(), true, 512, JSON_THROW_ON_ERROR);
            } finally {
                ob_end_clean();
            }
            self::assertSame('complete', $flow['answer']['state']);
            self::assertStringEndsWith('Found 2 plausible static flows. Showing 1 of 2 paths.', $flow['summary']);
            self::assertSame('complete', $cycles['answer']['state']);
            self::assertStringEndsWith('Found 1 dependency cycle component.', $cycles['summary']);
            self::assertTrue($cycles['presentation']['evidence']['more']);
            self::assertSame(['found' => 101, 'shown' => 100, 'more' => true], $cycles['presentation']['cycles.0.members']);
            self::assertSame(['found' => 202, 'shown' => 200, 'more' => true], $cycles['presentation']['cycles.0.relationships']);

            $queries = ArchitectureQueryService::forDatabase($pdo);
            $mcp = new ResultEnricher(new StalenessProbe($pdo), new NextStepPlanner());
            $cycleResult = $queries->services()->cycleQueries->dependencyCycles($project);
            self::assertStringContainsString('Found 1 dependency cycle component. Showing 100 of 101 members and 200 of 202 relationships.', $cycleResult->summary);
            $compact = $mcp->enrich($cycleResult, 'dependency_cycles', 'standard')->jsonSerialize();
            self::assertSame(0, $compact['presentation']['cycles.0.relationships']['shown']);
            self::assertStringNotContainsString('200 of 202 relationships', $compact['summary']);
            self::assertStringContainsString('Found 1 dependency cycle component.', $compact['summary']);

            $route = $queries->explainFlow($project, $ids['checkout'], $ids['invoice'], maxPaths: 1);
            $trimmed = $mcp->enrich($route, 'explain_flow', 'full', 2000)->jsonSerialize();
            self::assertSame(0, $trimmed['presentation']['paths']['shown']);
            self::assertStringNotContainsString('Showing 1 of 2 paths', $trimmed['summary']);
            self::assertStringContainsString('Found 2 plausible static flows.', $trimmed['summary']);
        } finally {
            foreach ([$database, $database . '-wal', $database . '-shm'] as $file) {
                @unlink($file);
            }
        }
    }
}
