<?php

declare(strict_types=1);

namespace Knossos\Cli;

use InvalidArgumentException;
use Knossos\Mcp\ResponseOptions;
use Knossos\Store\StableId;

/**
 * Parses `--flag` and `--key=value` arguments against a command's allow-list.
 *
 * Repeatable options collect rather than overwrite, so `--allow-root` can be given
 * more than once; an empty value is rejected rather than treated as absent.
 */
final class CliOptionParser
{
    /** The allowlist of a command that validates its own options and reports a failure its own way. */
    public const ANY = '*';

    /** From which positional argument on, counted from 0, a command takes names, files or text and no id. */
    private const TEXT_FROM = [
        'find-component' => 1, 'search-architecture' => 1, 'suggest-location' => 1, 'annotate-component' => 3,
        'creation-brief' => 1, 'check-fixtures' => 1, 'file-history' => 1, 'changed-files-impact' => 1, 'test-impact' => 1,
        'review-diff' => 1, 'architecture-context' => 1, 'file-context' => 0,
    ];

    /**
     * Split argv into positionals and options, rejecting anything outside the allow-list.
     *
     * @param list<string> $arguments
     * @param string $command the command they belong to, which decides what of them is text
     * @return array{0: list<string>, 1: array<string, list<string>>}
     */
    public function parse(array $arguments, string $command = ''): array
    {
        $positionals = [];
        $options = [];
        $endOfOptions = false;
        foreach ($arguments as $argument) {
            if ($endOfOptions || !str_starts_with($argument, '--')) {
                // An id copied from an earlier session can have the whole hash.
                $positionals[] = count($positionals) >= (self::TEXT_FROM[$command] ?? PHP_INT_MAX) ? $argument : StableId::short($argument);
                continue;
            }
            if ($argument === '--') {
                // Standard end-of-options marker: everything after it is a
                // positional argument, even if it starts with `--`.
                $endOfOptions = true;
                continue;
            }
            $parts = explode('=', substr($argument, 2), 2);
            $name = $parts[0];
            if ($name === '') {
                throw new InvalidArgumentException('Invalid empty option.');
            }
            // A bare `--name` is stored as '': a switch reads it as on, and a
            // value option refuses it rather than taking a made-up value.
            $options[$name][] = StableId::typed($parts[1] ?? '', $name);
        }
        return [$positionals, $options];
    }

    /**
     * Rejects any option name not present in the command's allowlist so typos
     * apply an explicit error rather than silently falling back to defaults.
     * An allowlist of {@see self::ANY} leaves the check to the command itself.
     *
     * @param array<string, list<string>> $options
     * @param list<string> $allowed
     */
    public function validate(array $options, array $allowed): void
    {
        if ($allowed === [self::ANY]) {
            return;
        }
        foreach (array_keys($options) as $name) {
            if (!in_array($name, $allowed, true)) {
                if (in_array('response-profile', $allowed, true)) {
                    $replacement = ['verbosity' => 'response-profile', 'max-chars' => 'max-bytes'][$name] ?? null;
                    if ($replacement !== null) {
                        $hint = $name === 'verbosity' ? ' Use standard in place of compact.' : '';
                        throw new InvalidArgumentException("Replace --$name with --$replacement.$hint");
                    }
                }
                throw new InvalidArgumentException(sprintf('Unknown option: --%s', $name));
            }
        }
    }

    /**
     * Normalize presentation options before project lookup or query admission.
     * @param array<string, list<string>> $options
     */
    public function response(string $command, array $options): ResponseOptions
    {
        $arguments = [];
        if (isset($options['response-profile'])) {
            $arguments['response_profile'] = $this->single($options, 'response-profile');
        }
        if (isset($options['max-bytes'])) {
            $arguments['max_bytes'] = $this->integer($options, 'max-bytes', ResponseOptions::DEFAULT_BYTES, ResponseOptions::CEILINGS['minimal'], ResponseOptions::CEILINGS['full']);
        }

        return ResponseOptions::take($command, ['response_profile', 'max_bytes'], $arguments)[0];
    }

    /**
     * Resolves a boolean flag, treating an explicit `--flag=false|0|no|off` as
     * disabled (last occurrence wins) rather than the mere presence of the key.
     * A bare `--flag` and an empty `--flag=` are both on; an absent one is
     * `$default`, so a flag that is on unless turned off reads `--flag=false`.
     *
     * @param array<string, list<string>> $options
     */
    public function flag(array $options, string $name, bool $default = false): bool
    {
        if (!isset($options[$name]) || $options[$name] === []) {
            return $default;
        }
        $value = strtolower((string) $options[$name][array_key_last($options[$name])]);

        return !in_array($value, ['false', '0', 'no', 'off'], true);
    }

    /**
     * One value for an option, erroring when it was repeated.
     *
     * @param array<string, list<string>> $options
     */
    public function single(array $options, string $name): ?string
    {
        if (!isset($options[$name])) {
            return null;
        }
        if (count($options[$name]) !== 1) {
            throw new InvalidArgumentException(sprintf('--%s must have one non-empty value.', $name));
        }
        return self::value($options[$name][0], $name);
    }

    /**
     * Every value of a repeatable option, in order; none when it is absent.
     *
     * @param array<string, list<string>> $options
     * @return list<string>
     */
    public function values(array $options, string $name): array
    {
        return array_map(static fn(string $value): string => self::value($value, $name), $options[$name] ?? []);
    }

    /**
     * One value of a value option, refusing the empty value a bare `--name`
     * (or `--name=`) leaves: written without `=`, the value would otherwise
     * become a stray positional.
     */
    private static function value(string $value, string $name): string
    {
        if ($value === '') {
            throw new InvalidArgumentException(sprintf('--%s takes a value; write --%s=VALUE.', $name, $name));
        }
        return $value;
    }

    /**
     * An option parsed as an integer within bounds, rejecting anything else.
     *
     * @param array<string, list<string>> $options
     */
    public function integer(array $options, string $name, int $default, int $minimum, int $maximum): int
    {
        $value = $this->single($options, $name);
        if ($value === null) {
            return $default;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if (!is_int($parsed) || $parsed < $minimum || $parsed > $maximum) {
            throw new InvalidArgumentException(sprintf('--%s must be between %d and %d.', $name, $minimum, $maximum));
        }
        return $parsed;
    }

    /**
     * Repeated --boundary=NAME:path:PREFIX values parsed into boundary definitions.
     *
     * @param list<string> $values @return list<array<string, string>>
     */
    public function boundaries(array $values): array
    {
        $boundaries = [];
        foreach ($values as $value) {
            $parts = explode(':', $value, 3);
            if (count($parts) !== 3 || $parts[0] === '' || $parts[2] === '' || !in_array($parts[1], ['path', 'namespace'], true)) {
                throw new InvalidArgumentException('--boundary uses NAME:path:PREFIX or NAME:namespace:PREFIX.');
            }
            $boundaries[] = ['name' => $parts[0], $parts[1] . '_prefix' => $parts[2]];
        }
        return $boundaries;
    }
}
