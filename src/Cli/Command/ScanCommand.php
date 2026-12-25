<?php

declare(strict_types=1);

namespace Knossos\Cli\Command;

use InvalidArgumentException;
use Knossos\Cli\CliCommand;
use Knossos\Cli\CliCommandContext;
use Knossos\Query\ScannerFactory;
use Knossos\Scan\ScanOptions;
use Knossos\Scan\ScanProgress;
use Knossos\Scanner\Worker\WorkerExecutionPolicy;

/**
 * `scan`: build or refresh a project's graph, honouring interrupt signals.
 * It is an explicit scan, so it runs the project's external enrichers unless
 * `--no-enrichers` says otherwise.
 * A scan of an existing project is recorded in the scan ledger, so a turn
 * brief whose edits it took in can still report them.
 * `--progress` writes the scan's progress events to stderr as it runs
 * ({@see ScanProgress}); stdout is the same either way.
 * `--started-by` and `--boundaries-json` are for the MCP server, which runs
 * its scans through this command.
 */
final class ScanCommand implements CliCommand
{
    /** {@inheritDoc} */
    public function supports(string $command): bool
    {
        return $command === 'scan';
    }

    /** {@inheritDoc} */
    public function allowedOptions(string $command): array
    {
        return ['db', 'json', 'name', 'max-files', 'max-file-bytes', 'boundary', 'mode', 'snapshot-retention', 'worker-timeout-ms', 'worker-memory-mb', 'language-concurrency', 'no-enrichers', 'started-by', 'boundaries-json', 'progress'];
    }

    /** {@inheritDoc} */
    public function run(string $command, array $positionals, array $options, CliCommandContext $context): int
    {
        $root = $positionals[0] ?? throw new InvalidArgumentException('Usage: knossos scan <path> [--name=NAME] [--db=PATH] [--json]');
        $progress = $context->options->flag($options, 'progress') ? ScanProgress::toStream(STDERR) : null;
        $result = (new ScannerFactory($context->database(), $context->installationRoot(), $context->databasePath()))->ledgered([$root])->scan(
            $root,
            new ScanOptions(
                $context->options->single($options, 'name'),
                isset($options['max-files']) ? $context->options->integer($options, 'max-files', 100_000, 1, 100_000) : null,
                isset($options['max-file-bytes']) ? $context->options->integer($options, 'max-file-bytes', 2_000_000, 1, 100_000_000) : null,
                $this->boundaries($options, $context),
                $context->options->single($options, 'mode'),
                $progress === null ? $context->cancellationToken() : $progress->watching($context->cancellationToken()),
                isset($options['snapshot-retention']) ? $context->options->integer($options, 'snapshot-retention', 5, 0, 20) : null,
                isset($options['worker-timeout-ms']) ? $context->options->integer($options, 'worker-timeout-ms', 30_000, 1_000, 120_000) : null,
                isset($options['worker-memory-mb']) ? $context->options->integer($options, 'worker-memory-mb', 1024, 64, 65536) : null,
                // A plain `knossos scan` is explicit and runs the project's enrichers; the shared watcher's scans opt out.
                !$context->options->flag($options, 'no-enrichers'),
                startedBy: $this->startedBy($options, $context),
                progress: $progress,
                languageConcurrency: isset($options['language-concurrency'])
                    ? $context->options->integer($options, 'language-concurrency', WorkerExecutionPolicy::DEFAULT_LANGUAGE_CONCURRENCY, 1, WorkerExecutionPolicy::MAX_LANGUAGE_CONCURRENCY)
                    : null,
                releaseWorkers: true,
            ),
        );
        $context->output($result->jsonSerialize(), $context->options->flag($options, 'json'), $result->summary . "\nProject: " . $result->projectId . "\nSnapshot: " . $result->snapshotId);
        return CliCommand::EXIT_OK;
    }

    /**
     * The boundary overrides: `--boundary`, or `--boundaries-json`, which the
     * MCP server's scans pass because a list of names may hold a `:`, or be empty.
     *
     * @param array<string, list<string>> $options
     * @return list<array<string, mixed>>|null
     */
    private function boundaries(array $options, CliCommandContext $context): ?array
    {
        $json = $context->options->single($options, 'boundaries-json');
        if ($json !== null) {
            $boundaries = json_decode($json, true);
            if (!is_array($boundaries) || !array_is_list($boundaries) || array_filter($boundaries, static fn(mixed $boundary): bool => !is_array($boundary)) !== []) {
                throw new InvalidArgumentException('--boundaries-json must be a JSON list of boundary objects.');
            }

            return $boundaries;
        }

        return isset($options['boundary']) ? $context->options->boundaries($context->options->values($options, 'boundary')) : null;
    }

    /**
     * What asked for the scan, kept with a failure: `cli`, or what the MCP server passes for its own.
     *
     * @param array<string, list<string>> $options
     */
    private function startedBy(array $options, CliCommandContext $context): string
    {
        $startedBy = $context->options->single($options, 'started-by') ?? 'cli';
        if (!in_array($startedBy, ['cli', 'mcp', 'refresh'], true)) {
            throw new InvalidArgumentException('--started-by must be cli, mcp or refresh.');
        }

        return $startedBy;
    }
}
