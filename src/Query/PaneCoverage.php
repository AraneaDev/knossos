<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Result\Answer;
use Knossos\Result\OperationKinds;
use Knossos\Result\Presentation;
use Knossos\Result\ResultEnvelope;
use PDO;

/** Pane format 2 keeps the native command status and projects coverage before previews lose counts. */
final class PaneCoverage
{
    /**
     * Attach versioned facts to analytical reads and preserve native command statuses.
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function project(string $command, array $data, ?PDO $pdo): array
    {
        if (OperationKinds::for('pane', $command) !== 'projection') {
            return $data;
        }
        $status = $data['status'];
        $sections = $data['sections'] ?? [];
        $lists = $data['presentation'] ?? [];
        if ($status === 'ok' || $status === 'no-snapshot') {
            self::details($command, $data, $sections, $lists);
            $sections = $sections ?: [$command => Answer::complete()];
        } elseif (!in_array($command, ['churn', 'file-detail'], true) || $sections === []) {
            $sections = [$command => Answer::inconclusive($status === 'unscanned' ? 'missing_graph' : str_replace('-', '_', $status))];
        }
        if ($status === 'unscanned') {
            $data['freshness'] = ['state' => 'not_applicable'];
            $data['guidance'] = 'Scan the project with knossos scan.';
        }
        $data['freshness'] ??= $pdo === null ? ['state' => 'not_applicable'] : self::freshness($pdo, $data);
        if (isset($data['freshness']['drifted'])) {
            $lists['freshness.drifted'] = Presentation::list($data['freshness']['drift_files'], count($data['freshness']['drifted']));
        }
        $data = self::facts($sections, $lists) + $data;
        $data['presentation'] = (object) $lists;
        return self::wire($data);
    }

    /**
     * Qualify the same graph snapshot the pane read.
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function freshness(PDO $pdo, array $data): array
    {
        if (!isset($data['snapshot_id'], $data['project_id'])) {
            return ['state' => 'not_applicable'];
        }
        $snapshot = (new StalenessProbe($pdo))->snapshot($data['project_id']);
        $probe = $snapshot->forScan($data['snapshot_id']);
        return ['state' => $probe['state'] ?? 'unverified', 'age_seconds' => $probe['age_seconds'] ?? null];
    }

    /**
     * Aggregate requested sections and serialize each local answer for the cache.
     * @param array<string, mixed> $sections
     * @param array<string, mixed> $lists
     * @return array<string, mixed>
     */
    private static function facts(array $sections, array $lists): array
    {
        $answers = [];
        foreach ($sections as $name => $section) {
            $answers[$name] = $section instanceof Answer ? $section : match ($section['state']) {
                'complete' => Answer::complete(),
                'partial' => Answer::partial(...$section['reasons']),
                'not_evaluated' => Answer::notEvaluated($section['reasons'][0]),
                default => Answer::inconclusive(...$section['reasons']),
            };
        }
        return [
            'pane_format' => 2,
            'answer' => Answer::aggregate($answers)->jsonSerialize(),
            'sections' => array_map(static fn(Answer $a): array => $a->jsonSerialize(), $answers),
            'presentation' => $lists,
        ];
    }

    /**
     * Extract per-list counts before removing the producer’s internal fields.
     * @param array<string, mixed> $data
     * @param array<string, mixed> $sections
     * @param array<string, mixed> $lists
     */
    private static function details(string $command, array $data, array &$sections, array &$lists): void
    {
        switch ($command) {
            case 'component-detail':
                foreach (['uses', 'used_by'] as $name) {
                    $side = $data['component'][$name];
                    $sections[$name] = QueryCoverage::search($side['truncated'] ? ['relationship_limit'] : [], $side['count'] > 0);
                    $lists["component.$name.items"] = Presentation::list($side['count'], count($side['items']));
                }
                break;
            case 'file-detail':
                foreach (['uses', 'dependents', 'components'] as $name) {
                    $side = $data['file'][$name];
                    $lists["file.$name.items"] = Presentation::list($side['count'], count($side['items']));
                }
                break;
            case 'boundary-couplings':
                $sections['couplings'] = QueryCoverage::search($data['truncation_reasons'], $data['edges'] > 0);
                break;
            case 'branch-diff':
                $sections['comparison'] = $data['status'] === 'ok' ? Answer::complete() : Answer::inconclusive('missing_baseline');
                if ($data['files'] !== null) {
                    $files = $data['files'];
                    $lists['files.items'] = Presentation::list($files['count'], count($files['items']));
                    $sections['files'] = QueryCoverage::search($files['truncated'] ? ['file_limit'] : [], $files['items'] !== []);
                } else {
                    $sections['files'] = Answer::inconclusive('git_diff_unavailable');
                }
                foreach ($data['comparison'] ?? [] as $name => $group) {
                    if (isset($group['items'])) {
                        $lists["comparison.$name.items"] = Presentation::list($group['count'], count($group['items']));
                    }
                }
                $policy = $data['comparison']['violations'] ?? null;
                if ($policy !== null) {
                    $sections['violations'] = self::policy($policy);
                }
                break;
            case 'session-changes':
                $sections['history'] = QueryCoverage::search($data['complete'] ? [] : ['history_gap'], $data['reached'] !== null);
                break;
            case 'session-verdict':
                foreach (['worse', 'better', 'reach', 'untested'] as $list) {
                    $lists[$list] = Presentation::list($data['totals'][$list], count($data[$list] ?? []));
                }
                $sections['findings'] = QueryCoverage::search($data['partial'] === [] ? [] : ['time_limit'], $data['began'] !== null);
                break;
            case 'turn-brief':
                $sections['policy'] = self::policy($data['policy']);
                $lists['policy.violations'] = Presentation::list($data['policy']['total'], count($data['policy']['violations']));
                $findings = $data['test_findings'];
                $sections['test_findings'] = $findings['status'] === 'ok' ? Answer::complete() : Answer::notEvaluated('no_baseline');
                $lists['test_findings.introduced'] = Presentation::list($findings['total'], count($findings['introduced']));
                break;
            case 'notes':
                $sections['groups'] = QueryCoverage::search($data['truncated'] ? ['row_cap'] : [], array_sum(array_map('count', $data['groups'])) > 0);
                $lists += QueryCoverage::lists($data['groups'], prefix: 'groups.');
                break;
        }
        $lists += QueryCoverage::lists(array_intersect_key($data, array_flip(['changed_files', 'added_files', 'deleted_files', 'tests', 'results', 'notes', 'rings', 'scans', 'unresolved_files'])));
    }

