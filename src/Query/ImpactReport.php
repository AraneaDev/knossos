<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use Knossos\Store\ChunkedInQuery;

/** Enrich a completed impact walk and present its evidence within the remaining budget. */
final readonly class ImpactReport extends AbstractArchitectureQueryService
{
    /**
     * The dependants counted one hop out, two, and three or more, each ring's
     * tests counted apart from its other members and those by the confidence
     * of their path.
     *
     * @param list<array<string, mixed>> $dependants
     * @param array<string, true> $tests classified sources saved on the incoming page
     * @return list<array{hop: int, count: int, tests: int, by_confidence: array{certain: int, probable: int, possible: int}}>
     */
    public function rings(array $dependants, array $tests): array
    {
        $rings = [];
        foreach ([1, 2, 3] as $hop) {
            $rings[$hop] = ['hop' => $hop, 'count' => 0, 'tests' => 0, 'by_confidence' => ['certain' => 0, 'probable' => 0, 'possible' => 0]];
        }
        foreach ($dependants as $row) {
            $hop = min(3, (int) $row['distance']);
            if (isset($tests[$row['node']['id']])) {
                ++$rings[$hop]['tests'];
                continue;
            }
            ++$rings[$hop]['count'];
            ++$rings[$hop]['by_confidence'][(string) $row['path_confidence']];
        }

        return array_values($rings);
    }

    /**
     * The answer when the symbol resolved to no component or to several.
     *
     * @param array<string, mixed> $project
     * @param list<array<string, mixed>> $candidates
     */
    public static function unresolved(array $project, string $symbol, array $candidates): ResultEnvelope
    {
        return ResultFactory::analysis(
            $project['id'],
            $project['active_scan_id'],
            $candidates === [] ? sprintf('No component matched "%s".', $symbol) : 'Impact analysis requires one unambiguous component.',
            ['query' => $symbol, 'candidates' => $candidates, 'dependants' => [], 'counts' => ['by_distance' => [], 'by_confidence' => ['certain' => 0, 'probable' => 0, 'possible' => 0]], 'entry_points' => []],
            evidence: [],
            warnings: [$candidates === [] ? self::UNMATCHED_ADVICE : self::AMBIGUOUS_ADVICE],
            answer: Answer::inconclusive($candidates === [] ? 'unmatched_target' : 'ambiguous_target'),
            presentation: QueryCoverage::lists(['candidates' => $candidates, 'dependants' => [], 'entry_points' => []]),
        );
    }

    /**
     * The impact_analysis envelope: the dependants with their roles and
     * boundaries, tallied by distance and confidence, and the entry points
     * among them.
     *
     * Only the first truncation reason is reported. The walk stops at the
     * deadline or at the result limit, whichever comes first, and a dropped
     * edge on some hub is the reason only when neither stopped it.
     *
     * @param array<string, mixed> $project
     * @param array<string, mixed> $target
     * @param list<array<string, mixed>> $dependants
     * @param array<string, mixed>|null $overflow Last observed row when the walk reached its bound.
     * @param array{max_depth: int, limit: int, timeout_ms: int, visited_states: int} $bounds
     */
    public function envelope(array $project, array $target, array $dependants, array $bounds, Truncation $truncation, ?array $overflow = null): ResultEnvelope
    {
        // A saved hop already has its source and proof. Enrich it only
        // while time remains, one bounded group of dependants at a time.
        $roleMap = $boundaryMap = [];
        foreach (array_chunk(array_column(array_column($dependants, 'node'), 'id'), ChunkedInQuery::SIZE) as $ids) {
            if ($this->budget?->spent()) {
                $truncation->add('time_limit');
                break;
            }
            $roleMap += $this->roles($ids);
            if ($this->budget?->spent()) {
                $truncation->add('time_limit');
                break;
            }
            $boundaryMap += $this->boundaryNames($ids);
        }
        foreach ($dependants as &$record) {
            $record['roles'] = $roleMap[$record['node']['id']] ?? [];
            $record['boundaries'] = $boundaryMap[$record['node']['id']] ?? [];
        }
        unset($record);
        $byDistance = [];
        $byConfidence = ['certain' => [], 'probable' => [], 'possible' => []];
        $entryPoints = [];
        $evidence = [];
        foreach ($dependants as $record) {
            $byDistance[$record['distance']][] = $record;
            $byConfidence[$record['path_confidence']][] = $record['node'];
            if ($this->isEntryPoint($record)) {
                $entryPoints[] = $record;
            }
            if ($record['via']['evidence'] !== null) {
                $evidence[] = ['dependant_id' => $record['node']['id']] + $record['via']['evidence'];
            }
        }
        ksort($byDistance, SORT_NUMERIC);
        $reasons = $truncation->reasons();
        // The pane's rings cover exactly the requested depth. Keep the
        // legacy flag scoped to cuts inside those rings until cutover.
        $legacyCuts = array_values(array_diff($reasons, ['depth_horizon']));
        $found = count($dependants) + (int) in_array('result_limit', $reasons, true);
        $answer = QueryCoverage::search($reasons, $found > 0);
        return ResultFactory::analysis(
            $project['id'],
            $project['active_scan_id'],
            $answer->state === 'inconclusive' ? QueryCoverage::cause($answer)
                : sprintf('Found %s%d potential static dependant%s within depth %d.', $reasons === [] ? '' : 'at least ', $found, $found === 1 ? '' : 's', $bounds['max_depth']),
            [
                'target' => $target,
                'dependants' => array_map(
                    static fn(array $r): array => ['node' => $r['node'], 'distance' => $r['distance'], 'path_confidence' => $r['path_confidence'], 'via' => $r['via']]
                        + (isset($r['via_member']) ? ['via_member' => $r['via_member']] : []),
                    $dependants,
                ),
                'counts' => [
                    'by_distance' => array_map('count', $byDistance),
                    'by_confidence' => array_map('count', $byConfidence),
                ],
                'entry_points' => $entryPoints,
                'bounds' => $bounds + ['truncation_reason' => $legacyCuts[0] ?? null],
            ],
            evidence: $evidence,
            warnings: ['Impact is a conservative static blast radius; it does not guarantee that a dependant will break.'],
            truncated: $legacyCuts !== [],
            answer: $answer,
            presentation: QueryCoverage::lists(['dependants' => $dependants, 'entry_points' => $entryPoints], ['dependants' => $found]),
            bounds: $bounds,
            ranked: $overflow === null ? [] : ['dependants' => [...$dependants, $overflow]],
        );
    }

    /**
     * Whether a dependant is a way into the system, by the definition the briefs share.
     *
     * @param array<string, mixed> $record
     */
    private function isEntryPoint(array $record): bool
    {
        return EntryPointCriteria::matches((string) $record['node']['kind'], array_column($record['roles'], 'role'));
    }
}
