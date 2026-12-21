<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Result\Answer;
use Knossos\Result\Presentation;

/** Producers supply only reasons that prevented reading the requested scope. */
final class QueryCoverage
{
    /**
     * Separate counted matches from the rows read for this query and its pages.
     * @param array<string, mixed> $bounds
     */
    public static function usageSummary(string $target, array $bounds): string
    {
        $total = $bounds['total_matched'];
        $shown = $bounds['total_shown'];
        $observed = $bounds['observed'];
        $unit = $bounds['count_unit'] ?? null;
        $more = ($bounds['limit'] ?? 0) >= 500 ? 'For more, narrow the search.' : 'For more, rerun with a larger limit.';
        return sprintf(
            '%sFound %d %s%s of %s, %d outside tests%s.%s Static references only. Indirect calls through strings, reflection or dynamic dispatch are not resolved.',
            $unit === null ? '' : self::usageWarning($bounds) . ' ',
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
    public static function usageWarning(array $bounds): string
    {
        return match ($bounds['count_unit'] ?? null) {
            'graph_edges' => 'Strict redaction removed site metadata, so repeated calls and constructions may share an edge.',
            'usage_observations' => 'Some call evidence is inferred or lacks a byte location. It counts once only where no matching located site exists. Exact site counts are unknown.',
            default => 'Usage sites are static occurrences; dynamic dispatch, reflection, and string-based references are not resolved.',
        };
    }

    /** Lead an incomplete summary with the reason the search stopped. */
    public static function cause(Answer $answer): string
    {
        return match ($answer->reasons[0] ?? null) {
            'fixture_limit' => 'The fixture limit left some files unchecked.',
            'unreadable_fixtures' => 'Some fixture files could not be read or parsed.',
            'type_limit' => 'The type limit prevented fixture matching.',
            'row_cap' => 'The row limit prevented a complete read of test facts.',
            'queue_limit' => 'The flow queue filled before every path could be checked.',
            'time_limit' => 'The time limit expired before the search finished.',
            'unresolved_files' => $answer->state === 'inconclusive' ? 'None of the supplied paths resolved to components.' : 'Some supplied paths did not resolve to components.',
            'depth_horizon' => 'The depth limit left deeper paths unchecked.',
            'edge_limit', 'edge_page_limit' => 'The edge limit left relationships unchecked.',
            'node_limit', 'visit_limit' => 'The node limit left components unchecked.',
            'baseline_has_no_test_findings' => 'The baseline lacks test findings.',
            default => 'The search stopped before it could check the full scope.',
        };
    }

    /**
     * Distinguish an exhausted search from surviving evidence or a blocked query.
     * @param list<string> $reasons
     */
    public static function search(array $reasons, bool $hasEvidence): Answer
    {
        if ($reasons === []) {
            return Answer::complete();
        }
        return $hasEvidence ? Answer::partial(...$reasons) : Answer::inconclusive(...$reasons);
    }

    /**
     * Unsliced lists are exact. Supply observed counts for each sliced list.
     *
     * @param array<string, mixed> $data
     * @param array<string, int> $found
     * @return array<string, array{found: int, shown: int, more: bool}>
     */
    public static function lists(array $data, array $found = [], string $prefix = ''): array
    {
        $presentation = [];
        foreach ($data as $name => $rows) {
            if ($name !== 'truncation_reasons' && is_array($rows) && array_is_list($rows)) {
                $presentation[$prefix . $name] = Presentation::list($found[$name] ?? count($rows), count($rows));
            }
        }
        return $presentation;
    }

    /**
     * Show up to three route names per file and preserve their original counts.
     * @param list<array{path: string, distance: int, via: list<string>}> $files
     * @return array<string, array{found: int, shown: int, more: bool}>
     */
    public static function routePreviews(array &$files, string $list): array
    {
        $routes = [];
        foreach ($files as $index => &$file) {
            $found = count($file['via']);
            $file['via'] = array_slice($file['via'], 0, 3);
            $routes["$list.$index.via"] = Presentation::list($found, count($file['via']));
        }
        return $routes;
    }
}