    /**
     * Distinguish a missing configuration from a check stopped at its bound.
     * @param array<string, mixed> $policy
     */
    private static function policy(array $policy): Answer
    {
        return match ($policy['status'] ?? 'evaluated') {
            'disabled', 'not_evaluated' => Answer::notEvaluated($policy['status']),
            'config_invalid' => Answer::inconclusive('config_invalid'),
            default => QueryCoverage::search($policy['truncated'] ? ($policy['truncation_reasons'] ?? ['policy_limit']) : [], ($policy['total'] ?? $policy['count']) > 0),
        };
    }

    /**
     * Capture the producers' section verdicts before the dashboard is cached.
     * @param array<string, mixed> $d
     * @return array<string, mixed>
     */
    public static function dashboard(array $d, ResultEnvelope $health, ResultEnvelope $cycles, int $fanIn): array
    {
        $matrix = $d['boundary_matrix'];
        $sections = [
            'hubs' => $health->data['sections']['hubs'],
            'hotspots' => $health->data['sections']['static_hotspots'],
            'dead_code' => $health->data['sections']['dead_code_candidates'],
            'god_classes' => $health->data['sections']['god_classes'],
            'cycles' => $cycles->answer,
            'boundary_matrix' => QueryCoverage::search($matrix['truncation_reasons'], $matrix['edges'] > 0),
            'trend' => $d['trend_answer'],
            'policy' => self::policy($d['policy']),
            'test_findings' => $d['test_findings']['by_production_file_truncated'] ? Answer::partial('row_cap') : Answer::complete(),
        ];
        $lists = [
            'hubs' => $health->presentation['hubs'],
            'hotspots' => $health->presentation['static_hotspots'],
            'dead_code' => $health->presentation['dead_code_candidates'],
            'god_classes' => $health->presentation['god_classes'],
            'cycles.largest' => Presentation::list($cycles->presentation['cycles']['found'], count($d['cycles']['largest'])),
            'fan_in' => Presentation::list($fanIn, count($d['fan_in'])),
            'trend' => Presentation::list(count($d['trend']), count($d['trend'])),
            'test_findings.list' => Presentation::list($d['test_findings']['definite'] + $d['test_findings']['warning'], count($d['test_findings']['list'])),
        ];
        foreach ($d['cycles']['largest'] as $i => $cycle) {
            $lists["cycles.largest.$i.nodes"] = Presentation::list($cycle['size'], count($cycle['nodes']));
        }
        foreach (['dead_code_marked', 'policy', 'diagnostics'] as $name) {
            $found = $name === 'diagnostics' ? $d[$name]['errors'] + $d[$name]['warnings'] : $d[$name]['total'];
            $lists["$name.items"] = Presentation::list($found, count($d[$name]['items']));
        }
        if ($d['over_budget'] !== null) {
            $lists['over_budget.files'] = Presentation::list($d['over_budget']['total'], count($d['over_budget']['files']));
        }
        foreach (['summary' => ['kinds', 'languages'], 'boundaries' => ['declared', 'inferred', 'items'], 'boundary_matrix' => ['boundaries'], 'policy' => ['files']] as $group => $names) {
            foreach ($names as $name) {
                $shown = count($d[$group][$name]);
                $cut = $name === 'items' ? 'truncated' : $name . '_truncated';
                $lists["$group.$name"] = Presentation::list($d[$group][$name . '_found'] ?? $shown + (int) $d[$group][$cut], $shown);
            }
        }
        return self::facts($sections, $lists) + ['bounds' => ['cycles' => $cycles->bounds, 'health' => $health->bounds]];
    }

    /**
     * Remove internal preview flags only from known records. File and note names are arbitrary keys.
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function wire(array $data): array
    {
        unset($data['complete'], $data['tests_partial'], $data['trend_answer']);
        foreach (['cycles', 'test_findings', 'policy', 'freshness', 'in_degree', 'boundary_matrix', 'boundaries', 'summary', 'dead_code_marked', 'files'] as $name) {
            if (is_array($data[$name] ?? null)) {
                $data[$name] = self::clean($data[$name]);
            }
        }
        foreach (['component' => ['uses', 'used_by'], 'file' => ['uses', 'components', 'dependents'], 'comparison' => ['violations']] as $group => $names) {
            foreach ($names as $name) {
                if (is_array($data[$group][$name] ?? null)) {
                    $data[$group][$name] = self::clean($data[$group][$name]);
                }
            }
        }
        foreach ($data['cycles']['largest'] ?? [] as $i => $cycle) {
            unset($data['cycles']['largest'][$i]['nodes_truncated']);
        }
        return self::clean($data);
    }

    /**
     * Remove superseded markers from a single known record.
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function clean(array $record): array
    {
        return array_filter($record, static fn($key): bool => !preg_match('/(^|_)(truncated|truncation_reasons|found)$/', (string) $key), ARRAY_FILTER_USE_KEY);
    }
}
