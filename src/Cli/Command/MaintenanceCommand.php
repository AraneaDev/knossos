<?php

declare(strict_types=1);

namespace Knossos\Cli\Command;

use InvalidArgumentException;
use Knossos\Cli\CliCommand;
use Knossos\Cli\CliCommandContext;
use Knossos\Query\ScannerFactory;
use Knossos\Roots\AllowedRoots;
use Knossos\Roots\RootsFile;
use Knossos\Runtime\DoctorService;

/** Database upkeep and the destructive removals, each previewing unless `--execute` is given. */
final class MaintenanceCommand implements CliCommand
{
    /** {@inheritDoc} */
    public function supports(string $command): bool
    {
        return in_array($command, ['doctor', 'remove-project', 'move-project', 'export-notes', 'import-notes', 'cleanup-stale-scans', 'maintain-database'], true);
    }

    /** {@inheritDoc} */
    public function allowedOptions(string $command): array
    {
        return match ($command) {
            'doctor' => ['db', 'json', 'clients'],
            'remove-project', 'move-project' => ['db', 'json', 'execute'],
            'export-notes' => ['db', 'json', 'file'],
            'import-notes' => ['db', 'json', 'file', 'execute'],
            'cleanup-stale-scans' => ['db', 'json', 'older-than-hours', 'execute'],
            default => ['db', 'json', 'execute', 'backup-name'],
        };
    }

    /** {@inheritDoc} */
    public function run(string $command, array $positionals, array $options, CliCommandContext $context): int
    {
        return match ($command) {
            'doctor' => $this->doctor($options, $context),
            'remove-project' => $this->removeProject($positionals, $options, $context),
            'move-project' => $this->moveProject($positionals, $options, $context),
            'export-notes' => $this->exportNotes($positionals, $options, $context),
            'import-notes' => $this->importNotes($positionals, $options, $context),
            'cleanup-stale-scans' => $this->cleanup($positionals, $options, $context),
            default => $this->maintain($positionals, $options, $context),
        };
    }

    /**
     * Run the runtime health checks and render them.
     *
     * @param array<string, list<string>> $options
     */
    private function doctor(array $options, CliCommandContext $context): int
    {
        if ($context->options->flag($options, 'clients')) {
            $clients = DoctorService::clients($context->installationRoot(), $context->databasePath());
            $lines = [];
            foreach ($clients['clients'] as $name => $details) {
                $lines[] = $name . ' (user)';
                foreach ($details as $field => $value) {
                    $lines[] = sprintf('  %s: %s', $field, $value ?? 'unknown');
                }
            }
            $context->output($clients, $context->options->flag($options, 'json'), implode("\n", $lines));
            return $clients['ok'] ? CliCommand::EXIT_OK : CliCommand::EXIT_GATE_FAILED;
        }
        $report = (new DoctorService($context->database(), $context->installationRoot(), $context->databasePath()))->run();
        $text = ($report['ok'] ? 'Knossos doctor: healthy' : 'Knossos doctor: problems found')
            . ($report['warnings'] > 0 ? sprintf(', %d warning(s)', $report['warnings']) : '') . "\n";
        foreach ($report['checks'] as $check) {
            $text .= sprintf("[%s] %s: %s\n", strtoupper($check['status']), $check['name'], $check['detail']);
        }
        $context->output($report, $context->options->flag($options, 'json'), rtrim($text));
        return $report['ok'] ? CliCommand::EXIT_OK : CliCommand::EXIT_GATE_FAILED;
    }

    /**
     * Delete a project and its graph, previewing unless --execute.
     *
     * @param list<string> $positionals @param array<string, list<string>> $options
     */
    private function removeProject(array $positionals, array $options, CliCommandContext $context): int
    {
        $projectId = $positionals[0] ?? throw new InvalidArgumentException('Usage: knossos remove-project <project-id> [--execute] [--json]');
        $result = $context->maintenance()->removeProject($projectId, $context->options->flag($options, 'execute'));
        $context->output($result->jsonSerialize(), $context->options->flag($options, 'json'), $result->summary);
        return CliCommand::EXIT_OK;
    }

