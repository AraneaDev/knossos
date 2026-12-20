<?php

declare(strict_types=1);

namespace Knossos\Mcp;

use Knossos\Query\FlowQuery;
use Knossos\Result\ResultEnvelope;

/**
 * Pure mapper from a completed tool result to at most three follow-up suggestions.
 *
 * The `data` key names below are the ones the corresponding query services actually
 * emit (see ComponentQueryService::findComponent/inspectComponent and
 * ImpactAnalysisQuery::impactAnalysis and ArchitectureHealthQuery::architectureHealth). Synthetic shapes used
 * by unit tests (e.g. a bare `candidates`/`name` pair) are tolerated as well so the
 * planner stays robust to both.
 */
final readonly class NextStepPlanner
{
    /**
     * Suggest the calls that usually follow this result, so an agent is not left guessing.
     *
     * Almost every entry names a registered tool and the `args` to call it
     * with. The one exception carries `shell` instead of `tool` and `args`: see
     * {@see self::afterScan()}. A caller reading these mechanically must key on
     * which of the two is present rather than assume `tool`.
     *
     * @param array<string, mixed> $arguments Normalized, explicitly supplied query arguments.
     * @return list<array{tool: string, args: array<string, mixed>, why: string}|array{shell: string, why: string}>
     */
    public function plan(string $toolName, ResultEnvelope $envelope, array $arguments = []): array
    {
        $data = $envelope->data;
        $steps = match ($toolName) {
            'find_component' => $this->afterFind($data),
            'inspect_component' => $this->afterInspect($data),
            'impact_analysis' => $this->afterImpact($data, $arguments),
            'architecture_health' => $this->afterHealth($data),
            'scan_project' => $this->afterScan($data),
            default => [],
        };

        // Every suggested tool is project-scoped and requires project_id, so a
        // step followed as written targets the project this result came from.
        $scope = ['project_id' => $envelope->projectId] + array_intersect_key($arguments, ['refresh_if_stale' => true]);
        $result = [];
        foreach (array_slice($steps, 0, 3) as $step) {
            if (isset($step['tool'])) {
                if (trim($envelope->projectId) === '') {
                    continue;
                }
                $step['args'] = $scope + $step['args'];
            }
            $result[] = $step;
        }

        return $result;
    }

    /**
     * After a component search: inspect the match, or disambiguate when several matched.
     *
     * @param array<string, mixed> $data
     * @return list<array{tool: string, args: array<string, mixed>, why: string}>
     */
    private function afterFind(array $data): array
    {
        // Real query emits `components`; unit tests use `candidates`.
        $candidates = is_array($data['components'] ?? null) ? $data['components'] : null;
        $candidates ??= is_array($data['candidates'] ?? null) ? $data['candidates'] : [];
        if (count($candidates) < 2) {
            return [];
        }
        $name = $this->nameOf($candidates[array_key_first($candidates)]);
        if ($name === null) {
            return [];
        }
        return [[
            'tool' => 'inspect_component',
            'args' => ['component' => $name],
            'why' => 'multiple matches; inspect the top candidate',
        ]];
    }

    /**
     * After inspecting a component: trace its usages or its blast radius.
     *
     * @param array<string, mixed> $data
     * @return list<array{tool: string, args: array<string, mixed>, why: string}>
     */
    private function afterInspect(array $data): array
    {
        // Real query nests the dossier under `component` (an array); tests pass a bare string.
        $name = $this->nameOf($data['component'] ?? null);
        if ($name === null) {
            return [];
        }
        $steps = [[
            'tool' => 'impact_analysis',
            'args' => ['symbol' => $name],
            'why' => 'see what depends on this before changing it',
        ]];
        if ($this->isHub($data)) {
            $steps[] = [
                'tool' => 'dependency_cycles',
                'args' => [],
                'why' => 'this is a hub; check for dependency cycles',
            ];
        }
        return $steps;
    }

    /**
     * Impact walks incoming edges. Flow follows them back towards the target.
     * Only direct dependants have a complete witness in the impact result.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $arguments
     * @return list<array{tool: string, args: array<string, mixed>, why: string}>
     */
    private function afterImpact(array $data, array $arguments): array
    {
        $target = $this->impactEndpoint($data['target'] ?? ($data['symbol'] ?? null));
        $dependants = $data['dependants'] ?? $data['impacted'] ?? [];
        if ($target === null || !is_array($dependants)) {
            return [];
        }

        $filters = array_intersect_key($arguments, ['max_depth' => true, 'min_confidence' => true, 'timeout_ms' => true]);
        $kinds = FlowQuery::FLOW_EDGE_KINDS;
        if (!empty($arguments['edge_kinds'])) {
            $kinds = array_values(array_intersect($arguments['edge_kinds'], $kinds));
            $filters['edge_kinds'] = $kinds;
        }

        $inspect = null;
        foreach ($dependants as $row) {
            $from = $this->impactEndpoint($row);
            if ($from === null || $from === $target) {
                continue;
            }
            $inspect ??= $from;
            $kind = $row['via']['kind'] ?? null;
            if ($kinds === [] || ($kind !== null && !in_array($kind, $kinds, true)) || ($row['distance'] ?? 1) !== 1) {
                continue;
            }
            if (isset($row['via_member'])) {
                if (($row['via']['member_depth'] ?? null) !== 1 || !in_array($data['target']['kind'] ?? null, ['class', 'interface'], true)) {
                    continue;
                }
            } elseif (($row['via']['target_id'] ?? null) !== ($data['target']['id'] ?? null)) {
                // A framework hook may have been reached through a stand-in.
                continue;
            }
            return [[
                'tool' => 'explain_flow',
                'args' => ['from' => $from, 'to' => $target] + $filters,
                'why' => 'look for a static path from this dependant to the impacted component',
            ]];
        }

        return $inspect === null ? [] : [[
            'tool' => 'inspect_component',
            'args' => ['component' => $inspect],
            'why' => 'inspect the dependant because flow cannot trace the reported relationship',
        ]];
    }

    /** Preserve the resolved declaration even when several nodes share its name. */
    private function impactEndpoint(mixed $row): ?string
    {
        $node = $row['node'] ?? $row['component'] ?? $row;
        $id = $node['id'] ?? null;
        if (is_string($id) && preg_match('/^(symbol|route)_[a-f0-9]{64}$/D', $id)) {
            return $id;
        }

        return $this->nameOf($row);
    }

    /**
     * After a health report: inspect the top hotspot rather than the whole list.
     *
     * @param array<string, mixed> $data
     * @return list<array{tool: string, args: array<string, mixed>, why: string}>
     */
    private function afterHealth(array $data): array
    {
        // Real query emits `static_hotspots`; tests use `hotspots`.
        $hotspots = is_array($data['static_hotspots'] ?? null) ? $data['static_hotspots'] : null;
        $hotspots ??= is_array($data['hotspots'] ?? null) ? $data['hotspots'] : [];
        if ($hotspots === []) {
            return [];
        }
        $name = $this->nameOf($hotspots[array_key_first($hotspots)]);
        if ($name === null) {
            return [];
        }
        return [[
            'tool' => 'inspect_component',
            'args' => ['component' => $name],
            'why' => 'inspect the top structural hotspot',
        ]];
    }

    /**
     * After a full scan: point at the orientation plugin, once the graph exists
     * and its value is obvious.
     *
     * Only on a full scan. `auto` picks incremental once a project has a graph,
     * so this lands on new projects rather than on every rescan. It is a proxy
     * for "first scan", not a synonym, and a forced full rescan repeats it.
     *
     * The one step that is not a tool call. `install_agent_plugin` was never a
     * registered tool, so an agent working through `next_steps` mechanically
     * called something that does not exist. It stays a suggestion, under
     * `shell` rather than `tool`, because that is the shape the thing actually
     * has: a command a person runs in a terminal, which installs a Claude Code
     * plugin into the user's own configuration and is therefore not the
     * server's to perform on anyone's behalf.
     *
     * @param array<string, mixed> $data
     * @return list<array{shell: string, why: string}>
     */
    private function afterScan(array $data): array
    {
        if (($data['mode'] ?? null) !== 'full') {
            return [];
        }
        return [[
            'shell' => 'knossos install-agent-plugin',
            'why' => 'Not a tool call: run this yourself so every session starts with this '
                . 'project\'s boundaries, notes, and graph freshness already in context.',
        ]];
    }

    /**
     * Whether a component is central enough that inspecting it is the useful next step.
     *
     * @param array<string, mixed> $data
     */
    private function isHub(array $data): bool
    {
        if (($data['is_hub'] ?? false) === true) {
            return true;
        }
        $component = $data['component'] ?? null;
        return is_array($component) && ($component['is_hub'] ?? false) === true;
    }

    /**
     * Extract a component name from the many shapes the queries return: a bare string, a
     * node array (`canonical_name`/`display_name`/`name`), or a wrapper carrying the node
     * under `component` or `node`.
     */
    private function nameOf(mixed $value): ?string
    {
        if (is_string($value)) {
            return trim($value) === '' ? null : $value;
        }
        if (!is_array($value)) {
            return null;
        }
        foreach (['canonical_name', 'name', 'display_name'] as $key) {
            if (isset($value[$key]) && is_string($value[$key]) && trim($value[$key]) !== '') {
                return $value[$key];
            }
        }
        foreach (['component', 'node'] as $key) {
            if (isset($value[$key])) {
                $nested = $this->nameOf($value[$key]);
                if ($nested !== null) {
                    return $nested;
                }
            }
        }
        return null;
    }
}
