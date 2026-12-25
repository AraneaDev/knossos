<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use Knossos\Store\SharedNodeKinds;
use Knossos\Store\SnapshotFacts;
use Knossos\TestFidelity\DashboardTestFindings;
use PDO;

/**
 * The project-wide picture the architecture pane draws.
 *
 * Read-only: it never scans. Every section is bounded so a large graph
 * cannot make the pane slow to refresh: hubs and hotspots to the top 50, the
 * largest cycles to 3 out of a search that stops at 50 cycles (or at its time
 * and edge limits), the trend to 20 snapshots and the fan-in map to 500 files.
 * The trend computes the archives its cache misses only until 18 s into the
 * read (`trend_truncated` when it left some out), keeping what it computed.
 * PaneCoverage projects the internal preview fields into answer states
 * and observed list sizes before dispatch.
 *
 * Hubs and hotspots initially show the top 50. The pane can load the
 * omitted rows from that ranking until its local handles expire.
 * Each carries its degrees, how many other files depend on it
 * (`dependent_files`) and the one boundary the pane labels it with (see
 * {@see BoundaryLabels}). The same holds for the other pages: the 10 largest
 * cycles (each listing at most 40 members as `nodes`, `nodes_truncated` when
 * it has more), the first 50 dead-code candidates with their file and line,
 * and the counts and short
 * lists of {@see ProjectFindings} (summary, boundaries, diagnostics, largest
 * files and policy violations), whose own flags say when a figure is a floor,
 * and the {@see BoundaryMatrix} over the boundaries that label components.
 * Beside the declared boundaries' names, `boundaries.inferred` names the
 * inferred ones that label a component (`inferred_truncated` past 200, as
 * `declared_truncated`): with the declared ones that label a component they
 * are what the matrix's axes list, however few of them it holds (see
 * {@see BoundaryLabels::inferred()}).
 *
 * For the pane's charts: `in_degree` buckets every component the hub ranking
 * could hold by how many depend on it (five buckets, `truncated` with the
 * hubs), each trend point carries dead code, diagnostics and components
 * beside cycles and the largest degree, and `deltas` says how the newest
 * snapshot moved since the one retained before it.
 */
