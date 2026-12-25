<?php

declare(strict_types=1);

namespace Knossos\Result;

/** Keep usage counts and caveats consistent when display limits shorten a page. */
final class UsagePresentation
{
    /**
     * Separate counted matches from the rows read for this query and its pages.
     * @param array<string, mixed> $bounds
     */
    public static function summary(string $target, array $bounds): string
    {
        $total = $bounds['total_matched'];
        $shown = $bounds['total_shown'];
        $observed = $bounds['observed'];
        $unit = $bounds['count_unit'] ?? null;
        $more = ($bounds['limit'] ?? 0) >= 500 ? 'For more, narrow the search.' : 'For more, rerun with a larger limit.';
        return sprintf(
            '%sFound %d %s%s of %s, %d outside tests%s.%s Static references only. Indirect calls through strings, reflection or dynamic dispatch are not resolved.',
            $unit === null ? '' : self::warning($bounds) . ' ',
            $total,
            match ($unit) {
                'graph_edges' => 'graph edge',
                'usage_observations' => 'usage observation',
                default => 'usage site',
            },
            $total === 1 ? '' : 's',
            $target,
            $bounds['outside_tests'],
            $shown < $total ? "; showing $shown" : '',
            $observed < $total ? " $observed observed. $more" : '',
        );
    }

    /**
     * Describe the evidence behind the usage count across response profiles.
     * @param array<string,mixed> $bounds
     */
    public static function warning(array $bounds): string
    {
        return match ($bounds['count_unit'] ?? null) {
            'graph_edges' => 'Strict redaction removed site metadata, so repeated calls and constructions may share an edge.',
            'usage_observations' => 'Some call evidence is inferred or lacks a byte location. It counts once only where no matching located site exists. Exact site counts are unknown.',
            default => 'Usage sites are static occurrences; dynamic dispatch, reflection, and string-based references are not resolved.',
        };
    }
}
