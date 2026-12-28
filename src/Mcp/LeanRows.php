<?php

declare(strict_types=1);

namespace Knossos\Mcp;

use Knossos\Result\ResultEnvelope;

/**
 * Short rows for the lists an agent reads most.
 *
 * Clients cut long tool results, some at 4096 bytes, and an agent that loses
 * the list falls back to guessing from a text search. So a compact answer
 * states the ordinary value of each field once, in `data.row_defaults`, and a
 * row only carries what differs from it. The full profile keeps every field.
 */
final class LeanRows
{
    private const DEPENDANT = ['path_confidence' => 'certain', 'via' => 'calls'];

    /** Tool => dotted list => the ordinary value of each field. */
    private const LISTS = [
        'list_usages' => ['usages' => ['kind' => 'calls', 'confidence' => 'certain', 'test' => false, 'reason_code' => 'direct_reference']],
        'impact_analysis' => ['dependants' => self::DEPENDANT],
        'change_impact' => ['static_impact.dependants' => self::DEPENDANT, 'risk_ranking' => ['path_confidence' => 'certain', 'reason_code' => 'risk']],
        'changed_files_impact' => ['impacted_components' => self::DEPENDANT, 'direct_components' => ['confidence' => 'certain']],
        'test_impact' => ['test_files' => ['path_confidence' => 'certain', 'reason_code' => 'structural', 'edge_kind' => 'calls']],
        'inspect_component' => ['component.outgoing' => ['confidence' => 'certain'], 'component.incoming' => ['confidence' => 'certain']],
    ];

    /** Tools whose rows name their own path and line, which the evidence list would send twice. */
    private const OWN_PLACES = ['list_usages' => 'usages', 'test_impact' => 'test_files', 'changed_files_impact' => 'direct_components'];

    /** A legend entry that says no more than this adds nothing to the name. */
    private const PLAIN_NODE = ['kind' => 'method', 'confidence' => 'certain'];

    /** What a class contains is for inspect_component, not for each name in a list. */
    private const LEGEND_BULK = ['scanner' => true, 'scanner_local_id' => true, 'member_names' => true, 'fields' => true, 'php_attributes' => true];

    private function __construct() {}

    /**
     * Whether a profile gets the short form. `detailed` shows more rows of the
     * two caller lists, not longer ones: at full length they outgrew the client.
     */
    public static function wanted(string $toolName, string $profile): bool
    {
        return in_array($profile, ['minimal', 'standard'], true)
            || ($profile === 'detailed' && in_array($toolName, ['list_usages', 'impact_analysis'], true));
    }

    /** Leave the evidence list out when the rows themselves name every place in it. */
    public static function withoutRepeatedEvidence(ResultEnvelope $envelope, string $toolName): ResultEnvelope
    {
        if ($toolName === 'impact_analysis') {
            return self::placedDependants($envelope);
        }

        return ($envelope->data[self::OWN_PLACES[$toolName] ?? ''] ?? []) !== [] ? $envelope->withoutEvidence() : $envelope;
    }

    /**
     * Put each dependant's own path and line on its row, when the evidence names
     * one for all of them. Two that share a name keep the evidence, whose ids
     * tell them apart.
     */
    private static function placedDependants(ResultEnvelope $envelope): ResultEnvelope
    {
        $places = [];
        foreach ($envelope->evidence as $entry) {
            if (isset($entry['dependant_id'], $entry['path'], $entry['start_line'])) {
                $places[$entry['dependant_id']] ??= ['path' => $entry['path'], 'start_line' => $entry['start_line']];
            }
        }
        $missing = false;
        $place = static function (mixed $row) use ($places, &$missing): mixed {
            $found = $places[$row['node']['id'] ?? ''] ?? null;
            $missing = $missing || $found === null;

            return $found === null ? $row : $row + $found;
        };
        $data = $envelope->data;
        $data['dependants'] = array_map($place, $data['dependants'] ?? []);
        $ranked = $envelope->ranked;
        if (isset($ranked['dependants'])) {
            $ranked['dependants'] = array_map($place, $ranked['dependants']);
        }

        $names = array_map(static fn(mixed $row): string => (string) ($row['node']['canonical_name'] ?? ''), $data['dependants']);
        $shared = count(array_unique($names)) < count($names);

        return $missing || $shared || $names === [] ? $envelope : $envelope->withData($data, $ranked)->withoutEvidence();
    }

