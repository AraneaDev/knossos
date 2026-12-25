<?php

declare(strict_types=1);

namespace Knossos\Cli\Command;

use Closure;
use InvalidArgumentException;
use Knossos\Cli\CliCommand;
use Knossos\Cli\CliCommandContext;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\SnapshotMetricsWarmer;
use Knossos\Scan\MetricsWarmSpawner;
use Knossos\Store\ProjectRepository;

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
 * exit code 0; the warmer holding it warms that one's scan instead
 * ({@see self::warmHeld()}).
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
        $services = $context->queries($command, (new ProjectRepository($context->database()))->rootOf($projectId))->services();
        $report = self::warmHeld(
            $lock,
            $context->databasePath(),
            $projectId,
            static fn(int $budgetMs, int &$longest): array => SnapshotMetricsWarmer::of($services, budgetMs: $budgetMs)->warm($projectId, $longest),
            static fn(): ?string => (new ProjectRepository($services->pdo))->activeScanOf($projectId),
            static fn(): int => hrtime(true),
        );
        $context->output(['status' => 'warmed'] + $report, $json, sprintf('Warmed %d figure set%s%s.', count($report['warmed']), count($report['warmed']) === 1 ? '' : 's', $report['stopped'] === null ? '' : ', then stopped: ' . $report['stopped']));

        return CliCommand::EXIT_OK;
    }

    /**
     * Warms under the held `$lock`, releases it, and hands over to a scan that
     * published too late for the warmer to see.
     *
     * The warmer goes on with a scan that publishes while it works, but one
     * that publishes after its last look at the active scan and before the
     * lock is released is missed twice: by this warmer, which is done, and by
     * that scan's own, which found the lock taken and exited. So once the lock
     * is released the active scan is read again. When it moved and the budget
     * ({@see SnapshotMetricsWarmer::BUDGET_MS}, counted from the first warm)
     * is not spent, the lock is taken again, without waiting, and the new scan
     * warmed with what is left; when it cannot be taken, another warmer holds
     * it and that one warms the new scan. The longest item so far is carried
     * from round to round, so a later round starts no item that, taking as
     * long, would end past the budget.
     *
     * @param resource $lock the project's warm lock, held
     * @param Closure(int, int): array{project_id: string, scan_id: string|null, warmed: list<string>, skipped: list<string>, superseded: list<string>, stopped: string|null} $warm one warm, given its budget in milliseconds and the longest item so far in nanoseconds, which it updates
     * @param Closure(): (string|null) $activeScan the project's active scan
     * @param Closure(): int $clock nanoseconds
     * @return array{project_id: string, scan_id: string|null, warmed: list<string>, skipped: list<string>, superseded: list<string>, stopped: string|null} every round's report, as one
     */
    public static function warmHeld(mixed $lock, string $databasePath, string $projectId, Closure $warm, Closure $activeScan, Closure $clock): array
    {
        $deadline = $clock() + SnapshotMetricsWarmer::BUDGET_MS * 1_000_000;
        $report = null;
        $longest = 0;
        while (true) {
            try {
                $round = $warm(max(1, intdiv($deadline - $clock(), 1_000_000)), $longest);
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            $report = $report === null ? $round : array_replace($round, [
                'warmed' => [...$report['warmed'], ...$round['warmed']],
                'skipped' => [...$report['skipped'], ...$round['skipped']],
                'superseded' => [...$report['superseded'], (string) $report['scan_id'], ...$round['superseded']],
            ]);
            $active = $activeScan();
            if ($round['stopped'] !== null || $active === null || $active === $round['scan_id'] || $clock() >= $deadline) {
                return $report;
            }
            $lock = self::lock($databasePath, $projectId);
            if ($lock === null) {
                return $report;
            }
        }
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
