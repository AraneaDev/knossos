<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PDOStatement;

use function PHPUnit\Framework\assertNotSame;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * The dead-code candidate search reads a node's edges by seeking its source
 * or target once and filtering the kinds row by row.
 *
 * Seeking (project, target, kind) instead made SQLite probe the index once per
 * selected kind, 23 of them by default, for every node of the project: the
 * test-only search alone took 1.5 s over 50,000 nodes, and the whole search
 * ran past its 5 s budget on SQLite 3.54.
 */
final class DeadCodeCandidatePlanTest extends KnossosTestCase
{
    #[Group('query')]
    public function testTheCandidateSearchSeeksAnEdgeEndpointOnceRatherThanOncePerKind(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        for ($index = 0; $index < 3; ++$index) {
            $class = sprintf('App\\Unused%d', $index);
            $classId = StableId::symbol($project, 'php', 'class', $class);
            $methodId = StableId::symbol($project, 'php', 'method', $class . '::run');
            $repository->saveNode($classId, $project, 'php', 'class', $class, sprintf('Unused%d', $index), null, $ids['file'], 1, 9, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
            $repository->saveNode($methodId, $project, 'php', 'method', $class . '::run', 'run', null, $ids['file'], 2, 8, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
            $repository->saveEdge(StableId::edge($project, 'contains', $classId, $methodId, (string) $index), $project, 'contains', $classId, $methodId, $ids['file'], 2, 2, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
        }
        $repository->completeScan($project, $ids['scan']);

        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class]);
        RecordingStatement::drain();
        try {
            ArchitectureQueryService::forDatabase($pdo)->services()->healthQueries->architectureHealth($project, limit: 10);
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }

        $perKindSeeks = [];
        $edgeQueries = 0;
        foreach (RecordingStatement::drain() as [$sql, $params]) {
            // The edge reads filtered by the selected kinds, 23 by default. A
            // read of one kind (`contains`), or of a fixed two or three, costs
            // as many probes as kinds and is left to the planner.
            if (!str_contains($sql, 'FROM edges') || !preg_match('/kind IN \(\?(,\?){4,}\)/', $sql)) {
                continue;
            }
            ++$edgeQueries;
            foreach (RecordingStatement::plan($pdo, $sql, $params) as $detail) {
                // A member walk seeks the one kind it names, `contains`, which costs a single probe.
                $containsWalk = str_contains((string) $detail, 'edges_project_source_idx') && str_contains($sql, "kind = 'contains'");
                if (preg_match('/edges_project_(target|source)_idx \(project_id=\? AND (target|source)_id=\? AND kind=\?\)/', (string) $detail) && !$containsWalk) {
                    $perKindSeeks[] = $detail . '  <=  ' . substr($sql, 0, 120);
                }
            }
        }

        assertNotSame(0, $edgeQueries, 'The search read no edges by endpoint, so this test checked nothing.');
        assertSame([], $perKindSeeks);
    }

    /**
     * Whether a module candidate's file declares something reached from
     * outside is read file, then its nodes, then each node's inbound edges.
     *
     * SQLite chose to read the project's inbound edges through the target index
     * seeking the project alone and to match each to the file's nodes after:
     * about 1.1 s per module on a 300,000-edge graph, 7.7 s of a dashboard read.
     */
    #[Group('query')]
    public function testAModulesFileIsReadNodeByNodeRatherThanThroughEveryInboundEdge(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $node = static function (string $path, string $kind, string $name) use ($repository, $project, $ids): string {
            $file = StableId::file($project, $path);
            $repository->saveFile($file, $project, $path, hash('sha256', $path), 100, 1, 'rust', '0.1.0', $ids['scan']);
            $id = StableId::symbol($project, 'rust', $kind, $name);
            $repository->saveNode($id, $project, 'rust', $kind, $name, $name, null, $file, 1, 1, 'ast', 'certain', [], "rust:file:{$path}", $ids['scan']);

            return $id;
        };
        $node('src/broker/owned.rs', 'module', 'crate::broker::owned');
        $method = $node('src/broker/owned.rs', 'method', 'crate::broker::State::accepted');
        $caller = $node('src/broker.rs', 'function', 'crate::broker::go');
        $repository->saveEdge(StableId::edge($project, 'calls', $caller, $method, 'k'), $project, 'calls', $caller, $method, $ids['file'], 2, 2, 'ast', 'certain', [], 'rust:file:src/broker.rs', $ids['scan']);
        $repository->completeScan($project, $ids['scan']);

        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class]);
        RecordingStatement::drain();
        try {
            ArchitectureQueryService::forDatabase($pdo)->services()->healthQueries->architectureHealth($project, limit: 10);
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }

        $plans = [];
        foreach (RecordingStatement::drain() as [$sql, $params]) {
            if (str_contains($sql, 'FROM files f') && str_contains($sql, 'usage')) {
                $plans[] = RecordingStatement::plan($pdo, $sql, $params);
            }
        }

        assertNotSame([], $plans, 'No module file was read, so this test checked nothing.');
        foreach ($plans as $plan) {
            assertSame(true, (bool) preg_grep('/SEARCH n USING INDEX nodes_file_idx \(file_id=\?\)/', $plan), implode("\n", $plan));
            assertSame(true, (bool) preg_grep('/SEARCH usage USING INDEX edges_project_target_idx \(project_id=\? AND target_id=\?\)/', $plan), implode("\n", $plan));
        }
    }
}