    /** Shorten the legend, the counters and the rows of an already compressed answer. */
    public static function apply(ResultEnvelope $envelope, string $toolName): ResultEnvelope
    {
        if ($toolName === 'snapshot_diff') {
            // Each change list has its counts in `data`; one that found nothing needs no second zero.
            $envelope = $envelope->with(presentation: array_filter($envelope->presentation, static fn(array $list): bool => ($list['found'] ?? null) !== 0));
        }
        $data = self::leanLegend($envelope->data);
        if ($toolName === 'architecture_health' && is_array($data['bounds'] ?? null)) {
            // Some twenty counters, mostly zero, would push out the findings.
            $data['bounds'] = array_filter($data['bounds'], static fn(mixed $count): bool => $count !== 0);
        }
        if ($toolName === 'suggest_location' && is_array($data['candidates'] ?? null)) {
            $data['candidates'] = array_map(self::candidate(...), $data['candidates']);
        }
        if ($toolName === 'change_impact') {
            $data = self::risk($data);
        }
        $stated = [];
        foreach (self::LISTS[$toolName] ?? [] as $list => $defaults) {
            if (self::shorten($data, explode('.', $list), $defaults)) {
                $stated[$list] = $defaults;
            }
        }
        if ($stated !== []) {
            $data = ['row_defaults' => count(self::LISTS[$toolName]) === 1 ? reset($stated) : $stated] + $data;
            if (isset($data['component_legend'])) {
                $data['component_legend'] = array_filter($data['component_legend'], static fn(array $node): bool => array_diff_key($node, self::PLAIN_NODE) !== [] || array_diff_assoc($node, self::PLAIN_NODE) !== []);
                if ($data['component_legend'] === []) {
                    unset($data['component_legend']);
                }
            }
        }

        return $data === $envelope->data ? $envelope : $envelope->withData($data);
    }

    /**
     * The risk ranking keeps its formula and what it counted, not each weight
     * worked out from them, nor the state of the history index.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function risk(array $data): array
    {
        $drop = [
            'git' => ['generation' => true, 'head' => true, 'cutoff' => true, 'reason' => true],
            'ordering' => ['order' => true, 'context_only' => true],
        ];
        foreach ($drop as $key => $fields) {
            if (is_array($data[$key] ?? null)) {
                $data[$key] = array_diff_key($data[$key], $fields);
            }
        }
        if (is_array($data['risk_ranking'] ?? null)) {
            $data['risk_ranking'] = array_map(static fn(mixed $row): mixed => is_array($row) ? array_diff_key($row, ['factors' => true]) : $row, $data['risk_ranking']);
        }

        return $data;
    }

    /**
     * Shorten the rows of the list at this path; false when it holds none.
     *
     * @param array<array-key, mixed> $data
     * @param list<string> $path
     * @param array<string, mixed> $defaults
     */
    private static function shorten(array &$data, array $path, array $defaults): bool
    {
        $key = array_shift($path);
        if (!is_array($data[$key] ?? null) || $data[$key] === []) {
            return false;
        }
        if ($path !== []) {
            return self::shorten($data[$key], $path, $defaults);
        }
        $data[$key] = array_map(static fn(mixed $row): mixed => is_array($row) ? self::row($row, $defaults) : $row, $data[$key]);

        return true;
    }

    /**
     * A place to put a file: its boundary, its score and what already lives there, by name.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function candidate(array $row): array
    {
        if (is_array($row['factors'] ?? null)) {
            $row['factors'] = array_filter($row['factors'], static fn(mixed $factor): bool => $factor !== 0);
        }
        if (is_array($row['related_members'] ?? null)) {
            $row['related_members'] = array_map(static fn(mixed $member): mixed => $member['canonical_name'] ?? $member, $row['related_members']);
        }

        return $row;
    }

    /**
     * Drop what repeats the name, lists a class's contents or says "nothing".
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function leanLegend(array $data): array
    {
        if (!is_array($data['component_legend'] ?? null)) {
            return $data;
        }
        foreach ($data['component_legend'] as $name => $node) {
            unset($node['origin']);
            $node['attributes'] = array_filter(
                array_diff_key($node['attributes'] ?? [], self::LEGEND_BULK),
                static fn(mixed $value): bool => !in_array($value, [null, false, []], true),
            );
            if ($node['attributes'] === []) {
                unset($node['attributes']);
            }
            $data['component_legend'][$name] = $node;
        }

        return $data;
    }

    /**
     * One row without its ordinary values, its edge id and its empty fields.
     *
     * @param array<array-key, mixed> $row
     * @param array<string, mixed> $defaults
     * @return array<array-key, mixed>
     */
    private static function row(array $row, array $defaults): array
    {
        foreach ($defaults as $key => $value) {
            if (array_key_exists($key, $row) && $row[$key] === $value) {
                unset($row[$key]);
            }
        }
        unset($row['occurrence_id'], $row['origin']);
        if (($row['attributes'] ?? null) === []) {
            unset($row['attributes']);
        }
        // A relationship's id is an edge id, which no tool takes as an input.
        if (isset($row['component'], $row['evidence']['path'])) {
            $row += $row['evidence'];
            unset($row['id'], $row['evidence']);
        }
        if (isset($row['start_line']) && ($row['end_line'] ?? null) === $row['start_line']) {
            unset($row['end_line']);
        }

        return $row;
    }
}
