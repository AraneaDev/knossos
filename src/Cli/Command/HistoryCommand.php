<?php

declare(strict_types=1);

namespace Knossos\Cli\Command;

use Closure;
use InvalidArgumentException;
use Knossos\Cli\CliCommand;
use Knossos\Cli\CliCommandContext;
use Knossos\Configuration\ProjectConfigurationLoader;
use Knossos\Query\RequestBudget;
use Knossos\Roots\AllowedRoots;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\HistorySpawner;
use Knossos\Scan\MetricsWarmSpawner;
use Knossos\Store\ProjectRepository;

/** Schedule local history independently of scanning, or run a finite batch in this process. */
final readonly class HistoryCommand implements CliCommand
{
    /** @param (Closure(list<string>): bool)|null $start runs the warmer's command line; a test's stand-in */
    public function __construct(private ?Closure $start = null) {}

    /** {@inheritDoc} */
    public function supports(string $command): bool
    {
        return $command === 'history-refresh';
    }

    /** {@inheritDoc} */
    public function allowedOptions(string $command): array
    {
        return ['db', 'json', 'foreground'];
    }

    /** {@inheritDoc} */
    public function run(string $command, array $positionals, array $options, CliCommandContext $context): int
    {
        $target = $positionals[0] ?? throw new InvalidArgumentException('Usage: knossos history-refresh <project> [--foreground] [--db=FILE] [--json]');
        $budget = RequestBudget::start(10_000, static fn(): int => hrtime(true));
        $context = $context->forTarget($target, $options, $budget);
        $foreground = $context->options->flag($options, 'foreground');
        $report = is_file($context->databasePath()) ? $this->refresh($target, $context, $foreground, $budget) : ['status' => 'no_database'];
        $context->output($report, $context->options->flag($options, 'json'), 'History: ' . $report['status'] . '.');

        return CliCommand::EXIT_OK;
    }

    /**
     * Resolve only an existing project. Never turn a graph row into authority
     * to access a directory, even when the caller supplied a path.
     *
     * @return array<string,mixed>
     */
    private function refresh(string $target, CliCommandContext $context, bool $foreground, RequestBudget $budget): array
    {
        $pdo = $context->database($budget);
        $projects = new ProjectRepository($pdo);
        $columns = ['id', 'root_realpath'];
        $project = $projects->find($target, $columns);
        $path = $project === null ? realpath($target) : false;
        if ($path !== false) {
            $project = $projects->byRoot($path, $columns);
        }
        $root = $project['root_realpath'] ?? '';
        if ($project === null || str_starts_with($root, 'bundle://') || realpath($root) !== $root) {
            return ['status' => 'unavailable'];
        }
        $roots = HistorySpawner::inherited($root) ?? ($path !== false
            ? new AllowedRoots([$path])
            : new AllowedRoots(AllowedRoots::fromEnvironment(), AllowedRoots::defaultConfigPath($context->databasePath())));
        $id = $project['id'];
        $report = ['project_id' => $id];
        if (!$foreground) {
            try {
                if (!ProjectConfigurationLoader::load($root, $roots)->historyEnabled) {
                    return $report + ['status' => 'disabled'];
                }
            } catch (\RuntimeException|InvalidArgumentException) {
                return $report + ['status' => 'unavailable'];
            }
            $started = (new HistorySpawner($context->installationRoot(), $context->databasePath()))->spawn($id, $root, $roots);
            return $report + ['status' => $started ? 'started' : 'not_started'];
        }

        $index = RuntimeFactory::historyIndex($pdo, $roots);
        // Release the writer between chunks. Another job can pick up the
        // checkpoint, or maintenance can retire the project at that boundary.
        $remaining = 16;
        do {
            $result = $index->refresh($id, $root, $budget);
        } while ($result->state === 'building' && --$remaining > 0 && !$budget->spent());
        // The prepared health answer ranks with this history: prepare it again when it would now rank otherwise.
        // A watcher comes here every few seconds, mostly with nothing new.
        if ($result->state === 'current' && !MetricsWarmSpawner::disabled(ProjectConfigurationLoader::load($root, $roots))
            && !$context->queries('warm-metrics', $root)->services()->storedHealth->settled($id)) {
            (new MetricsWarmSpawner($context->installationRoot(), $context->databasePath(), $this->start))->spawn($id);
        }

        return $report + ['status' => $result->state, 'generation' => $result->id, 'reasons' => $result->reasons, 'offset' => $result->offset];
    }
}
