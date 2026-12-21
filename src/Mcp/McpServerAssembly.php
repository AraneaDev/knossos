<?php

declare(strict_types=1);

namespace Knossos\Mcp;

use Knossos\Git\ProcessGitWorkingTreeProvider;
use Knossos\Maintenance\DatabaseMaintenanceService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\ScannerFactory;
use Knossos\Query\StalenessProbe;
use Knossos\Roots\AllowedRoots;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Runtime\ServerEnvironment;
use PDO;

/**
 * Assembles the object graph both transports need.
 *
 * The stdio command and the HTTP router previously built this twice, which is
 * how a capability lands on one transport and not the other. Keeping it in one
 * place also keeps the callers' own dependency fan-out honest.
 */
final readonly class McpServerAssembly
{
    public ArchitectureQueryService $queries;
    public ToolService $tools;
    private ResultEnricher $enricher;
    private ServerEnvironment $environment;

    /**
     * @param string $installationRoot where the packaged scanner workers live
     * @param string $databasePath the graph database, also used to site the roots file
     * @param DatabaseMaintenanceService|null $maintenance pass an existing service to share
     *        one instance with a CLI context; omitted, one is built for $databasePath
     */
    public function __construct(
        PDO $pdo,
        string $installationRoot,
        string $databasePath,
        AllowedRoots $allowedRoots,
        ?DatabaseMaintenanceService $maintenance = null,
    ) {
        $index = RuntimeFactory::historyIndex($pdo, $allowedRoots);
        $this->queries = ArchitectureQueryService::forDatabase(
            $pdo,
            historyIndex: $index,
            gitWorkingTree: new ProcessGitWorkingTreeProvider(),
        );
        $this->environment = new ServerEnvironment($allowedRoots, $databasePath, $installationRoot, $pdo);
        // The probe reads files and runs Git. Share the same root guard with JSON resources.
        $this->enricher = new ResultEnricher(new StalenessProbe($pdo, rootAdmitted: $this->environment->admitsRoot(...), historyIndex: $index));
        $this->tools = new ToolService(
            // In a process of its own, which records the scan in the ledger itself: the server never holds a
            // scan's memory. A database only this connection can see has to be scanned in this process.
            self::shared($databasePath)
                ? new ChildProcessScanner($installationRoot, $databasePath, $allowedRoots)
                : (new ScannerFactory($pdo, $installationRoot, $databasePath))->ledgered($allowedRoots),
            $this->queries,
            $maintenance ?? new DatabaseMaintenanceService($pdo, $databasePath),
            $this->enricher,
            $this->environment,
        );
    }

    /** Whether another process can open the database: an in-memory one it cannot. */
    private static function shared(string $databasePath): bool
    {
        return $databasePath !== '' && $databasePath !== ':memory:';
    }

    /** Per-project orientation resources, reading through the same query facade as the tools. */
    public function resources(): ResourceService
    {
        return new ResourceService($this->queries, $this->enricher, $this->environment->admitsRoot(...));
    }

    /** The canned prompt catalogue. Pure data, so a fresh instance costs nothing. */
    public function prompts(): PromptService
    {
        return new PromptService();
    }

    /** A dispatcher over this assembly's tools, resources, and prompts, holding one connection's protocol state. */
    public function dispatcher(): McpDispatcher
    {
        return new McpDispatcher($this->tools, $this->resources(), $this->prompts());
    }

    /** A stdio server over a fresh dispatcher. */
    public function stdioServer(): StdioServer
    {
        return new StdioServer($this->dispatcher());
    }
}