    /**
     * Carry a moved checkout's notes to its new root, previewing unless --execute.
     *
     * The CLI is the one caller that may extend roots.json: whoever runs it can
     * already edit that file, which a tool call cannot be assumed to.
     *
     * @param list<string> $positionals @param array<string, list<string>> $options
     */
    private function moveProject(array $positionals, array $options, CliCommandContext $context): int
    {
        [$from, $to] = count($positionals) === 2
            ? $positionals
            : throw new InvalidArgumentException('Usage: knossos move-project <old root|project id> <new root> [--execute] [--db=PATH] [--json]');
        $target = realpath($to);
        $scanner = (new ScannerFactory($context->database(), $context->installationRoot(), $context->databasePath()))->ledgered([$target === false ? $to : $target]);
        $roots = new RootsFile(AllowedRoots::defaultConfigPath($context->databasePath()));
        $result = $context->maintenance()->moveProject($from, $to, $context->options->flag($options, 'execute'), $scanner, $roots);
        $context->output($result->jsonSerialize(), $context->options->flag($options, 'json'), $result->summary);
        return CliCommand::EXIT_OK;
    }

    /**
     * Write a scanned checkout's annotations to a notes file.
     *
     * @param list<string> $positionals @param array<string, list<string>> $options
     */
    private function exportNotes(array $positionals, array $options, CliCommandContext $context): int
    {
        $result = $context->maintenance()->exportNotes($positionals[0] ?? (getcwd() ?: '.'), $context->options->single($options, 'file'));
        $context->output($result->jsonSerialize(), $context->options->flag($options, 'json'), $result->summary);
        return CliCommand::EXIT_OK;
    }

    /**
     * Import a notes file into the checkout's project, previewing unless --execute.
     *
     * @param list<string> $positionals @param array<string, list<string>> $options
     */
    private function importNotes(array $positionals, array $options, CliCommandContext $context): int
    {
        $root = $positionals[0] ?? (getcwd() ?: '.');
        $real = realpath($root);
        $scanner = (new ScannerFactory($context->database(), $context->installationRoot(), $context->databasePath()))->ledgered([$real === false ? $root : $real]);
        // The spec lets the CLI name any file, so only the default one is held to the root.
        $file = $context->options->single($options, 'file');
        $result = $context->maintenance()->importNotes($root, $file, $context->options->flag($options, 'execute'), $scanner, $file === null);
        $context->output($result->jsonSerialize(), $context->options->flag($options, 'json'), $result->summary);
        return CliCommand::EXIT_OK;
    }

    /**
     * Drop stale scan records, previewing unless --execute.
     *
     * @param list<string> $positionals @param array<string, list<string>> $options
     */
    private function cleanup(array $positionals, array $options, CliCommandContext $context): int
    {
        $projectId = $positionals[0] ?? throw new InvalidArgumentException('Usage: knossos cleanup-stale-scans <project-id> [--older-than-hours=N] [--execute]');
        $result = $context->maintenance()->cleanupStaleScans(
            $projectId,
            $context->options->integer($options, 'older-than-hours', 24, 1, 8760),
            $context->options->flag($options, 'execute'),
        );
        $context->output($result->jsonSerialize(), $context->options->flag($options, 'json'), $result->summary);
        return CliCommand::EXIT_OK;
    }

    /**
     * Run one database maintenance action.
     *
     * @param list<string> $positionals @param array<string, list<string>> $options
     */
    private function maintain(array $positionals, array $options, CliCommandContext $context): int
    {
        $action = $positionals[0] ?? throw new InvalidArgumentException('Usage: knossos maintain-database <integrity|checkpoint|optimize|vacuum|backup> [options]');
        $result = $context->maintenance()->maintain(
            $action,
            $context->options->flag($options, 'execute'),
            $context->options->single($options, 'backup-name'),
        );
        $context->output($result->jsonSerialize(), $context->options->flag($options, 'json'), $result->summary);
        return ($result->data['ok'] ?? true) ? CliCommand::EXIT_OK : CliCommand::EXIT_GATE_FAILED;
    }
}
