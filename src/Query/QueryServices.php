<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use Knossos\Git\{GitHistoryProvider, GitWorkingTreeProvider};
use Knossos\Git\HistoryIndex;
use Knossos\Query\CreationBrief\CreationBriefQueryService;
use Knossos\Query\Drift\DriftOracle;
use Knossos\Query\GodClasses\GodClassReport;
use Knossos\Query\TestFidelity\{DoublesOfSymbol, FixtureCheckService, MockSynthesisService, SymbolResolution};
use PDO;

/**
 * The query services {@see ArchitectureQueryService} delegates to, wired
 * against one graph database, which it holds so every service reads the same one.
 *
 * Exists so the facade only delegates: which service needs which other one,
 * and which optional collaborators reach which service, is decided here.
 */
final readonly class QueryServices
{
    /** The database and each service under the name the facade delegates to it by; {@see self::wire()} builds them. */
    public function __construct(
        public PDO $pdo,
        public ProjectCatalogQueryService $catalogQueries,
        public SnapshotDiffQuery $diffQueries,
        public QualityGateQueryService $gateQueries,
        public ComponentQueryService $componentQueries,
        public GraphSummaryQuery $summaryQueries,
        public DependencyCycleQuery $cycleQueries,
        public ArchitectureHealthQuery $healthQueries,
        public StoredHealth $storedHealth,
        public FlowQuery $flowQueries,
        public ImpactAnalysisQuery $impactQueries,
        public ArchitecturePolicyQueryService $policyQueries,
        public LocationSuggestionService $locationQueries,
        public FileHistoryService $fileHistoryQueries,
        public ChangeImpactQueryService $changeQueries,
        public ArchitectureContextService $contextQueries,
        public ReviewDiffService $reviewQueries,
        public DiagramExportService $diagramQueries,
        public FileMetricsQueryService $fileMetricsQueries,
        public UntestedQueryService $untestedQueries,
        public StalenessProbe $stalenessProbe,
        public AgentBriefService $briefQueries,
        public AnnotationService $annotationQueries,
        public GroupMarks $groupMarks,
        public FileContextQueryService $fileContextQueries,
        public CreationBriefQueryService $creationBriefQueries,
        public DiagnosticsQueryService $diagnosticsQueries,
        public TestFidelityQueryService $testFidelityQueries,
        public DoublesOfSymbol $doublesOfSymbol,
        public FixtureCheckService $fixtureChecks,
        public MockSynthesisService $mockSynthesis,
        public RefreshPolicy $refreshPolicy,
        public Closure $clock,
        private Closure $forRequest,
        public ?RequestBudget $budget = null,
    ) {}

    /**
     * Every service built against `$pdo`, in the order the facade always built
     * them, sharing the ones another service depends on.
     *
     * @param PDO $pdo a migrated graph database
     * @param Closure|null $clock the monotonic clock the query services time their budgets by; null reads hrtime()
     * @param SemanticRanker|null $semanticRanker the optional ranker `suggest_location` may consult
     * @param GitHistoryProvider|null $gitHistory optional override for indexed history
     * @param GitWorkingTreeProvider|null $gitWorkingTree where change impact and audit_tests scope git-diff read the working tree; null makes that unavailable
     * @param DriftOracle|null $driftOracle how the staleness probe measures drift; null uses the probe's default
     */
    public static function wire(
        PDO $pdo,
        ?Closure $clock = null,
        ?SemanticRanker $semanticRanker = null,
        ?GitHistoryProvider $gitHistory = null,
        ?GitWorkingTreeProvider $gitWorkingTree = null,
        ?DriftOracle $driftOracle = null,
        ?RequestBudget $budget = null,
        ?HistoryIndex $historyIndex = null,
        ?string $continuationTarget = null,
    ): self {
        $refreshPolicy = new RefreshPolicy($pdo);
        $policyQueries = new ArchitecturePolicyQueryService($pdo, $clock, budget: $budget);
        $locationQueries = new LocationSuggestionService($pdo, $clock, $semanticRanker, budget: $budget);
        $summaryQueries = new GraphSummaryQuery($pdo, $clock);
        $cycleQueries = new DependencyCycleQuery($pdo, $clock, budget: $budget);
        $godClasses = new GodClassReport($pdo, $historyIndex);
        $healthQueries = new ArchitectureHealthQuery($pdo, $clock, $cycleQueries, new DeadCodeCandidates($pdo, $clock), budget: $budget, godClasses: $godClasses);
        $flowQueries = new FlowQuery($pdo, $clock, budget: $budget);
        $impactQueries = new ImpactAnalysisQuery($pdo, $clock, budget: $budget);
        $componentQueries = new ComponentQueryService($pdo, $clock, $budget, $historyIndex);
        $catalogQueries = new ProjectCatalogQueryService($pdo, $clock);
        $diffQueries = new SnapshotDiffQuery($pdo, $clock);
        $gateQueries = new QualityGateQueryService($pdo, $clock, $policyQueries, $catalogQueries, $diffQueries, budget: $budget);
        $changeQueries = new ChangeImpactQueryService($pdo, $clock, $impactQueries, $gitHistory, $gitWorkingTree, budget: $budget, historyIndex: $historyIndex);
        $fixtureChecks = new FixtureCheckService($pdo, $clock);
        $symbols = new SymbolResolution($pdo, $componentQueries);

        return new self(
            pdo: $pdo,
            catalogQueries: $catalogQueries,
            diffQueries: $diffQueries,
            gateQueries: $gateQueries,
            componentQueries: $componentQueries,
            summaryQueries: $summaryQueries,
            cycleQueries: $cycleQueries,
            healthQueries: $healthQueries,
            storedHealth: new StoredHealth($healthQueries, new AnswerInputs($pdo, $godClasses->historyUsed(...)), new StoredAnswers($pdo)),
            flowQueries: $flowQueries,
            impactQueries: $impactQueries,
            policyQueries: $policyQueries,
            locationQueries: $locationQueries,
            fileHistoryQueries: new FileHistoryService($pdo, $historyIndex, $clock, $budget),
            changeQueries: $changeQueries,
            contextQueries: new ArchitectureContextService($pdo, $clock, $summaryQueries, $changeQueries, $componentQueries, $locationQueries, budget: $budget, historyIndex: $historyIndex),
            reviewQueries: new ReviewDiffService($pdo, $clock, $changeQueries, $policyQueries, $gateQueries, $cycleQueries, budget: $budget),
            diagramQueries: new DiagramExportService($pdo, $clock),
            fileMetricsQueries: new FileMetricsQueryService($pdo, $clock),
            untestedQueries: new UntestedQueryService($pdo, $clock, budget: $budget),
            stalenessProbe: new StalenessProbe($pdo, oracle: $driftOracle, historyIndex: $historyIndex, continuationTarget: $continuationTarget),
            briefQueries: new AgentBriefService($pdo, $clock, $healthQueries),
            annotationQueries: $annotations = new AnnotationService($pdo, $clock),
            groupMarks: new GroupMarks($pdo, $annotations),
            fileContextQueries: new FileContextQueryService($pdo, $clock, $changeQueries),
            creationBriefQueries: new CreationBriefQueryService($pdo, $clock),
            diagnosticsQueries: new DiagnosticsQueryService($pdo, $clock),
            testFidelityQueries: new TestFidelityQueryService($pdo, $clock, $gitWorkingTree, $fixtureChecks, budget: $budget),
            doublesOfSymbol: new DoublesOfSymbol($pdo, $clock, $symbols),
            fixtureChecks: $fixtureChecks,
            mockSynthesis: new MockSynthesisService($pdo, $clock, $symbols),
            refreshPolicy: $refreshPolicy,
            clock: $clock ?? static fn(): int => hrtime(true),
            budget: $budget,
            forRequest: static fn(RequestBudget $request): self => self::wire($pdo, $clock, $semanticRanker, $gitHistory, $gitWorkingTree, $driftOracle, $request, $historyIndex, $continuationTarget),
        );
    }

    /** Reuse the connection and providers, never a previous request's counters. */
    public function forRequest(RequestBudget $budget): ArchitectureQueryService
    {
        return new ArchitectureQueryService(($this->forRequest)($budget));
    }

    /**
     * The session brief over this database, sharing the wired health query.
     *
     * @param string|null $databasePath where the database lives; lets the brief warn about a path outside every allowed root
     */
    public function sessionBrief(?string $databasePath): SessionBriefService
    {
        return new SessionBriefService($this->pdo, $databasePath, $this->healthQueries);
    }
}
