<?php

declare(strict_types=1);

namespace Knossos\Cli\Command;

use InvalidArgumentException;
use Knossos\Cli\CliCommand;
use Knossos\Cli\CliCommandContext;
use Knossos\Install\ClientRepair;

/** Show the proposed user registration edit unless explicitly authorized to write. */
final class ClientRepairCommand implements CliCommand
{
    /** {@inheritDoc} */
    public function supports(string $command): bool
    {
        return $command === 'repair-client';
    }

    /** {@inheritDoc} */
    public function allowedOptions(string $command): array
    {
        return ['execute', 'json'];
    }

    /** {@inheritDoc} */
    public function run(string $command, array $positionals, array $options, CliCommandContext $context): int
    {
        if (count($positionals) !== 1 || !in_array($positionals[0], ['claude', 'codex'], true)
            || (isset($options['execute']) && $options['execute'] !== [''])) {
            throw new InvalidArgumentException('Usage: knossos repair-client <claude|codex> [--execute] [--json]');
        }
        $report = (new ClientRepair($context->installationRoot()))->run($positionals[0], isset($options['execute']));
        $lines = [$report['client'] . ' (user) ' . $report['status']];
        if (isset($report['field'])) {
            $lines[] = $report['field'] . ' from ' . $report['from'] . ' to ' . $report['to'];
        }
        if (isset($report['backup'])) {
            $lines[] = 'Backup beside settings file ' . $report['backup'];
        }
        $lines[] = $report['next'];
        $context->output($report, $context->options->flag($options, 'json'), implode("\n", $lines));
        return in_array($report['status'], ['preview', 'applied', 'unchanged'], true) ? self::EXIT_OK : self::EXIT_GATE_FAILED;
    }
}