final readonly class DashboardService
{
    /** Hubs, hotspots and dead-code candidates listed: as many as a tall pane shows. */
    private const TOP = 50;
    private const LARGEST_CYCLES = 10;
    /** Members listed per cycle as `nodes`; `members` keeps every name the cycle search returned. */
    private const CYCLE_NODES = 40;
    /** The snapshots the trend draws, newest first; the warmer computes the figures of the same ones ({@see SnapshotMetricsWarmer}). */
    public const TREND_POINTS = 20;
    /**
     * How far into the read the trend may go on computing archives its cache
     * misses. The pane's read is killed at 30 s, and an archive of 263,000
     * facts takes about 5 s: an unbounded trend of five could not finish, and
     * stored nothing. Computed last, it starts no archive it expects to end
     * past this, then computes the live graph's point; what it computed is
     * kept, so each read leaves less for the next. After every scan a
     * detached warmer computes the same figures ({@see SnapshotMetricsWarmer}),
     * so a read after it finds them kept, the live point included.
     */
    private const TREND_DEADLINE_MS = 18_000;
    /** The same, and the searches' limit, for a reader nothing stops at 30 s ({@see self::patient()}). */
    private const PATIENT_MS = GraphSizedBudget::MAX_MS;
    /** The files that depend on a listed component or file most, named per entry: what the pane's hover card shows. */
    private const TOP_DEPENDENTS = 3;
    /** Boundaries listed with their member counts. */
    private const BOUNDARIES = 12;
    /**
     * The boundaries the matrix holds unless the caller asks for more: what a
     * heat map draws. A pane that lists boundaries past it asks for up to
     * {@see BoundaryMatrix::AXES}; one that only draws the map never gets more
     * axes than it can draw.
     */
    public const BOUNDARY_AXES = 12;

    /**
     * @param PDO $pdo an existing, migrated graph database
     * @param int $cycleLimit how many cycles the search returns before it reports truncation
     * @param int $fanInCap how many fan-in entries are returned before truncation is reported
     * @param Closure|null $clock nanosecond clock handed to the query services, so time limits are testable
     * @param int $healthTimeoutMs the degree walk's time budget; the health query's own default of one second
     *                             cut a cold first dashboard of a large project short
     * @param int $trendDeadlineMs how far into the read the trend may go on computing archives its cache
     *                             misses ({@see QualityGateQueryService::architectureTrends()})
     * @param ReadProgress|null $progress told as each step of the read begins
     */
    public function __construct(
        private PDO $pdo,
        private int $cycleLimit = 50,
        private int $fanInCap = 500,
        private ?Closure $clock = null,
        private int $healthTimeoutMs = 5000,
        private int $trendDeadlineMs = self::TREND_DEADLINE_MS,
        private ?ReadProgress $progress = null,
    ) {}

    /**
     * The service for a reader that waits for the answer however long it
     * takes (the pane's streamed read, the warmer after a scan): the searches
     * that stop early to answer in time get the most they take, so a graph read from a
     * cold disk still counts its cycles.
     */
    public static function patient(PDO $pdo, ?ReadProgress $progress = null): self
    {
        return new self($pdo, healthTimeoutMs: self::PATIENT_MS, trendDeadlineMs: self::PATIENT_MS, progress: $progress);
    }

    /**
     * The dashboard for the project that owns `$path`, or an all-empty
     * `unscanned` picture when no scanned project contains it.
     *
     * @param int $boundaryAxes the most boundaries the matrix holds, at most {@see BoundaryMatrix::AXES}
     *
     * @return array<string, mixed>
     */
    public function dashboard(string $path, int $fanInThreshold = 20, int $boundaryAxes = self::BOUNDARY_AXES, ?PanePages $pages = null): array
    {
        return PaneProject::answer(
            $this->pdo,
            $path,
            self::unscanned(),
            fn(array $project, array $envelope): array => $this->dashboardOf($project, (string) $envelope['path'], $fanInThreshold, $boundaryAxes, $pages),
        );
    }

    /**
     * The last dashboard read for the project that owns `$path`, at once and
     * without reading the graph: `ok` with `stored` true, the figures of the
     * snapshot it was read at, and how old and how drifted they are now.
     * `none` with only `project_root` when the project is scanned but no
     * picture answers these options; `unscanned` when no scanned project
     * contains the path.
     *
     * @return array<string, mixed>
     */
    public function stored(string $path, int $fanInThreshold = 20, int $boundaryAxes = self::BOUNDARY_AXES): array
    {
        return PaneProject::answer($this->pdo, $path, self::unscanned(), function (array $project) use ($fanInThreshold, $boundaryAxes): array {
            $picture = (new DashboardPictures($this->pdo))->of($project['id']);
            if ($picture === null || $picture['options'] !== self::options($fanInThreshold, $boundaryAxes)) {
                return ['status' => 'none', 'project_root' => $project['root']];
            }
            $dashboard = $picture['dashboard'];
            if ($picture['scan_id'] === $project['snapshot_id']) {
                // The labels the picture was read with: counting them anew reads every membership, ten seconds of disk when cold.
                $known = array_column($dashboard['freshness']['drifted'] ?? [], 'boundary', 'path');
                $dashboard['freshness'] = DashboardFreshness::now($this->pdo, $project['id'], static fn(): array => $known, $project['snapshot_id']);
            } else {
                // A scan has landed since: the figures are behind the graph, however fresh the graph is.
                $age = $dashboard['freshness']['age_seconds'] ?? null;
                $dashboard['freshness'] = ['state' => 'stale', 'age_seconds' => $age === null ? null : $age + max(0, time() - $picture['stored_at'])] + $dashboard['freshness'];
            }

            return ['stored' => true, 'project_root' => $project['root']] + $dashboard;
        });
    }

    /**
     * What a picture was read for, as it is kept beside it.
     *
     * @return array{fan_in_threshold: int, boundary_axes: int}
     */
    private static function options(int $fanInThreshold, int $boundaryAxes): array
    {
        return ['fan_in_threshold' => $fanInThreshold, 'boundary_axes' => $boundaryAxes];
    }

    /**
     * The dashboard for the scanned `$project` at `$absolute`.
     *
     * @param array{id: string, root: string, snapshot_id: string} $project
     * @param int $boundaryAxes the most boundaries the matrix holds, at most {@see BoundaryMatrix::AXES}
     *
     * @return array<string, mixed>
     */
    private function dashboardOf(array $project, string $absolute, int $fanInThreshold, int $boundaryAxes, ?PanePages $pages): array
    {
        // Real time, not the injected clock: the pane's limit the trend's deadline serves is. Only the
        // remaining duration is handed on; the trend measures it on the injected clock, as its other bounds.
        $started = hrtime(true);
        $id = $project['id'];
        $root = $project['root'];
        $options = self::options($fanInThreshold, $boundaryAxes);
        $question = $options + ['cycles' => $this->cycleLimit, 'fan_in_cap' => $this->fanInCap];
        $store = new StoredDashboard($this->pdo);
        $stamp = $store->stamp($id);
        $kept = $store->of($id, $question, $stamp);
        if ($kept !== null) {
            $labelsOf = fn(array $paths): array => $paths === [] ? [] : BoundaryLabels::load($this->pdo, $id)->forFiles($id, $paths);
            $dashboard = array_replace($kept['dashboard'], ['path' => $absolute, 'freshness' => DashboardFreshness::now($this->pdo, $id, $labelsOf, $project['snapshot_id'])]);
            (new DashboardPictures($this->pdo))->put($id, $project['snapshot_id'], $options, $dashboard, time());

            return $pages?->attach($dashboard, $kept['health'], $options, $kept['ranks']) ?? $dashboard;
        }
        $ranks = new RankedRows();
        $queries = QueryServices::wire($this->pdo, $this->clock);
        $this->progress?->begin('health');
        $labels = BoundaryLabels::load($this->pdo, $id);
        $freshness = DashboardFreshness::now($this->pdo, $id, static fn(array $paths): array => $labels->forFiles($id, $paths), $project['snapshot_id']);
        // The cycles are listed from the edges health reads and the cycle search it runs for its hotspots: one read and one search.
        $listing = new CycleListing(limit: $this->cycleLimit, withinType: true);
        $healthResult = $queries->healthQueries->architectureHealth($id, limit: self::TOP, timeoutMs: $this->healthTimeoutMs, candidateTimeoutMs: max(5000, $this->healthTimeoutMs), cycleListing: $listing, ranks: $ranks);
        $health = $healthResult->data;
        $hubLimits = array_values(array_diff($health['bounds']['truncation_reasons'], ['result_limit']));
        // Already ordered by the cycle search: the cycles between types largest first, then those inside one type.
        // Only the first count as cycles (the tile, the toasts, the gate); the others are counted and listed apart.
        $cycleSearch = $listing->result();
        $everyCycle = $cycleSearch->data['cycles'];
        $cycles = array_values(array_filter($everyCycle, static fn(array $c): bool => $c['within_type'] !== true));
        $inside = array_values(array_filter($everyCycle, static fn(array $c): bool => $c['within_type'] === true));
        $this->progress?->begin('fan-in');
        $fanIn = (new FileFanInQuery($this->pdo))->aboveThreshold($id, $fanInThreshold, $this->fanInCap + 1);
        $findings = new ProjectFindings($this->pdo, $this->clock, $queries);
        $ranked = [...array_column($health['hubs'], 'component'), ...array_column($health['static_hotspots'], 'component')];
        $places = $this->places($ranked);
        $dependents = $this->dependentFiles($ranked);
        $nearest = $this->topDependents($ranked);
        $fanInListed = array_slice($fanIn, 0, $this->fanInCap);
        $fanInTop = (new FileFanInQuery($this->pdo))->topDependents($id, array_column(array_slice($fanInListed, 0, self::TOP), 'path'), self::TOP_DEPENDENTS);
        $this->progress?->begin('boundaries');
        // Every node's label, read once for the matrix and the inferred boundaries named beside the declared ones.
        $labelled = $labels->forProject($id);
        $boundaries = $labels->listed(self::BOUNDARIES) + $labels->inferred($labelled);
        // A `knossos.json` that cannot be read marks no cell forbidden; `policy` below carries the loader's message.
        $matrix = (new BoundaryMatrix($this->pdo, $this->clock))->build($id, $labels, FileViolationQuery::policies($root, null)['policies'], min($boundaryAxes, BoundaryMatrix::AXES), $labelled);
        unset($labelled);
        $this->progress?->begin('findings');

        $dashboard = [
            'status' => 'ok',
            'path' => $absolute,
            'project_root' => $root,
            'project_id' => $id,
            'snapshot_id' => $project['snapshot_id'],
            'freshness' => $freshness,
            'hubs' => array_map(static fn(array $h): array => self::listed($h['component'], $h['metrics'], $labels, $places, $dependents, $nearest), $health['hubs']),
            'hubs_truncated' => $hubLimits !== [],
            'hubs_truncation_reasons' => $hubLimits,
            'hotspots' => array_map(
                static fn(array $h): array => self::listed($h['component'], $h['factors'], $labels, $places, $dependents, $nearest) + ['score' => $h['score']],
                $health['static_hotspots'],
            ),
            // The listed candidates are paged by the health limit, so the
            // total is the honest count; the list length would read as the page.
            'dead_code_candidates' => $health['bounds']['candidates_total'],
            // How many of them are probably dead, so the count does not read as all dead code.
            'dead_code_probable' => $health['bounds']['candidates_probable'],
            // And how many only tests reach, which is finished work no product path runs.
            'dead_code_test_only' => $health['bounds']['candidates_test_only'],
            'dead_code_truncated' => in_array('time_limit', $health['bounds']['candidate_truncation_reasons'], true),
            'dead_code' => self::deadCode($health['dead_code_candidates'], $healthResult->evidence, $labels),
            // What a mark took out of that total, and the marks themselves, so intentional code reads as such instead of vanishing.
            'dead_code_marked' => (new DeadCodeMarks($this->pdo))->of($id, ['intentional' => $health['bounds']['annotated_intentional'], 'false_positive' => $health['bounds']['annotated_false_positives']]),
            'cycles' => [
                'count' => $cycleSearch->presentation['cycles']['found'] - $cycleSearch->data['bounds']['within_type_total'],
                'truncated' => $cycleSearch->truncated,
                'truncation_reasons' => $cycleSearch->data['bounds']['truncation_reasons'],
                'within_type' => $cycleSearch->data['bounds']['within_type_total'],
                'within_type_truncated' => $cycleSearch->data['bounds']['within_type_truncated'],
                // The largest of each kind, so the cycles inside one type show however many others there are.
                'largest' => array_map(
                    static fn(array $c): array => self::cycle($c, $labels),
                    [...array_slice($cycles, 0, self::LARGEST_CYCLES), ...array_slice($inside, 0, self::LARGEST_CYCLES)],
                ),
            ],
            // The Overview's line about notes: how many, and how many need the person.
            'notes' => (new NotesService($this->pdo))->counts($id),
            // Filled in last, below.
            'trend' => [],
            'trend_limit' => null,
            'trend_truncated' => false,
            'deltas' => null,
            'in_degree' => ['buckets' => $health['in_degree_histogram'], 'truncated' => $hubLimits !== []],
            'fan_in' => array_map(static fn(array $f): array => isset($fanInTop[$f['path']]) ? $f + ['top_dependents' => $fanInTop[$f['path']]] : $f, $fanInListed),
            'fan_in_truncated' => count($fanIn) > $this->fanInCap,
            'summary' => $findings->summary($id),
            'boundaries' => $boundaries,
            'boundary_matrix' => $matrix,
            'diagnostics' => $findings->diagnostics($id),
            'complexity_hotspots' => $findings->complexityHotspots($id),
            'god_classes' => $health['god_classes'],
            'over_budget' => $findings->overBudget($id, $root),
            'policy' => $findings->policy($id, $root, $labels),
            'test_findings' => DashboardTestFindings::of($this->pdo, $id, $root),
        ];

        // Last, so the time the trend may spend on archives its cache misses is what the rest left of the read's.
        $this->progress?->begin('trend');
        $trend = $this->trendOf($queries, $id, $started);
        $dashboard = array_replace($dashboard, $trend);
        $dashboard += PaneCoverage::dashboard($dashboard, $healthResult, $cycleSearch, count($fanIn));
        (new DashboardPictures($this->pdo))->put($id, $project['snapshot_id'], $options, $dashboard, time());
        $store->keep($id, $question, $stamp, $dashboard, $healthResult, $ranks);

        return $pages?->attach($dashboard, $healthResult, $options, $ranks) ?? $dashboard;
    }

    /**
     * The trend, its `deltas`, `trend_limit` (why the live graph has no
     * point) and `trend_truncated` (archives left out for want of time).
     * Archives the cache misses are computed only until
     * {@see self::$trendDeadlineMs} into the read that began at `$started`
     * (an hrtime() reading).
     *
     * @return array{trend_answer: array<string, mixed>, trend: list<array<string, mixed>>, trend_limit: mixed, trend_truncated: bool, deltas: array<string, mixed>|null}
     */
    private function trendOf(QueryServices $queries, string $id, int $started): array
    {
        $timeoutMs = max(0, $this->trendDeadlineMs - intdiv(hrtime(true) - $started, 1_000_000));
        $result = $queries->gateQueries->architectureTrends($id, self::TREND_POINTS, timeoutMs: $timeoutMs);
        $trends = $result->data;
        $trend = self::trend($trends['series']);
        // The live graph past the rows the trend reads a snapshot whole within: its point is missing, and this says why.
        $activePoint = array_values(array_filter($trends['series'], static fn(array $point): bool => ($point['active'] ?? false) === true))[0] ?? null;

        return [
            'trend_answer' => $result->answer?->jsonSerialize() ?? throw new \LogicException(),
            'trend' => $trend,
            'trend_limit' => $activePoint['reason'] ?? null,
            // Archives the trend had no time for are left out of it, not drawn as zero; their figures come on a later read.
            'trend_truncated' => $trends['bounds']['time_limited'],
            'deltas' => self::deltas($trend),
        ];
    }

    /**
     * The ids of `$components`, each once, without the empty ones.
     *
     * @param list<array<string, mixed>> $components
     * @return list<string>
     */
    private static function idsOf(array $components): array
    {
        return array_values(array_unique(array_filter(array_map(static fn(array $c): string => (string) ($c['id'] ?? ''), $components), static fn(string $id): bool => $id !== '')));
    }

    /**
     * How many files other than its own reference each component, by id: one
     * indexed count per page of ranked components (at most {@see self::TOP}
     * twice over), so it stays cheap on a large graph. A component nothing
     * outside its own file references is absent, read as zero.
     *
     * @param list<array<string, mixed>> $components
     * @return array<string, int>
     */
    public function dependentFiles(array $components): array
    {
        $ids = self::idsOf($components);
        if ($ids === []) {
            return [];
        }
        $statement = $this->pdo->prepare(
            'SELECT target_id, COUNT(DISTINCT relative_path) AS files FROM (' . self::dependentEdgesSql(count($ids)) . ') GROUP BY target_id',
        );
        $statement->execute($ids);
        $counts = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(string) $row['target_id']] = (int) $row['files'];
        }
        return $counts;
    }

    /**
     * Where each component is declared, by id: its file relative to the
     * project root and its first line. A stand-in for something outside the
     * project (`external_*`) and a URL (`endpoint`) are filed under the first
     * file that names them, which is not where they live, so they have no place.
     *
     * @param list<array<string, mixed>> $components
     * @return array<string, array{path: string, line: int|null}>
     */
    public function places(array $components): array
    {
        $ids = self::idsOf($components);
        if ($ids === []) {
            return [];
        }
        $statement = $this->pdo->prepare(
            'SELECT n.id, f.relative_path, n.start_line FROM nodes n JOIN files f ON f.id = n.file_id ' .
            'WHERE ' . SharedNodeKinds::ownedByFileSql('n.kind') . ' AND n.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
        );
        $statement->execute($ids);
        $places = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $places[(string) $row['id']] = ['path' => (string) $row['relative_path'], 'line' => $row['start_line'] === null ? null : (int) $row['start_line']];
        }
        return $places;
    }

    /**
     * One ranked component as the pane lists it: names, kind, degrees, how
     * many other files depend on it, boundary, and where it is declared
     * (`path` and `line`, null when the graph places it nowhere), so the pane
     * can open its file.
     *
     * @param array<string, mixed> $component
     * @param array<string, mixed> $metrics the degree walk's in, out and cross-boundary degrees
     * @param array<string, array{path: string, line: int|null}> $places
     * @param array<string, int> $dependents files referencing each component, by id
     * @param array<string, list<string>> $nearest the files referencing each component most, by id
     * @return array<string, mixed>
     */
    private static function listed(array $component, array $metrics, BoundaryLabels $labels, array $places = [], array $dependents = [], array $nearest = []): array
    {
        $id = (string) ($component['id'] ?? '');
        $place = $places[$id] ?? null;
        return [
            'name' => $component['display_name'],
            'canonical_name' => $component['canonical_name'],
            'kind' => $component['kind'],
            'boundary' => $labels->of($component['boundaries']),
            'in_degree' => $metrics['in_degree'],
            'out_degree' => $metrics['out_degree'],
            'cross_boundary_degree' => $metrics['cross_boundary_degree'],
            'dependent_files' => $dependents[$id] ?? 0,
            'top_dependents' => $nearest[$id] ?? [],
            'path' => $place['path'] ?? null,
            'line' => $place['line'] ?? null,
        ];
    }

    /**
     * One cycle: its size, every member name the search returned (as before),
     * and the first members as nodes the pane colours by boundary.
     *
     * @param array<string, mixed> $cycle
     * @return array<string, mixed>
     */
    private static function cycle(array $cycle, BoundaryLabels $labels): array
    {
        return [
            'size' => $cycle['size'],
            'members' => array_map(
                static fn(array $m): string => (string) ($m['display_name'] ?? $m['canonical_name'] ?? ''),
                $cycle['members'],
            ),
            'nodes' => array_map(static fn(array $m): array => [
                'name' => (string) ($m['display_name'] ?? $m['canonical_name'] ?? ''),
                'canonical_name' => (string) ($m['canonical_name'] ?? ''),
                'kind' => (string) ($m['kind'] ?? ''),
                'boundary' => $labels->of($m['boundaries'] ?? []),
            ], array_slice($cycle['members'], 0, self::CYCLE_NODES)),
            'nodes_truncated' => $cycle['size'] > min(count($cycle['members']), self::CYCLE_NODES),
            // A cycle inside one type: recursion within it, listed apart and never counted as a cycle.
            'within_type' => ($cycle['within_type'] ?? false) === true,
            'type' => isset($cycle['type']) ? (string) $cycle['type'] : null,
        ];
    }

    /**
     * The listed dead-code candidates, each with the file and line it is
     * declared at; unreferenced ones come before those only tests reach.
     *
     * @param list<array<string, mixed>> $candidates the health query's page
     * @param list<array<string, mixed>> $evidence its evidence, by component id
     * @return list<array<string, mixed>>
     */
    private static function deadCode(array $candidates, array $evidence, BoundaryLabels $labels): array
    {
        $places = [];
        foreach ($evidence as $place) {
            if (isset($place['component_id'])) {
                $places[(string) $place['component_id']] ??= $place;
            }
        }

        return array_map(static function (array $candidate) use ($places, $labels): array {
            $component = $candidate['component'];
            $place = $places[(string) $component['id']] ?? null;
            return [
                'name' => $component['display_name'],
                'canonical_name' => $component['canonical_name'],
                'kind' => $component['kind'],
                'boundary' => $labels->of($component['boundaries']),
                'reachability' => $candidate['reachability'],
                'confidence' => $candidate['confidence'],
                'path' => $place === null ? null : (string) $place['path'],
                'line' => isset($place['start_line']) ? (int) $place['start_line'] : null,
            ];
        }, $candidates);
    }

    /**
     * The native edges into `$count` components (bound in order) from another file, each with the
     * path its evidence is in: a file component's own edges, such as a shell script's launches, have
     * no file row and count under the path the component names ({@see EdgeEvidencePath}).
     */
    private static function dependentEdgesSql(int $count): string
    {
        return 'SELECT e.target_id, ' . EdgeEvidencePath::sql() . ' AS relative_path ' .
            'FROM edges e JOIN nodes n ON n.id = e.target_id LEFT JOIN files f ON f.id = e.file_id ' .
            'WHERE (e.file_id IS NULL OR e.file_id IS NOT n.file_id) AND ' . SnapshotFacts::nativeSql('edges', 'e') . ' ' .
            'AND e.target_id IN (' . implode(',', array_fill(0, $count, '?')) . ') AND ' . EdgeEvidencePath::sql() . ' IS NOT NULL';
    }

    /**
     * The files that reference each component most, by id, at most
     * {@see self::TOP_DEPENDENTS} each, most edges first (ties by path); the
     * component's own file left out, as {@see self::dependentFiles()} counts
     * them. One windowed query over the same indexed edges as that count.
     *
     * @param list<array<string, mixed>> $components
     * @return array<string, list<string>>
     */
    public function topDependents(array $components): array
    {
        $ids = self::idsOf($components);
        if ($ids === []) {
            return [];
        }
        $statement = $this->pdo->prepare(
            'SELECT target_id, relative_path FROM (SELECT target_id, relative_path, ' .
            'ROW_NUMBER() OVER (PARTITION BY target_id ORDER BY COUNT(*) DESC, relative_path) AS nth ' .
            'FROM (' . self::dependentEdgesSql(count($ids)) . ') ' .
            'GROUP BY target_id, relative_path) WHERE nth <= ? ORDER BY target_id, nth',
        );
        foreach ([...$ids, self::TOP_DEPENDENTS] as $position => $value) {
            $statement->bindValue($position + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->execute();
        $top = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $top[(string) $row['target_id']][] = (string) $row['relative_path'];
        }
        return $top;
    }

    /**
     * Oldest first, so a sparkline reads left to right. The series is already
     * ordered that way; snapshots whose archive is incomplete carry no metrics
     * and are left out rather than drawn as zero.
     *
     * Each point carries the figures the pane's health rows draw: cycles, the
     * largest degree, the dead-code candidates nothing references
     * (`dead_code`), the error and warning diagnostics (`diagnostics`), and
     * how many components the snapshot held.
     *
     * @param list<array<string, mixed>> $series
     * @return list<array{snapshot_id: string, cycles: int, max_degree: int, dead_code: int, diagnostics: int, components: int}>
     */
    private static function trend(array $series): array
    {
        $points = [];
        foreach ($series as $entry) {
            if (!isset($entry['metrics'])) {
                continue;
            }
            $metrics = $entry['metrics'];
            $points[] = [
                'snapshot_id' => $entry['scan_id'],
                'cycles' => $metrics['cycles'],
                'max_degree' => $metrics['max_degree'],
                // A partial point (a snapshot past the row cap) counted no unreferenced components: null, not zero.
                'dead_code' => array_key_exists('unreferenced_candidates', $metrics) && $metrics['unreferenced_candidates'] === null ? null : (int) ($metrics['unreferenced_candidates'] ?? 0),
                'diagnostics' => (int) ($metrics['error_diagnostics'] ?? 0) + (int) ($metrics['warning_diagnostics'] ?? 0),
                'components' => (int) ($entry['counts']['components'] ?? 0),
            ];
        }

        return $points;
    }

    /**
     * How the newest snapshot's figures moved since the one retained before
     * it, each as the newer less the older, and which snapshot that is
     * (`against`); null with fewer than two snapshots to compare. Both come
     * from the same trend figures, so a delta never mixes two ways of
     * counting.
     *
     * @param list<array{snapshot_id: string, cycles: int, max_degree: int, dead_code: int, diagnostics: int, components: int}> $trend
     * @return array{against: string, components: int, cycles: int, max_degree: int, dead_code: int, diagnostics: int}|null
     */
    private static function deltas(array $trend): ?array
    {
        $count = count($trend);
        if ($count < 2) {
            return null;
        }
        [$before, $after] = [$trend[$count - 2], $trend[$count - 1]];
        $moved = ['against' => $before['snapshot_id']];
        foreach (['components', 'cycles', 'max_degree', 'dead_code', 'diagnostics'] as $figure) {
            // A figure one side did not count moved by an unknown amount.
            $moved[$figure] = $after[$figure] === null || $before[$figure] === null ? null : $after[$figure] - $before[$figure];
        }

        return $moved;
    }

    /**
     * The picture for a path no scanned project contains, after its `status`
     * and `path`.
     *
     * @return array<string, mixed>
     */
    private static function unscanned(): array
    {
        return [
            'project_root' => null, 'project_id' => null,
            'snapshot_id' => null, 'freshness' => ['state' => 'unscanned', 'age_seconds' => null, 'drift_files' => 0, 'drifted' => [], 'drifted_truncated' => false],
            'hubs' => [], 'hubs_truncated' => false, 'hubs_truncation_reasons' => [], 'hotspots' => [], 'dead_code_candidates' => 0, 'dead_code_truncated' => false, 'dead_code_marked' => DeadCodeMarks::none(),
            'cycles' => ['count' => 0, 'truncated' => false, 'truncation_reasons' => [], 'within_type' => 0, 'within_type_truncated' => false, 'largest' => []],
            'notes' => ['total' => 0, 'missing' => 0, 'stale' => 0, 'flagged' => 0],
            'trend' => [], 'trend_truncated' => false, 'deltas' => null, 'in_degree' => ['buckets' => [], 'truncated' => false], 'fan_in' => [], 'fan_in_truncated' => false, 'dead_code' => [],
            'boundary_matrix' => ['boundaries' => [], 'members' => [], 'labelled' => 0, 'boundaries_truncated' => false, 'cells' => [], 'forbidden' => [], 'flows' => [], 'edges' => 0, 'truncated' => false, 'truncation_reasons' => []],
            'test_findings' => DashboardTestFindings::none(),
        ] + ProjectFindings::none();
    }
}
