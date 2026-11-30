<?php

declare(strict_types=1);

namespace Knossos\Discovery\Manifest;

/**
 * The simple variables a shell script assigns, and a command word's expansion of them.
 */
final class ShellVariables
{
    /**
     * Every variable the script assigns, by name: its value when it is
     * assigned exactly once, at the top level and unconditionally
     * (`NAME=word`, `NAME="…"`, `NAME='…'`), else null, as the value at the
     * command is unknown after a second assignment, one in a branch, loop or
     * function, or one this cannot read. A value holding a command
     * substitution is kept as written, for `expand()` to recognise the
     * script-directory idiom. A name absent from the map is never assigned.
     *
     * @param array<int, array{0: string, 1: list<string>}> $lines
     * @return array<string, ?string>
     */
    public static function read(array $lines): array
    {
        $count = [];
        $found = [];
        $depth = 0;
        foreach ($lines as [$line]) {
            preg_match_all('/(?:^|[\s;&|(])(?:(?:export|local|readonly|declare|typeset)\s+)?([A-Za-z_][A-Za-z0-9_]*)=/', $line, $assigned);
            foreach ($assigned[1] as $name) {
                $count[$name] = ($count[$name] ?? 0) + 1;
            }
            $closers = preg_match_all('/(?:^|[;&|]|\bthen|\bdo|\belse)\s*(?:fi|esac|done)\b|^\s*\}/', $line);
            $depth -= $closers;
            if ($depth === 0 && preg_match('/^([A-Za-z_][A-Za-z0-9_]*)=(.*)$/', $line, $match) === 1) {
                $found[$match[1]] = self::assignedValue($match[2]);
            }
            $depth += preg_match_all('/(?:^|[;&|]|\bthen|\bdo|\belse)\s*(?:if|case|for|while|until|select)\b|\)\s*\{\s*$|^\s*function\s+\S.*\{\s*$|^\s*\{\s*$/', $line);
            $depth = max(0, $depth);
        }
        $variables = [];
        foreach ($count as $name => $assignments) {
            $variables[$name] = $assignments === 1 ? ($found[$name] ?? null) : null;
        }

        return $variables;
    }

    /** The value of one `NAME=` right-hand side, unquoted; null when it is not one plain word or substitution. */
    private static function assignedValue(string $raw): ?string
    {
        $raw = trim($raw);
        if (preg_match('/^\$\(.*\)$/', $raw) === 1 || preg_match('/^"\$\(.*\)"$/', $raw) === 1) {
            return trim($raw, '"');
        }
        if (preg_match('/^\'([^\'$]*)\'$/', $raw, $match) === 1) {
            return $match[1];
        }
        if (preg_match('/^"([^"`]*)"$/', $raw, $match) === 1 || preg_match('/^([^\s"\'`;&|<>()]*)$/', $raw, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    /**
     * A command word with its simple variables replaced by their values, and
     * whether a computed directory led it. `${X:-default}` and `${X-default}`
     * are X's value when the script assigns X, else the default (an
     * environment variable). `$(cd "$(dirname "$0")…" && pwd)` is the script's
     * directory with that `cd` path applied; a path built on it is folded
     * against the project root and read from there alone. Null when a `$` is
     * left that no assigned value answers, or a directory cannot be computed.
     *
     * @param array<string, ?string> $variables
     * @return array{0: string, 1: bool}|null
     */
    public static function expand(string $word, array $variables, string $scriptDirectory, int $depth = 0): ?array
    {
        if (!str_contains($word, '$')) {
            return [$word, false];
        }
        if ($depth > 5) {
            return null;
        }
        if (preg_match('/^\$\{([A-Za-z_][A-Za-z0-9_]*):?-(.*)\}$/', $word, $match) === 1) {
            return array_key_exists($match[1], $variables)
                ? self::expand('$' . $match[1], $variables, $scriptDirectory, $depth + 1)
                : self::expand($match[2], $variables, $scriptDirectory, $depth + 1);
        }
        $anchored = false;
        $failed = false;
        $expanded = preg_replace_callback(
            '/\$(?:\{([A-Za-z_][A-Za-z0-9_]*)\}|([A-Za-z_][A-Za-z0-9_]*))/',
            static function (array $match) use ($variables, $scriptDirectory, $depth, &$anchored, &$failed): string {
                $value = $variables[$match[1] . ($match[2] ?? '')] ?? null;
                $resolved = $value === null ? null : self::variableValue($value, $variables, $scriptDirectory, $depth + 1);
                $failed = $failed || $resolved === null;
                $anchored = $anchored || ($resolved[1] ?? false);

                return ($resolved[0] ?? '') === '' ? '.' : ($resolved[0] ?? '');
            },
            $word,
        );
        if ($failed || $expanded === null || str_contains($expanded, '$')) {
            return null;
        }
        if (!$anchored) {
            return [$expanded, false];
        }
        $folded = self::fold($expanded);

        return $folded === null ? null : [$folded, true];
    }

    /**
     * One variable's value: the script directory when it is the `cd`/`dirname`
     * idiom, else the value expanded in turn.
     *
     * @param array<string, ?string> $variables
     * @return array{0: string, 1: bool}|null
     */
    private static function variableValue(string $value, array $variables, string $scriptDirectory, int $depth): ?array
    {
        if (!str_starts_with($value, '$(')) {
            return self::expand($value, $variables, $scriptDirectory, $depth);
        }
        $idiom = '/^\$\(\s*(?:\w+=\S*\s+)?cd\s+(?:--\s+)?"?\$\(\s*dirname\s+(?:--\s+)?"?(?:\$0|\$\{BASH_SOURCE(?:\[0\])?\})"?\s*\)(\/[^"\s&;|$]*)?"?\s*&&\s*pwd\s*\)$/';
        if (preg_match($idiom, $value, $match) !== 1) {
            return null;
        }
        $directory = self::fold(ManifestPaths::joinPath($scriptDirectory, ltrim($match[1] ?? '', '/')));

        return $directory === null ? null : [$directory, true];
    }

    /** `$path` with its `.` and `..` segments folded; '' for the project root, null when it climbs above it. */
    private static function fold(string $path): ?string
    {
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                if ($segments === []) {
                    return null;
                }
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
    }
}
