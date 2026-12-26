<?php

declare(strict_types=1);

namespace Knossos\Cli;

use Knossos\Cancellation\CancellationToken;
use Knossos\Git\ProcessGitWorkingTreeProvider;
use Knossos\Maintenance\DatabaseMaintenanceService;
use Knossos\Mcp\JsonRpc;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\RequestBudget;
use Knossos\Roots\AllowedRoots;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Store\SqliteConnection;
use PDO;

/**
 * Shared, lazily-built dependencies for one CLI invocation.
 *
 * The database and maintenance service are created on first use so commands that
 * need neither — `version`, `help` — never open the graph, and so a command that
 * uses both shares one connection rather than opening two.
 */
final class CliCommandContext
{
    private ?PDO $pdo = null;
    private ?DatabaseMaintenanceService $maintenance = null;

    public function __construct(
        public readonly CliOptionParser $options,
        public readonly CliInputLoader $input,
        private readonly RuntimeFactory $runtime,
        private readonly ?string $databasePath,
    ) {}

    /**
     * This invocation, reading the graph that holds `$target` (a path or a
     * project id) when no database was named: located as the briefs locate
     * theirs. A located graph that does not exist is refused here, so a
     * query never creates an empty database where none was. The scoped
     * catalogue can report a missing graph using an in-memory database.
     *
     * @param array<string, list<string>> $options
     */
    public function forTarget(string $target, array $options, ?RequestBudget $budget = null, bool $allowEmpty = false): self
    {
        if ($this->databasePath !== null) {
            return $this;
        }
        $located = (new ProjectDatabaseLocator())->locate($target, $options, $this, $budget);
        if (!is_file($located)) {
            if ($allowEmpty) {
                return new self($this->options, $this->input, $this->runtime, ':memory:');
            }
            throw new \InvalidArgumentException(sprintf('Project not found: %s (database: %s)', $target, $located));
        }

        return new self($this->options, $this->input, $this->runtime, $located);
    }

    /** The graph connection, opened and migrated on first call. */
    public function database(?RequestBudget $budget = null): PDO
    {
        if ($this->pdo === null) {
            $wait = min(SqliteConnection::BUSY_TIMEOUT_MS, $budget?->waitMs() ?? PHP_INT_MAX);
            $this->pdo = $this->runtime->database($this->databasePath, $wait);
            if ($wait !== SqliteConnection::BUSY_TIMEOUT_MS) {
                $this->pdo->exec('PRAGMA busy_timeout = ' . SqliteConnection::BUSY_TIMEOUT_MS);
            }
        }
        return $this->pdo;
    }

    /**
     * The query facade for this invocation, given the git readers the change
     * commands need. File history and change impact use the local index. The
     * working tree supplies the commands that read changed files.
     */
    public function queries(string $command, ?string $projectPath = null): ArchitectureQueryService
    {
        return ArchitectureQueryService::forDatabase(
            $this->database(),
            continuationTarget: $projectPath,
            historyIndex: in_array($command, ['file-history', 'change-impact', 'test-impact', 'list-usages', 'architecture-context', 'architecture-health', 'warm-metrics', 'continue-result'], true) ? RuntimeFactory::historyIndex(
                $this->database(),
                new AllowedRoots([...AllowedRoots::fromEnvironment(), $projectPath === null ? '' : (realpath($projectPath) ?: '')], AllowedRoots::defaultConfigPath($this->databasePath())),
            ) : null,
            gitWorkingTree: in_array($command, ['changed-files-impact', 'test-impact', 'review-diff', 'audit-tests'], true) ? new ProcessGitWorkingTreeProvider() : null,
        );
    }

    /** Maintenance operations bound to this invocation's database path. */
    public function maintenance(): DatabaseMaintenanceService
    {
        return $this->maintenance ??= new DatabaseMaintenanceService(
            $this->database(),
            $this->databasePath ?? $this->runtime->defaultDatabasePath(),
        );
    }

    /** Where Knossos itself is installed, which is where the packaged scanner workers live. */
    public function installationRoot(): string
    {
        return $this->runtime->installationRoot();
    }

    /** The effective database path: `--db` when given, otherwise the runtime default. */
    public function databasePath(): string
    {
        return $this->databasePath ?? $this->runtime->defaultDatabasePath();
    }

    /**
     * Whether `--db` named the database, rather than it being derived.
     *
     * Asked by commands whose output makes a claim about where a file lives.
     * A derived path is wherever the shell happened to be, which is a fact
     * worth disclosing; a named one is what the caller asked for and needs no
     * qualification.
     */
    public function databasePathWasGiven(): bool
    {
        return $this->databasePath !== null;
    }

    /**
     * A token wired to interrupt signals, so Ctrl-C stops a scan cleanly.
     *
     * Degrades to an un-signalled token where pcntl is unavailable rather than
     * refusing to run.
     *
     * @param bool $handleTermination also trap SIGTERM, for long-running commands a
     *        supervisor may stop
     */
    public function cancellationToken(bool $handleTermination = false): CancellationToken
    {
        $cancellation = new CancellationToken();
        if (function_exists('pcntl_async_signals') && defined('SIGINT')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, static fn() => $cancellation->cancel());
            if ($handleTermination && defined('SIGTERM')) {
                pcntl_signal(SIGTERM, static fn() => $cancellation->cancel());
            }
        }
        return $cancellation;
    }

    /**
     * Print a result as JSON or text, per the --json flag.
     *
     * @param array<string, mixed> $structured
     */
    public function output(array $structured, bool $json, string $text): void
    {
        echo ($json ? json_encode($structured, JsonRpc::WIRE_FLAGS) : $text) . PHP_EOL;
    }
}
