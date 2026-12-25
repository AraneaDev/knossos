<?php

declare(strict_types=1);

namespace Knossos\Result;

/** Public qualifications for query results. Internal readers still consume the producer's records. */
final class AnalyticalProjection
{
    /** Prefix claims that apply only to the named snapshot. */
    public static function prefix(?string $state): string
    {
        return in_array($state, ['stale', 'unverified'], true) ? "Snapshot only ($state). " : '';
    }

    /**
     * Remove superseded coverage fields from query records. Leave opaque content,
     * machine artifacts and lifecycle state inside scan records alone.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public static function data(array $record): array
    {
        unset($record['status'], $record['partial'], $record['complete'], $record['test_findings']['status']);
        if (isset($record['file']['tests']['more'])) {
            unset($record['file']['tests']['more']);
        }
        return self::clean($record);
    }

    /**
     * Only follow the known coverage-bearing records. In particular a component
     * name, language or user-defined attribute may itself be "truncated".
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function clean(array $record): array
    {
        if (isset($record['answer']['state'])) {
            unset($record['status'], $record['complete'], $record['partial'], $record['indeterminate'], $record['indeterminate_reason']);
        }
        unset(
            $record['truncated'], $record['truncation_reasons'], $record['truncation_reason'],
            $record['files_truncated'], $record['cycle_scan_truncated'], $record['within_type_truncated'],
            $record['candidates_truncated'], $record['candidate_truncation_reasons'],
            $record['changes_truncated'], $record['available_truncated'], $record['time_limited'],
        );
        foreach (['bounds', 'limits', 'pagination', 'git', 'static_impact', 'change', 'policy_check', 'quality_gate', 'cycles_touching_change', 'test_findings', 'release_notes'] as $name) {
            if (is_array($record[$name] ?? null)) {
                $record[$name] = self::clean($record[$name]);
            }
        }
        foreach (['series', 'checks', 'cycles'] as $name) {
            if (is_array($record[$name] ?? null)) {
                $record[$name] = array_map(self::clean(...), $record[$name]);
            }
        }
        return $record;
    }

    /**
     * Count displayed evidence and recompute visible rows after compaction.
     * A child of a dropped row has no remaining address in the result.
     *
     * @param array<string, int> $dropped
     * @return array<string, array{found: int, shown: int, more: bool}>
     */
    public static function presentation(ResultEnvelope $result, array $dropped, int $total): array
    {
        $counts = $result->presentation;
        foreach ($result->data['new_cycle_members'] ?? [] as $index => $cycle) {
            $counts["new_cycle_members.$index.members"] = Presentation::list($cycle['size'], count($cycle['members']));
        }
        foreach ($dropped as $name => $omitted) {
            $counts[$name] ??= Presentation::list($omitted, 0);
        }
        $counts['evidence'] = Presentation::list($total, count($result->evidence));
        foreach ($counts as $name => $count) {
            if ($name === 'evidence') {
                continue;
            }
            $rows = $result->data;
            foreach (explode('.', $name) as $key) {
                if (!is_array($rows) || !isset($rows[$key])) {
                    if (ctype_digit($key)) {
                        unset($counts[$name]);
                    } else {
                        $counts[$name] = Presentation::list($count['found'], 0);
                    }
                    continue 2;
                }
                $rows = $rows[$key];
            }
            if (is_array($rows)) {
                $found = isset($dropped[$name]) && !isset($result->presentation[$name])
                    ? max($count['found'], count($rows) + $dropped[$name]) : $count['found'];
                $counts[$name] = Presentation::list(max($found, count($rows)), count($rows));
            }
        }
        return $counts;
    }
}
