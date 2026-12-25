<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Result;

use Knossos\Result\Answer;
use Knossos\Result\PageRows;
use Knossos\Result\PageScope;
use Knossos\Result\PageStore;
use Knossos\Result\Presentation;
use Knossos\Result\ResultEnvelope;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The projected suffix must survive the store's independent validation without retaining producer text. */
final class PageRowsTest extends KnossosTestCase
{
    /** @return iterable<string,array{string,mixed,array<string,mixed>}> */
    public static function projections(): iterable
    {
        $node = ['id' => 'A', 'kind' => 'class'];
        $edge = ['edge_id' => 'e', 'source_id' => 'A', 'target_id' => 'B'];
        $violation = ['edge_id' => 'e', 'rule_id' => 'rule'];
        yield 'ranked violation' => ['violations', ['rule', 'e'], $violation];
        yield 'expanded violation' => ['violations_touching_change', ['relationship' => ['id' => 'e', 'attributes' => 'PRIVATE'], 'policy_id' => 'rule'], $violation];
        yield 'flow path' => ['paths', [
            'nodes' => [$node + ['signature' => 'PRIVATE']],
            'hops' => [$edge + ['attributes' => 'PRIVATE']],
        ], ['nodes' => [$node], 'edges' => [$edge]]];
        yield 'reference' => ['usages', ['source' => $node + ['signature' => 'PRIVATE'], 'edge_id' => 'e'], ['edge_id' => 'e', 'source_id' => 'A']];
        yield 'unlocated evidence' => ['evidence', ['path' => 'a.php', 'via' => ['PRIVATE']], ['path' => 'a.php', 'start_line' => null, 'end_line' => null]];
        yield 'test distance' => ['file.tests.items', ['path' => 'a.php', 'distance' => 1, 'via' => ['PRIVATE']], ['path' => 'a.php', 'distance' => 1]];
        yield 'finding' => ['unparsable', ['file' => 'a.php', 'line' => 5, 'message' => 'PRIVATE'], ['path' => 'a.php', 'line' => 5]];
        yield 'dead code' => ['dead_code_candidates', ['component' => 'A', 'kind' => 'class', 'detail' => 'PRIVATE'], ['canonical_name' => 'A', 'kind' => 'class']];
        yield 'diagnostic' => ['diagnostics', ['code' => 'invalid', 'message' => 'PRIVATE'], ['code' => 'invalid']];
        yield 'note' => ['annotations', ['canonical_name' => 'A', 'value' => 'PRIVATE'], ['canonical_name' => 'A']];
        yield 'snapshot' => ['snapshots', ['scan_id' => 's', 'status' => 'complete', 'notes' => 'PRIVATE'], ['id' => 's', 'status' => 'complete']];
        yield 'added key' => ['added', "A\0B", ['id' => 'A:B']];
        yield 'changed key' => ['changed', ['id' => "A\0B", 'before' => 'PRIVATE'], ['id' => 'A:B']];
        yield 'relationship' => ['edges', ['from_id' => 'A', 'to_id' => 'B', 'detail' => 'PRIVATE'], ['source_id' => 'A', 'target_id' => 'B']];
    }

    #[DataProvider('projections')]
    public function testRetainedSuffixContainsOnlyStableReferences(string $section, mixed $raw, array $expected): void
    {
        $path = self::scratchPath();
        $store = new PageStore($path);
        $scope = new PageScope('/repo', 'p', 's', PageScope::digest('query', []), $section, Answer::complete());
        $cursor = $store->put($scope, [['body' => 'PRIVATE'], $raw], 1, projectRow: PageRows::project(...));
        self::assertNotNull($cursor);
        self::assertSame([$expected], $store->read($scope, $cursor, 1)['rows']);
        self::assertStringNotContainsString('PRIVATE', file_get_contents($path));
    }

    public function testNestedCycleMembersUseTheFullRankingOfTheSelectedCycle(): void
    {
        $result = new ResultEnvelope(
            'p',
            's',
            'cycles',
            ['cycles' => [['members' => ['A']], ['members' => ['C']]]],
            presentation: ['cycles.1.members' => Presentation::list(3, 1)],
            ranked: ['cycles' => [['A', 'B'], ['C', 'E', 'D']]],
        );
        self::assertSame(['C', 'E', 'D'], PageRows::list($result, 'cycles.1.members'));
        self::assertSame([], PageRows::list($result, 'cycles.2.members'));
    }
}
