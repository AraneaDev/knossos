<?php

declare(strict_types=1);

namespace Knossos\Result;

/** Project the original, uncompressed graph records to source-free page rows. */
final class PageRows
{
    /** Use the full producer ranking when available, otherwise the original pre-fit rows.
     * @return list<mixed>
     */
    public static function list(ResultEnvelope $original, string $section): array
    {
        if (isset($original->ranked[$section])) {
            return $original->ranked[$section];
        }
        if ($section === 'evidence') {
            return $original->evidence;
        }
        if (!isset($original->presentation[$section]) || preg_match('/(^|\.)(changed_files|unresolved_files)$/D', $section)) {
            return [];
        }
        if (preg_match('/^cycles\.(\d+)\.members$/D', $section, $match) && isset($original->ranked['cycles'][$match[1]])) {
            return $original->ranked['cycles'][$match[1]];
        }
        $rows = $original->ranked + $original->data;
        foreach (explode('.', $section) as $key) {
            $rows = $rows[$key] ?? null;
        }
        return is_array($rows) && array_is_list($rows) ? $rows : [];
    }

    /** Carry the nearest enclosing section verdict alongside the aggregate. */
    public static function answer(ResultEnvelope $original, string $section): ?Answer
    {
        $name = str_starts_with($section, 'file.tests.') ? 'tests' : explode('.', $section)[0];
        $record = $original->data[$name]['answer'] ?? $original->data['sections'][$name] ?? null;
        return is_array($record) && isset($record['state'], $record['reasons']) ? PageScope::verdict($record) : null;
    }

    /**
     * Project one row at a time inside the store's allocation guard. Unknown
     * shapes still face its independent field and value checks.
     */
    public static function project(mixed $row, string $name): mixed
    {
        if (!is_array($row)) {
            return match ($name) {
                'hubs', 'static_hotspots' => ['component_id' => $row],
                'added', 'removed', 'changed', 'moved' => ['id' => str_replace("\0", ':', $row)],
                default => $row,
            };
        }
        if (in_array($name, ['violations', 'violations_touching_change'], true) && array_is_list($row)) {
            return ['edge_id' => $row[1], 'rule_id' => $row[0]];
        }
        if ($name === 'items' && isset($row['path'], $row['distance']) && !isset($row['reason_code'])) {
            return ['path' => $row['path'], 'distance' => $row['distance']];
        }
        if ($name === 'evidence') {
            if (isset($row['path'], $row['via'])) {
                return ['path' => $row['path'], 'start_line' => null, 'end_line' => null];
            }
            return array_intersect_key($row, array_flip(['occurrence_id', 'path', 'start_line', 'end_line', 'line', 'component_id', 'edge_id', 'file_id', 'source_id', 'target_id', 'kind']));
        }
        if ($name === 'paths' && isset($row['nodes'], $row['hops'])) {
            return [
                'nodes' => array_map(self::descriptor(...), $row['nodes']),
                'edges' => array_map(static fn(array $hop): array => array_intersect_key($hop, array_flip(['edge_id', 'source_id', 'target_id', 'kind', 'confidence'])), $row['hops']),
            ];
        }
        if ($name === 'cycles' && array_is_list($row)) {
            return ['size' => count($row), 'members' => $row];
        }
        if (isset($row['node']['id'])) {
            $ranking = $name === 'impacted_components' ? self::relevance($row) : [];
            return ['node' => self::descriptor($row['node'])] + $ranking + array_intersect_key($row, array_flip(['distance', 'path_confidence', 'path', 'start_line', 'roles', 'boundaries']));
        }
        if (isset($row['boundary']['id'], $row['score'])) {
            return ['boundary_id' => $row['boundary']['id'], 'name' => $row['boundary']['name'], 'score' => $row['score']] + self::relevance($row);
        }
        if (isset($row['component']['id'])) {
            $risk = $name === 'risk_ranking' ? array_intersect_key($row, array_flip(['path_confidence', 'fan_in', 'factors', 'change_signals'])) : [];
            return $risk + ['component' => self::descriptor($row['component'])] + array_intersect_key($row, array_flip(['id', 'kind', 'score', 'confidence', 'distance', 'relative_path', 'reachability', 'reason_code']));
        }
        if (isset($row['relationship']['id'], $row['policy_id'])) {
            return ['edge_id' => $row['relationship']['id'], 'rule_id' => $row['policy_id']];
        }
        return self::item($row, $name);
    }

    /**
     * Strip free text from findings and return only stable references.
     * @param array<array-key, mixed> $row
     * @return array<array-key, mixed>
     */
    private static function item(array $row, string $name): array
    {
        unset($row['attributes'], $row['signature'], $row['declared_in']);
        if (array_key_exists('attributes_json', $row) || $name === 'related_members') {
            $ranking = $name === 'usages' ? self::relevance($row) + ['test' => (bool) ($row['in_test'] ?? false), 'path' => $row['relative_path']] : [];
            return self::descriptor($row) + $ranking + array_intersect_key($row, array_flip(['component_id', 'source_id', 'target_id', 'edge_id', 'relative_path', 'start_line', 'end_line', 'via_supertype']));
        }
        if (isset($row['file']) && in_array($name, ['items', 'unmatched', 'unparsable', 'doubles', 'added', 'removed'], true)) {
            return ['path' => $row['file']] + array_intersect_key($row, array_flip(['id', 'line', 'rule_id', 'category', 'confidence']));
        }
        if ($name === 'usages' && isset($row['source']['id'])) {
            $row['source_id'] = $row['source']['id'];
            unset($row['source']);
        }
        if ($name === 'dead_code_candidates' && is_string($row['component'] ?? null)) {
            return ['canonical_name' => $row['component']] + array_intersect_key($row, array_flip(['kind', 'path', 'line', 'confidence', 'reachability', 'reason_code']));
        }
        if ($name === 'diagnostics') {
            return array_intersect_key($row, array_flip(['severity', 'code', 'path', 'line']));
        }
        if ($name === 'boundaries' || $name === 'annotations') {
            return array_intersect_key($row, array_flip(['id', 'name', 'canonical_name', 'kind', 'source']));
        }
        if ($name === 'snapshots' && isset($row['scan_id'])) {
            return ['id' => $row['scan_id']] + array_intersect_key($row, ['status' => true]);
        }
        if (isset($row['id']) && (isset($row['before']) || isset($row['after']))) {
            return ['id' => str_replace("\0", ':', $row['id'])];
        }
        if (isset($row['from_id'], $row['to_id'])) {
            return ['source_id' => $row['from_id'], 'target_id' => $row['to_id']];
        }
        return $row;
    }

    /**
     * Preserve the same ranking evidence on a retained row.
     * @param array<array-key,mixed> $row
     * @return array<array-key,mixed>
     */
    private static function relevance(array $row): array
    {
        return array_intersect_key($row, array_flip([
            'occurrence_id', 'reason_code', 'confidence', 'path', 'score', 'coupling_score', 'seed_path', 'covered_days', 'history_reasons',
            'seed_commits', 'related_commits', 'shared_commits', 'union_commits', 'bulk_commits', 'formatting_edits', 'unclassified_edits',
        ]));
    }

    /**
     * Identify a graph node without attributes or signatures.
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private static function descriptor(array $node): array
    {
        return array_intersect_key($node, array_flip(['id', 'kind', 'canonical_name', 'display_name', 'confidence', 'origin']));
    }
}
