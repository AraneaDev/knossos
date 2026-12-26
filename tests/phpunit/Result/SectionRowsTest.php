<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Result;

use Knossos\Result\Answer;
use Knossos\Result\BudgetedResult;
use Knossos\Result\Presentation;
use Knossos\Result\ResponseLimits;
use Knossos\Result\ResultEnvelope;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/** A section that found something shows what, also when the answer is short on space. */
final class SectionRowsTest extends KnossosTestCase
{
    private const SECTIONS = ['hubs', 'static_hotspots', 'god_classes', 'dead_code_candidates'];

    private static function crowded(int $rows, int $padding): ResultEnvelope
    {
        $bounds = ['limit' => 20, 'max_nodes' => 100000, 'max_edges' => 400000, 'timeout_ms' => 4552, 'path_prefix' => str_repeat('p', 300)];
        $list = static fn(string $section): array => array_map(static fn(int $n): array => ['component' => $section . $n, 'degree' => $n], range(1, $rows));
        $data = ['sections' => array_fill_keys(self::SECTIONS, Answer::complete()->jsonSerialize())]
            + array_combine(self::SECTIONS, array_map($list, self::SECTIONS))
            + ['histogram' => range(1, 5), 'pagination' => ['list' => 'dead_code_candidates', 'offset' => 0, 'next_offset' => null], 'bounds' => $bounds + ['candidates_total' => $rows, 'note' => str_repeat('n', $padding)]];

        return new ResultEnvelope(
            'project',
            'scan',
            'Health.',
            $data,
            evidence: [['path' => 'src/A.php', 'line' => 1], ['path' => 'src/B.php', 'line' => 2]],
            answer: Answer::complete(),
            presentation: array_map(static fn(): array => Presentation::list($rows, $rows), array_flip(self::SECTIONS)),
            bounds: $bounds,
        );
    }

    #[Group('result')]
    public function testEveryListWithFindingsShowsARowInTheDefaultAnswer(): void
    {
        $fitted = BudgetedResult::fit(self::crowded(200, 4000), ResponseLimits::DEFAULT_BYTES, 'standard', tool: 'architecture_health');

        self::assertLessThanOrEqual(ResponseLimits::DEFAULT_BYTES, $fitted->meta['result_bytes'] ?? PHP_INT_MAX);
        foreach (self::SECTIONS as $section) {
            self::assertNotSame([], $fitted->data[$section], $section);
            // The first row, which ranks highest.
            self::assertSame($section . '1', $fitted->data[$section][0]['component']);
        }
        self::assertSame($fitted->data['pagination']['next_offset'], count($fitted->data['dead_code_candidates']));
    }

    /** Bounds the envelope says already go before a section's only row does; what only `data` says stays. */
    #[Group('result')]
    public function testRepeatedBoundsGoBeforeAnOnlyRow(): void
    {
        $one = self::crowded(1, 0);
        $whole = BudgetedResult::fit($one, ResponseLimits::DEFAULT_BYTES, 'standard', tool: 'architecture_health');
        self::assertSame(20, $whole->data['bounds']['limit'], 'nothing is cut from an answer that fits');

        $tight = BudgetedResult::fit($one, (int) $whole->meta['result_bytes'] - 60, 'standard', tool: 'architecture_health');

        foreach (self::SECTIONS as $section) {
            self::assertCount(1, $tight->data[$section], $section);
        }
        self::assertArrayNotHasKey('limit', $tight->data['bounds']);
        self::assertSame(1, $tight->data['bounds']['candidates_total']);
        self::assertSame(20, $tight->bounds['limit']);
    }

    /** Which boundaries a component is in goes next; its other facts stay. */
    #[Group('result')]
    public function testBoundariesGoBeforeAnOnlyRow(): void
    {
        $one = self::crowded(1, 0);
        $boundaries = ['boundary_' . str_repeat('a', 300), 'boundary_' . str_repeat('b', 300)];
        $one = $one->withData($one->data + [
            'component_legend' => ['hubs1' => ['kind' => 'class', 'boundaries' => $boundaries]],
            'boundary_legend' => array_fill_keys($boundaries, 'Core'),
        ]);
        $whole = BudgetedResult::fit($one, ResponseLimits::DEFAULT_BYTES, 'standard', tool: 'architecture_health');
        self::assertCount(2, $whole->data['boundary_legend']);

        $tight = BudgetedResult::fit($one, (int) $whole->meta['result_bytes'] - 800, 'standard', tool: 'architecture_health');

        foreach (self::SECTIONS as $section) {
            self::assertCount(1, $tight->data[$section], $section);
        }
        self::assertSame(['hubs1' => ['kind' => 'class']], $tight->data['component_legend']);
        self::assertSame([], $tight->data['boundary_legend']);
        self::assertSame(2, $tight->meta['dropped_items']['boundary_legend'] ?? null);
    }

    /** A cursor to a further page is worth less than a section's only row, save the first cursor. */
    #[Group('result')]
    public function testFurtherCursorsDoNotCostASectionItsRow(): void
    {
        $rows = self::crowded(200, 3500);
        $original = new ResultEnvelope(...array_replace(get_object_vars($rows), ['ranked' => ['hubs' => range(1, 200), 'static_hotspots' => range(1, 200)]]));
        $fit = static fn(ResultEnvelope $result): ResultEnvelope => BudgetedResult::fit($result, ResponseLimits::DEFAULT_BYTES, 'standard', tool: 'architecture_health');
        $first = $fit($rows);

        $reserved = BudgetedResult::reserve($original, $rows, $first, $fit, ResponseLimits::DEFAULT_BYTES);

        self::assertNotNull($reserved);
        self::assertNotSame([], $reserved->nextSteps);
        foreach (self::SECTIONS as $section) {
            self::assertNotSame([], $reserved->data[$section], $section);
        }
    }

    /** The limit still holds when even the only rows do not fit. */
    #[Group('result')]
    public function testOnlyRowsGiveWayToTheLimit(): void
    {
        $one = self::crowded(1, 0);
        $whole = BudgetedResult::fit($one, ResponseLimits::DEFAULT_BYTES, 'standard', tool: 'architecture_health');
        $bytes = (int) $whole->meta['result_bytes'] - 700;
        $fitted = BudgetedResult::fit($one, $bytes, 'standard', tool: 'architecture_health');

        self::assertLessThanOrEqual($bytes, $fitted->meta['result_bytes'] ?? PHP_INT_MAX);
        self::assertLessThan(4, array_sum(array_map(static fn(string $section): int => count($fitted->data[$section] ?? []), self::SECTIONS)));
    }
}
