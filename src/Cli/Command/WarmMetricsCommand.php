<?php

declare(strict_types=1);

namespace Knossos\Cli\Command;

use InvalidArgumentException;
use Knossos\Cli\CliCommand;
use Knossos\Cli\CliCommandContext;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\SnapshotMetricsWarmer;
use Knossos\Scan\MetricsWarmSpawner;

/**
 * Computes the trend and baseline figures a scan left uncached, so the pane's
 * next dashboard and the next review read them instead
 * ({@see SnapshotMetricsWarmer}).
 *
 * Every scan that publishes a snapshot starts it detached; nobody needs to
 * run it by hand. Without `--foreground` it starts that detached warmer and
 * returns at once. With it, it warms in this process, holding the project's
 * warm lock (`<db>.warm.<project>.lock`) for the run: a second warmer for the
 * same project finds the lock taken and exits at once, with status `busy` and
 * exit code 0.
 */
final class WarmMetricsCommand implements CliCommand
{
    /** {@inheritDoc} */
    public function supports(string $command): bool
    {
        return $command === 'warm-metrics';
    }

    /** {@inheritDoc} */
    public function allowedOptions(string $command): array
    {
        return ['db', 'json', 'foreground'];
    }

    /** {@inheritDoc} */
    public function run(string $command, array $positionals, array $options, CliCommandContext $context): int
    {
        $projectId = $positionals[0] ?? throw new InvalidArgumentException('Usage: knossos warm-metrics <project-id> [--foreground] [--db=FILE] [--json]');
        $json = $context->options->flag($options, 'json');
        if (!$context->options->flag($options, 'foreground')) {
            $started = !MetricsWarmSpawner::disabled() && (new MetricsWarmSpawner($context->installationRoot(), $context->databasePath()))->spawn($projectId);
            $context->output(['project_id' => $projectId, 'status' => $started ? 'started' : 'not_started'], $json, $started ? 'Started a warmer in the background.' : 'No warmer was started.');

            return CliCommand::EXIT_OK;
        }
        if (!is_file($context->databasePath())) {
            $context->output(['project_id' => $projectId, 'status' => 'no_database'], $json, 'There is no graph database to warm.');

            return CliCommand::EXIT_OK;
        }
        $lock = self::lock($context->databasePath(), $projectId);
        if ($lock === null) {
            $context->output(['project_id' => $projectId, 'status' => 'busy'], $json, 'Another warmer is running for this project.');

            return CliCommand::EXIT_OK;
        }
        try {
            $report = SnapshotMetricsWarmer::of(ArchitectureQueryService::forDatabase($context->database())->services())->warm($projectId);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $context->output(['status' => 'warmed'] + $report, $json, sprintf('Warmed %d figure set%s%s.', count($report['warmed']), count($report['warmed']) === 1 ? '' : 's', $report['stopped'] === null ? '' : ', then stopped: ' . $report['stopped']));

        return CliCommand::EXIT_OK;
    }

    /**
     * The project's warm lock, held, or null when another warmer holds it.
     * The file stays: removing it would let a warmer that opened it before
     * the removal lock a file nobody else can see.
     *
     * @return resource|null
     */
    public static function lock(string $databasePath, string $projectId): mixed
    {
        $handle = @fopen($databasePath . '.warm.' . preg_replace('/[^A-Za-z0-9_-]/', '_', $projectId) . '.lock', 'ce');
        if ($handle === false) {
            throw new InvalidArgumentException('Cannot open the warm lock beside ' . $databasePath . '.');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }
}
