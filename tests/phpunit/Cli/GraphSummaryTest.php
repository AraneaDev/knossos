<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Cli;

use Knossos\Cli\CliCommandContext;
use Knossos\Cli\CliInputLoader;
use Knossos\Cli\CliOptionParser;
use Knossos\Cli\Command\QueryCommand;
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
            [, $repository, $ids] = $this->storeFixture(null, $runtime->database($database));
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
                (new QueryCommand())->run('explain-flow', [$project, $ids['checkout'], $ids['invoice']], ['json' => [''], 'max-paths' => ['1']], $context);
                $flow = json_decode((string) ob_get_contents(), true, 512, JSON_THROW_ON_ERROR);
                ob_clean();
                (new QueryCommand())->run('dependency-cycles', [$project], ['json' => ['']], $context);
                $cycles = json_decode((string) ob_get_contents(), true, 512, JSON_THROW_ON_ERROR);
            } finally {
                ob_end_clean();
            }
            self::assertSame('complete', $flow['answer']['state']);
            self::assertStringEndsWith('Found 2 plausible static flows. Showing 1 of 2 paths.', $flow['summary']);
            self::assertSame('complete', $cycles['answer']['state']);
            self::assertStringContainsString('Found 1 dependency cycle component. Showing 100 of 101 members and 200 of 202 relationships.', $cycles['summary']);
        } finally {
            foreach ([$database, $database . '-wal', $database . '-shm'] as $file) {
                @unlink($file);
            }
        }
    }
}
