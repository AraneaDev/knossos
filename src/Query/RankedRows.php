<?php

declare(strict_types=1);

namespace Knossos\Query;

/**
 * The figures behind a health ranking, by component: what a page past the
 * first shows of a row, without walking the graph again.
 *
 * @phpstan-type Figures array{int, int, int, int}
 */
final class RankedRows
{
    /** @param array<string, Figures> $figures in, out, cross-boundary degree and score, by component id */
    public function __construct(private array $figures = []) {}

    /**
     * Take over the walk's compact vectors.
     *
     * @param array<string, int> $index
     * @param array{in: list<int>, out: list<int>, cross: list<int>} $metrics
     * @param array<int, int> $scores
     */
    public function capture(array $index, array $metrics, array $scores): void
    {
        foreach ($index as $id => $i) {
            $this->figures[$id] = [$metrics['in'][$i], $metrics['out'][$i], $metrics['cross'][$i], $scores[$i] ?? 0];
        }
    }

    /**
     * The row of `$id` as `$section`, `hubs` or `hotspots`, lists it.
     *
     * @return array<string, mixed>
     */
    public function row(string $id, string $section): array
    {
        [$in, $out, $cross, $score] = $this->figures[$id];
        $row = ['component_id' => $id, 'in_degree' => $in, 'out_degree' => $out, 'cross_boundary_degree' => $cross];

        return $section === 'hotspots' ? $row + ['score' => $score] : $row;
    }

    /**
     * The figures of `$ids` alone, to build another of these from.
     *
     * @param list<string> $ids
     * @return array<string, Figures>
     */
    public function of(array $ids): array
    {
        return array_intersect_key($this->figures, array_flip($ids));
    }
}
