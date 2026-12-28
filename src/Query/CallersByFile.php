<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;

/**
 * impact_analysis grouped by file: every dependant outside the tests by name,
 * line and distance, and the tests as a count with the nearest files.
 *
 * One row per dependant repeats a namespace and a path each time, so a few
 * levels of callers outgrew the answer and most of them were left out. A file
 * row names its path once and holds its callers in a map, which the byte
 * budget never cuts halfway: a row is there in full or it is not there.
 */
final readonly class CallersByFile
{
    /** Test files named in the answer; test_impact lists and ranks them all. */
    private const NEAREST_TEST_FILES = 2;

    /** Static helpers only. */
    private function __construct() {}

    /**
     * The same answer with its dependants grouped. The depth the caller asked
     * for is the question, so a dependant further out is a note, not a gap.
     *
     * @param array<string, string> $paths file per dependant id
     * @param array<string, true> $tests ids of dependants that are tests
     */
    public static function present(ResultEnvelope $envelope, array $paths, array $tests): ResultEnvelope
    {
        $files = $testFiles = [];
        $testCallers = 0;
        foreach ($envelope->data['dependants'] as $row) {
            $id = (string) $row['node']['id'];
            $path = $paths[$id] ?? (string) ($row['via']['evidence']['path'] ?? '');
            if (isset($tests[$id])) {
                ++$testCallers;
                $testFiles[$path] = min($testFiles[$path] ?? PHP_INT_MAX, $row['distance']);
                continue;
            }
            $files[$path][] = $row;
        }
        $names = [];
        foreach ([$envelope->data['target'], ...array_column($envelope->data['dependants'], 'node')] as $node) {
            $names[(string) ($node['id'] ?? '')] = self::short((string) ($node['canonical_name'] ?? ''));
        }
        $callers = [];
        foreach ($files as $path => $rows) {
            $callers[] = ['path' => (string) $path, 'callers' => self::labels((string) $path, $rows, $names)];
        }
        asort($testFiles, SORT_NUMERIC);

        $data = $envelope->data;
        $maxDepth = $data['bounds']['max_depth'];
        // The distances are on the callers and the envelope has the bounds; twice would cost callers.
        unset($data['dependants'], $data['counts'], $data['bounds']);
        $deeper = $envelope->answer !== null && in_array('depth_horizon', $envelope->answer->reasons, true);
        $reasons = array_values(array_diff($envelope->answer->reasons ?? [], ['depth_horizon']));
        $data = [
            'target' => $data['target'],
            'callers_format' => 'caller:line => distance, method it calls. Resolved by type: same-named methods of other classes are left out.',
            'callers' => $callers,
            'test_callers' => ['found' => $testCallers, 'files' => count($testFiles), 'nearest_files' => array_map(strval(...), array_slice(array_keys($testFiles), 0, self::NEAREST_TEST_FILES))],
            'more_beyond_max_depth' => $deeper,
            'entry_points' => array_map(static fn(array $entry): string => (string) $entry['node']['canonical_name'], $data['entry_points']),
        ] + $data;
        $total = count($envelope->data['dependants']);
        $answer = QueryCoverage::search($reasons, $total > 0);

        return ResultFactory::analysis(
            $envelope->projectId,
            $envelope->snapshotId,
            $answer->state === 'inconclusive' ? $envelope->summary : sprintf(
                'Found %s%d potential static dependant%s within depth %d: %d in %d file%s, and %d in tests.%s',
                $reasons === [] ? '' : 'at least ',
                $total,
                $total === 1 ? '' : 's',
                $maxDepth,
                $total - $testCallers,
                count($callers),
                count($callers) === 1 ? '' : 's',
                $testCallers,
                $deeper ? ' More exist beyond this depth.' : '',
            ),
            $data,
            evidence: [],
            warnings: $envelope->warnings,
            truncated: $envelope->truncated,
            answer: $answer,
            presentation: QueryCoverage::lists(['callers' => $callers, 'entry_points' => $data['entry_points']]),
            bounds: $envelope->bounds,
        );
    }

    /**
     * One file's dependants as `name:line`, nearest first. The class is named
     * when the file does not already say it, and an edge that is not a certain
     * call says what it is.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, string> $names short name per id of the target and of every dependant
     * @return array<string, string>
     */
    private static function labels(string $path, array $rows, array $names): array
    {
        $labels = [];
        foreach ($rows as $row) {
            $name = (string) $row['node']['canonical_name'];
            $name = self::short($name);
            $own = pathinfo($path, PATHINFO_FILENAME) . '::';
            $name = str_starts_with($name, $own) ? substr($name, strlen($own)) : $name;
            $line = $row['via']['evidence']['start_line'] ?? null;
            $kind = (string) ($row['via']['kind'] ?? 'calls');
            $notes = array_diff([$kind, (string) $row['path_confidence']], ['calls', 'certain']);
            if (isset($row['via_member'])) {
                $notes[] = 'via ' . $row['via_member'];
            }
            $suffix = ($line === null ? '' : ':' . $line) . ($notes === [] ? '' : ' [' . implode(', ', $notes) . ']');
            // Two classes of one short name in one file: the second goes by its full name.
            $label = isset($labels[$name . $suffix]) ? $row['node']['canonical_name'] . $suffix : $name . $suffix;
            $labels[$label] = trim($row['distance'] . ' ' . ($names[$row['via']['target_id'] ?? ''] ?? ''));
        }
        asort($labels, SORT_NUMERIC);

        return $labels;
    }

    /** A canonical name without its namespace. */
    private static function short(string $name): string
    {
        return substr($name, (int) strrpos('\\' . $name, '\\'));
    }
}
