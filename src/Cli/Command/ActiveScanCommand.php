<?php

declare(strict_types=1);

namespace Knossos\Cli\Command;

use InvalidArgumentException;
use Knossos\Cli\CliCommand;
use Knossos\Cli\CliCommandContext;
use Knossos\Cli\ProjectDatabaseLocator;
use Knossos\Store\ProjectRepository;
use Knossos\Store\SqliteConnection;
use Throwable;

/**
 * Which snapshot a project's graph is at: `{status: ok, project_id,
 * snapshot_id, finished_at}`, `{status: none}` for a path no graph has
 * scanned, or `{status: error}`.
 *
 * The pane asks this every few seconds while no live watcher runs, to tell a
 * scan run elsewhere (a terminal, another session) from nothing having
 * happened, and reloads its dashboard only when the snapshot moved; the
 * dashboard read itself can take many seconds. So it is one row read, path
 * addressed like the session commands, never creates or migrates a database
 * (an absent one answers `none`), and always exits 0.
 */
final class ActiveScanCommand implements CliCommand
{
    /** {@inheritDoc} */
    public function supports(string $command): bool
    {
        return $command === 'active-scan';
    }

    /** {@inheritDoc} */
    public function allowedOptions(string $command): array
    {
        return ['db', 'json'];
    }

    /** {@inheritDoc} */
    public function run(string $command, array $positionals, array $options, CliCommandContext $context): int
    {
        $answer = $this->answer($positionals, $options, $context);
        $context->output($answer, $context->options->flag($options, 'json'), (string) ($answer['snapshot_id'] ?? $answer['status']));

        return CliCommand::EXIT_OK;
    }

    /**
     * The answer for the project at the path given (the working directory when none is).
     *
     * @param list<string> $positionals
     * @param array<string, list<string>> $options
     * @return array<string, mixed>
     */
    private function answer(array $positionals, array $options, CliCommandContext $context): array
    {
        try {
            $context->options->validate($options, $this->allowedOptions('active-scan'));
            if (count($positionals) > 1) {
                throw new InvalidArgumentException('Too many arguments.');
            }
            [$path, $databasePath] = (new ProjectDatabaseLocator())->target((string) ($positionals[0] ?? getcwd()), $options, $context);
            // Opening a path that is not there creates it: an absent graph is answered from nothing.
            if (!is_file($databasePath)) {
                return ['status' => 'none'];
            }
            $pdo = SqliteConnection::open($databasePath);
            $project = (new ProjectRepository($pdo))->resolvePath($path);
            if ($project === null || !is_string($project['active_scan_id'] ?? null)) {
                return ['status' => 'none'];
            }
            $finished = $pdo->prepare('SELECT finished_at FROM scans WHERE id = :id');
            $finished->execute(['id' => $project['active_scan_id']]);
            $at = $finished->fetchColumn();

            return ['status' => 'ok', 'project_id' => $project['id'], 'snapshot_id' => $project['active_scan_id'], 'finished_at' => is_string($at) ? $at : null];
        } catch (Throwable) {
            return ['status' => 'error'];
        }
    }
}
