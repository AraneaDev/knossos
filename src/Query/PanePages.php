<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use Knossos\Result\PageScope;
use Knossos\Result\Presentation;
use Knossos\Result\ResultEnvelope;
use Knossos\Roots\AllowedRoots;
use Knossos\Roots\RootGuard;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Store\ChunkedInQuery;
use PDO;

/** Retain dashboard ranks and bounded historical leads without retaining source or command arguments. */
final class PanePages
{
    /** Historical rows per detail page. */
    public const LEADS = 5;

    /** @var Closure(string, string): array<string, mixed> */
    private Closure $row;
    private readonly ContinuationService $pages;

    /** Use the pane's live root configuration for both issuance and redemption. */
    public function __construct(private readonly PDO $pdo, string $databasePath, private readonly ?string $historyGrant = null)
    {
        $roots = new RootGuard(new AllowedRoots([...AllowedRoots::fromEnvironment(), $historyGrant ?? ''], AllowedRoots::defaultConfigPath($databasePath)));
        $this->pages = new ContinuationService($pdo, static fn(string $root): bool => !$roots->refuses($root));
    }

    /**
     * Reuse the walk's compact indexed vectors and project one omitted rank at a time.
     * @param array<string, int> $index
     * @param array{in: list<int>, out: list<int>, cross: list<int>} $metrics
     * @param array<int, int> $scores
     */
    public function capture(array $index, array $metrics, array $scores): void
    {
        $this->row = static function (string $id, string $section) use ($index, $metrics, $scores): array {
            $i = $index[$id];
            $row = ['component_id' => $id, 'in_degree' => $metrics['in'][$i], 'out_degree' => $metrics['out'][$i], 'cross_boundary_degree' => $metrics['cross'][$i]];
            if ($section === 'hotspots') {
                $row['score'] = $scores[$i];
            }
            return $row;
        };
    }

    /**
     * Attach disposable handles only after writing the durable dashboard picture.
     * @param array<string, mixed> $dashboard
     * @param array<string, int> $options
     * @return array<string, mixed>
     */
    public function attach(array $dashboard, ResultEnvelope $health, array $options): array
    {
        foreach (['hubs' => 'hubs', 'hotspots' => 'static_hotspots'] as $name => $ranking) {
            $count = $dashboard['presentation'][$name];
            if (!$count['more']) {
                continue;
            }
            $dashboard['pages'][$name] = null;
            try {
                $project = $this->pages->project($health->projectId, $health->historyGeneration);
                if ($project === null || $project['active_scan_id'] !== $health->snapshotId || $health->snapshotId !== $dashboard['snapshot_id']) {
                    continue;
                }
                $scope = new PageScope($project['root_realpath'], $health->projectId, $health->snapshotId, PageScope::digest('dashboard', $options + $health->bounds), $name, PageScope::verdict($dashboard['answer']), $health->historyGeneration, 'dashboard', PageScope::verdict($dashboard['sections'][$name]), $project['generation']);
                $dashboard['pages'][$name] = RuntimeFactory::pageStore($this->pdo)->put($scope, $health->ranked[$ranking], $count['shown'], projectRow: $this->row);
            } catch (\PDOException) {
                // Storage is optional. The pane offers a bounded rerun for a null handle.
            }
        }
        return $dashboard;
    }

    /** Keep only observed co-edits, bound to the scan and the history publication. */
    public function retainHistory(ResultEnvelope $result): ?string
    {
        if (!$result->presentation['related']['more'] || $result->historyGeneration === null || $result->answer === null) {
            return null;
        }
        try {
            $project = $this->pages->project($result->projectId, $result->historyGeneration);
            if ($project === null || $project['active_scan_id'] !== $result->snapshotId) {
                return null;
            }
            $scope = new PageScope(
                $project['root_realpath'],
                $result->projectId,
                $result->snapshotId,
                PageScope::digest('file_detail', [$result->data['path'], $result->data['history']['requested_days']]),
                'history',
                $result->answer,
                $result->historyGeneration,
                'file_detail',
                archiveGeneration: $project['generation'],
            );
            return RuntimeFactory::pageStore($this->pdo)->put($scope, $result->ranked['related'], $result->presentation['related']['shown']);
        } catch (\PDOException) {
            return null;
        }
    }

    /**
     * Resolve the live project before reading and again after hydrating the page.
     * @return array<string, mixed>
     */
    public function resume(string $path, string $cursor): array
    {
        return PaneProject::answer($this->pdo, $path, [], function (array $project) use ($cursor): array {
            $id = $project['id'];
            $history = $this->historyGrant !== null;
            $miss = ['status' => 'error', 'reason' => 'continuation_unavailable', 'guidance' => $history ? 'Reopen the file.' : 'Restart the dashboard query.'];
            $before = $this->pages->project($id);
            $store = RuntimeFactory::pageStore($this->pdo);
            $scope = $before === null ? null : $this->pages->resolve($before, $cursor);
            if ($scope?->operation !== ($history ? 'file_detail' : 'dashboard')
                || !in_array($scope->section, $history ? ['history'] : ['hubs', 'hotspots'], true)
                || $scope->snapshotId !== $project['snapshot_id']) {
                return $miss;
            }
            $page = $store->read($scope, $cursor, $history ? self::LEADS : 50);
            if ($page === []) {
                return $miss;
            }
            $rows = $history ? $page['rows'] : $this->hydrate($id, $page['rows']);
            if (count($rows) !== count($page['rows']) || $this->pages->project($id, $scope->historyGeneration) !== $before) {
                return $miss;
            }
            $counts = Presentation::list($page['total'] - $page['offset'], count($rows));
            $next = $counts['more'] ? $store->advance($scope, $cursor, count($rows)) : null;
            if ($counts['more'] && $next === null) {
                return $miss;
            }
            return [
                'status' => 'ok', 'project_id' => $id, 'snapshot_id' => $scope->snapshotId,
                'section' => $scope->section, 'cursor' => $cursor, 'next' => $next,
                'offset' => $page['offset'], 'total' => $page['total'], 'rows' => $rows,
                'sections' => [$scope->section => $scope->sectionAnswer ?? $scope->answer],
                'presentation' => ['rows' => $counts],
            ];
        });
    }

    /**
     * Read indexed display fields for these IDs only. Never recompute scores or walk the graph.
     * @param list<mixed> $rows
     * @return list<array<string, mixed>>
     */
    private function hydrate(string $project, array $rows): array
    {
        $ids = array_column($rows, 'component_id');
        $sql = 'SELECT id, display_name AS name, canonical_name, kind FROM nodes WHERE project_id = ? AND id IN (%s)';
        $components = iterator_to_array(ChunkedInQuery::rows($this->pdo, $sql, $ids, [$project]), false);
        $byId = array_column($components, null, 'id');
        $labels = BoundaryLabels::load($this->pdo, $project)->forNodes($ids);
        $dashboard = new DashboardService($this->pdo);
        $places = $dashboard->places($components);
        $dependents = $dashboard->dependentFiles($components);
        $nearest = $dashboard->topDependents($components);
        $result = [];
        foreach ($rows as $row) {
            $id = $row['component_id'];
            if (!isset($byId[$id])) {
                return [];
            }
            unset($row['component_id'], $byId[$id]['id']);
            $result[] = $byId[$id] + $row + ['boundary' => $labels[$id] ?? null, 'dependent_files' => $dependents[$id] ?? 0, 'top_dependents' => $nearest[$id] ?? [], 'path' => $places[$id]['path'] ?? null, 'line' => $places[$id]['line'] ?? null];
        }
        return $result;
    }
}
