<?php

declare(strict_types=1);

namespace Knossos\Cli\Command;

use InvalidArgumentException;
use Knossos\Cli\CliCommand;
use Knossos\Cli\CliCommandContext;
use Knossos\Configuration\ConfigurationEditor;
use Knossos\Configuration\ProjectConfigurationLoader;
use Knossos\Discovery\DiscoveryException;
use Knossos\Roots\AllowedRoots;
use Knossos\Roots\RootException;
use Knossos\Roots\RootGuard;

/**
 * Lists a project's settings, and changes one of them in its `knossos.json`.
 *
 * The pane's Config tab reads and writes through this command too, with
 * `--json`, where a change that cannot be made is an answer (`refused`, with
 * why) rather than a failure, since the pane shows it. Preview by default, as
 * every command that writes: `--execute` makes the change, and `--expect`
 * holds it to the file whose hash an earlier answer gave.
 */
final class ConfigCommand implements CliCommand
{
    private const OPTIONS = ['db', 'json', 'set', 'value', 'unset', 'execute', 'expect'];

    /** {@inheritDoc} */
    public function supports(string $command): bool
    {
        return $command === 'config';
    }

    /** {@inheritDoc} */
    public function allowedOptions(string $command): array
    {
        return self::OPTIONS;
    }

    /** {@inheritDoc} */
    public function run(string $command, array $positionals, array $options, CliCommandContext $context): int
    {
        $context->options->validate($options, self::OPTIONS);
        $json = $context->options->flag($options, 'json');
        $set = $context->options->single($options, 'set');
        $unset = $context->options->single($options, 'unset');
        $value = $context->options->single($options, 'value');
        if (count($positionals) > 1 || ($set !== null && $unset !== null) || ($set === null) !== ($value === null)) {
            throw new InvalidArgumentException('Usage: knossos config [path] [--set=KEY --value=VALUE | --unset=KEY] [--execute] [--expect=HASH] [--json]');
        }
        try {
            $roots = new AllowedRoots(AllowedRoots::fromEnvironment(), AllowedRoots::defaultConfigPath($context->databasePath()));
            $root = (new RootGuard($roots))->resolve($positionals[0] ?? self::nearest());
            // Refused as a scan would refuse it: nothing is listed from, or added to, a file that breaks a rule.
            ProjectConfigurationLoader::load($root, $roots);
            $editor = new ConfigurationEditor($root);
            $key = $set ?? $unset;
            $answer = $key === null
                ? $editor->read()
                : $editor->change($key, $value, $context->options->flag($options, 'execute'), $context->options->single($options, 'expect'));
        } catch (DiscoveryException | InvalidArgumentException | RootException $refused) {
            $reason = (string) preg_replace('/^PROJECT_CONFIG_[A-Z_]+: /', '', $refused->getMessage());
            if (!$json) {
                throw new InvalidArgumentException($reason, previous: $refused);
            }
            $context->output(['status' => 'refused', 'reason' => $reason], true, '');

            return CliCommand::EXIT_OK;
        }
        $context->output($answer + ['root' => $root], $json, $key === null ? self::listing($root, $answer) : self::changing($root, $answer));

        return CliCommand::EXIT_OK;
    }

    /** The working directory, or the nearest folder above it that holds a configuration. */
    private static function nearest(): string
    {
        $here = (string) getcwd();
        for ($folder = $here; ; $folder = dirname($folder)) {
            if (is_file($folder . '/knossos.json') || is_file($folder . '/knossos.jsonc')) {
                return $folder;
            }
            if ($folder === dirname($folder)) {
                return $here;
            }
        }
    }

    /**
     * Every setting under its group: its value, whether that is the default, and what it does.
     *
     * @param array<string, mixed> $answer
     */
    private static function listing(string $root, array $answer): string
    {
        $lines = [$answer['exists'] ? sprintf('Settings in %s/%s', $root, $answer['file']) : sprintf('%s has no knossos.json, so every setting is at its default.', $root)];
        if ($answer['read_only'] !== null) {
            $lines[] = $answer['read_only'];
        }
        foreach ($answer['groups'] as $group => $title) {
            $lines[] = '';
            $lines[] = $title;
            foreach ($answer['settings'] as $setting) {
                if ($setting['group'] !== $group) {
                    continue;
                }
                $lines[] = sprintf('  %-42s %s', $setting['key'], self::holds($setting));
                $lines[] = '      ' . $setting['about'];
                foreach ($setting['entries'] ?? [] as $at => $entry) {
                    $lines[] = sprintf('      %3d  %s', $at, $entry['text']);
                }
            }
        }

        return implode(PHP_EOL, $lines);
    }

    /**
     * What a setting holds, as a person reads it.
     *
     * @param array<string, mixed> $setting
     */
    private static function holds(array $setting): string
    {
        if (isset($setting['entries'])) {
            return $setting['entries'] === [] ? 'none' : (string) count($setting['entries']);
        }
        if ($setting['value'] === null) {
            return $setting['unset'];
        }
        $value = is_bool($setting['value']) ? ($setting['value'] ? 'on' : 'off') : number_format($setting['value']);

        return trim($value . ' ' . $setting['unit']) . ($setting['set'] ? '' : ' (default)');
    }

    /**
     * What a change does, or would do.
     *
     * @param array<string, mixed> $answer
     */
    private static function changing(string $root, array $answer): string
    {
        if (!$answer['changed']) {
            return sprintf('%s already is that; nothing to change.', $answer['key']);
        }
        $lines = [
            sprintf('%s %s in %s/%s', $answer['executed'] ? 'Changed' : 'Would change', $answer['key'], $root, $answer['file']),
            '  from  ' . ($answer['before'] ?? 'nothing'),
            '  to    ' . ($answer['after'] ?? 'nothing'),
        ];
        if ($answer['looser']) {
            $lines[] = 'This makes a check less strict.';
        }
        $lines[] = $answer['next_scan'] ? 'It counts from the next scan.' : 'It counts from the next question.';
        if (!$answer['executed']) {
            $lines[] = 'Nothing is written yet; add --execute to change the file.';
        }

        return implode(PHP_EOL, $lines);
    }
}
