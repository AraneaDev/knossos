<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Mcp;

use Knossos\Mcp\LeanRows;
use Knossos\Result\ResultEnvelope;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Short rows say the ordinary once and never hide what differs from it. */
final class LeanRowsTest extends TestCase
{
    /** @param array<string, mixed> $data */
    private static function envelope(array $data): ResultEnvelope
    {
        return new ResultEnvelope('project', 'scan', 'summary', $data, [['path' => 'src/A.php', 'start_line' => 3]]);
    }

    #[Group('mcp')]
    public function testAUsageRowKeepsOnlyWhatDiffersFromTheDefaults(): void
    {
        $plain = ['kind' => 'calls', 'confidence' => 'certain', 'source' => 'A::run', 'path' => 'src/A.php', 'start_line' => 3, 'end_line' => 3, 'test' => false, 'reason_code' => 'direct_reference', 'occurrence_id' => 'edge_1:9'];
        $odd = ['kind' => 'constructs', 'confidence' => 'probable', 'source' => 'BTest::go', 'path' => 'tests/BTest.php', 'start_line' => 4, 'end_line' => 6, 'test' => true, 'reason_code' => 'inferred', 'occurrence_id' => 'edge_2:9'];
        $data = LeanRows::apply(self::envelope(['usages' => [$plain, $odd]]), 'list_usages')->data;

        self::assertSame(['row_defaults', 'usages'], array_keys($data));
        self::assertSame(['source' => 'A::run', 'path' => 'src/A.php', 'start_line' => 3], $data['usages'][0]);
        unset($odd['occurrence_id']);
        self::assertSame($odd, $data['usages'][1]);
    }

    #[Group('mcp')]
    public function testTheLegendKeepsAnEntryThatSaysMoreThanAPlainMethod(): void
    {
        $legend = ['A::run' => ['kind' => 'method'], 'B::go' => ['kind' => 'method', 'confidence' => 'certain'], 'c' => ['kind' => 'function'], 'D::x (method)' => ['kind' => 'method', 'id' => 'symbol_1'], 'E::y' => ['kind' => 'method', 'confidence' => 'probable']];
        $row = ['node' => 'A::run', 'distance' => 1, 'path_confidence' => 'certain', 'via' => 'calls'];
        $data = LeanRows::apply(self::envelope(['dependants' => [$row], 'component_legend' => $legend]), 'impact_analysis')->data;

        self::assertSame([['node' => 'A::run', 'distance' => 1]], $data['dependants']);
        self::assertSame(['c', 'D::x (method)', 'E::y'], array_keys($data['component_legend']));
    }

    #[Group('mcp')]
    public function testDependantsCarryTheirPlaceOnlyWhenAllHaveOne(): void
    {
        $data = ['dependants' => [['node' => ['id' => 'symbol_1', 'canonical_name' => 'A::run'], 'distance' => 1], ['node' => ['id' => 'symbol_2', 'canonical_name' => 'B::run'], 'distance' => 2]]];
        $evidence = [['dependant_id' => 'symbol_1', 'path' => 'src/A.php', 'start_line' => 3], ['dependant_id' => 'symbol_2', 'path' => 'src/B.php', 'start_line' => 9]];
        $placed = LeanRows::withoutRepeatedEvidence(new ResultEnvelope('project', 'scan', 'summary', $data, $evidence), 'impact_analysis');
        self::assertSame(['src/A.php', 'src/B.php'], array_column($placed->data['dependants'], 'path'));
        self::assertSame([3, 9], array_column($placed->data['dependants'], 'start_line'));
        self::assertSame([], $placed->evidence);

        $twins = $data;
        $twins['dependants'][0]['node']['canonical_name'] = $twins['dependants'][1]['node']['canonical_name'] = 'A::run';
        $shared = new ResultEnvelope('project', 'scan', 'summary', $twins, $evidence);
        self::assertSame($shared, LeanRows::withoutRepeatedEvidence($shared, 'impact_analysis'));

        $partial = new ResultEnvelope('project', 'scan', 'summary', $data, [$evidence[0]]);
        self::assertSame($partial, LeanRows::withoutRepeatedEvidence($partial, 'impact_analysis'));
    }

    #[Group('mcp')]
    public function testDetailedIsShortForTheCallerListsAndFullNeverIs(): void
    {
        self::assertTrue(LeanRows::wanted('list_usages', 'detailed'));
        self::assertTrue(LeanRows::wanted('impact_analysis', 'detailed'));
        self::assertFalse(LeanRows::wanted('file_context', 'detailed'));
        self::assertTrue(LeanRows::wanted('file_context', 'standard'));
        self::assertFalse(LeanRows::wanted('list_usages', 'full'));
    }

    #[Group('mcp')]
    public function testAnInspectedRelationshipNamesItsPlaceOnTheRow(): void
    {
        $row = ['id' => 'edge_1', 'kind' => 'calls', 'confidence' => 'certain', 'origin' => 'ast', 'attributes' => [], 'component' => 'A::run', 'evidence' => ['path' => 'src/A.php', 'start_line' => 3, 'end_line' => 3]];
        $data = LeanRows::apply(self::envelope(['component' => ['id' => 'symbol_1', 'incoming' => [$row], 'outgoing' => []]]), 'inspect_component')->data;
        self::assertSame([['kind' => 'calls', 'component' => 'A::run', 'path' => 'src/A.php', 'start_line' => 3]], $data['component']['incoming']);
        self::assertSame(['component.incoming' => ['confidence' => 'certain']], $data['row_defaults']);
        self::assertSame('symbol_1', $data['component']['id']);
    }

    #[Group('mcp')]
    public function testOtherToolsAndEmptyListsStayAsTheyWere(): void
    {
        $empty = self::envelope(['usages' => []]);
        self::assertSame($empty, LeanRows::apply($empty, 'list_usages'));
        self::assertSame($empty, LeanRows::withoutRepeatedEvidence($empty, 'list_usages'));
        $other = self::envelope(['usages' => [['source' => 'A::run', 'test' => false]]]);
        self::assertSame($other, LeanRows::apply($other, 'find_component'));
        self::assertSame($other, LeanRows::withoutRepeatedEvidence($other, 'find_component'));
        self::assertSame([], LeanRows::withoutRepeatedEvidence($other, 'list_usages')->evidence);
    }
}
