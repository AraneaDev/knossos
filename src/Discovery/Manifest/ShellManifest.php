<?php

declare(strict_types=1);

namespace Knossos\Discovery\Manifest;

use Knossos\Filesystem\RelativePathRule;

/**
 * Reads a shell script for the programs it runs, which nothing imports.
 */
final class ShellManifest implements ManifestReader
{
    /** The programs a command runs through before the one it names: `php bin/tool`, `exec bin/serve`. */
    private const RUNNERS = [
        'bash', 'sh', 'zsh', 'dash', 'ksh', 'php', 'python', 'python3', 'node', 'ruby', 'perl', 'tsx', 'ts-node',
        'exec', 'nohup', 'env', 'time', 'command', 'then', 'do', 'else', 'if', 'while', '!', 'sudo',
        'source', '.', 'xargs',
    ];

    /** The `xargs` options that take their value as the next word. */
    private const XARGS_VALUE_OPTIONS = ['-n', '-P', '-I', '-L', '-s', '-d', '-E', '-a'];

    /**
     * The entry points a shell script runs, and every path it launches with
     * the first line naming it (`launches`), which become its `launches` edges.
     */
    public function read(string $relative, string $absolute, string $contents): array
    {
        $entryPoints = [];
        $launches = [];
        $lines = self::anchoredLines($contents, $relative);
        $variables = self::variables($lines);
        // A line after one ending in `\` continues that command: the words are read as one command from its first line.
        $pending = null;
        $scrape = static function (string $text, int $first, array $anchors) use (&$entryPoints, &$launches, $relative): void {
            foreach (YamlPaths::entryPoints(self::withoutPrinted($text), $relative, $anchors) as $path) {
                $entryPoints[$path] = true;
                $launches[$path] ??= $first;
            }
        };
        foreach ($lines as $number => [$line, $anchors]) {
            if ($pending !== null && $pending[1] !== $number - 1) {
                // A heredoc body between the lines broke the continuation: the command so far is complete.
                $scrape($pending[0], $pending[2], $pending[3]);
                $pending = null;
            }
            // The anchors of every physical line of a joined command apply to it.
            $command = $pending !== null
                ? [$pending[0] . ' ' . $line, $pending[2], array_values(array_unique([...$pending[3], ...$anchors]))]
                : [$line, $number, $anchors];
            if (str_ends_with(rtrim($line), '\\')) {
                $pending = [substr(rtrim($command[0]), 0, -1), $number, $command[1], $command[2]];
                continue;
            }
            $pending = null;
            $scrape($command[0], $command[1], $command[2]);
            foreach (self::commandPaths($command[0], $relative, $command[2], $variables) as $path) {
                $launches[$path] ??= $command[1];
            }
        }
        if ($pending !== null) {
            $scrape($pending[0], $pending[2], $pending[3]);
        }
        ksort($launches, SORT_STRING);

        return [
            'entry_points' => array_keys($entryPoints),
            'launches' => array_map(static fn(string $path, int $line): array => ['path' => $path, 'line' => $line], array_keys($launches), $launches),
        ];
    }

    /**
     * Each line of the script with its comment stripped, by line number, and
     * the directories the `cd` commands reaching it change into, as a YAML
     * file's paths are read.
     *
     * `cd server && npx tsx src/scripts/reset.ts` names a path relative to the
     * directory the line changed into, and a `cd` on a line of its own moves
     * the lines after it until its `case` branch or block ends. Each line is
     * read from the project root, the script's own directory and whatever
     * `cd` reaches it; a path no file answers to under any of them names
     * nothing.
     *
     * The body of a heredoc (`<<EOF`, `<<-EOF`, a quoted or backslashed
     * delimiter) is text handed to the command on the line opening it, so its
     * lines are left out up to the line closing it. A heredoc that never
     * closes is read as no heredoc, so a misread `<<` hides nothing.
     *
     * @return array<int, array{0: string, 1: list<string>}>
     */
    private static function anchoredLines(string $contents, string $configPath): array
    {
        $directory = ManifestPaths::manifestDirectory($configPath);
        $raw = explode("\n", $contents);
        $lines = [];
        $current = [];
        for ($index = 0, $count = count($raw); $index < $count; ++$index) {
            $line = preg_replace('/(?:^|\s)#.*$/', '', $raw[$index]) ?? $raw[$index];
            $inline = self::shellCdTargets($line, $directory);
            $standalone = preg_match('/^\s*cd\s/', $line) === 1 && preg_match('/&&|;|\|/', $line) !== 1;
            $lines[$index + 1] = [$line, [...$current, ...$inline]];
            if ($standalone) {
                $current = $inline;
            } elseif (preg_match('/;;|^\s*(?:(?:esac|fi|done)\b|\})/', $line) === 1) {
                $current = [];
            }
            $index = self::heredocEnd($raw, $index, self::heredocDelimiters($line)) ?? $index;
        }

        return $lines;
    }

    /**
     * The line with each `printf` and `echo` command blanked: its arguments
     * are printed data, not programs, also after `then`, `do`, `else`, `!`,
     * `command` or `builtin`. Commands are split at the separators
     * outside quotes (`;`, `&`, `|`), so a command after a pipe stays.
     */
    private static function withoutPrinted(string $line): string
    {
        $masked = '';
        $segment = '';
        $quote = null;
        $flush = static function () use (&$masked, &$segment): void {
            $masked .= preg_match('/^\s*(?:(?:then|do|else|!|command|builtin)\s+)*(?:[A-Za-z_][A-Za-z0-9_]*=\S*\s+)*(?:printf|echo)(?:\s|$)/', $segment) === 1 ? '' : $segment;
            $segment = '';
        };
        for ($at = 0, $length = strlen($line); $at < $length; ++$at) {
            $char = $line[$at];
            if ($quote !== null) {
                $segment .= $char;
                if ($char === '\\' && $quote === '"' && $at + 1 < $length) {
                    $segment .= $line[++$at];
                } elseif ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '\'' || $char === '"') {
                $quote = $char;
                $segment .= $char;
            } elseif ($char === ';' || $char === '&' || $char === '|') {
                $flush();
                $masked .= ' ';
            } else {
                $segment .= $char;
            }
        }
        $flush();

        return $masked;
    }

    /**
     * The index of the line closing the last of the heredocs opened on line
     * `$opener`, each closed in turn; null when there are none or one never closes.
     *
     * @param list<string> $raw
     * @param list<array{0: string, 1: bool}> $heredocs
     */
    private static function heredocEnd(array $raw, int $opener, array $heredocs): ?int
    {
        $at = $opener;
        foreach ($heredocs as [$delimiter, $tabs]) {
            do {
                if (++$at >= count($raw)) {
                    return null;
                }
                $closing = rtrim($raw[$at], "\r");
            } while (($tabs ? ltrim($closing, "\t") : $closing) !== $delimiter);
        }

        return $heredocs === [] ? null : $at;
    }

    /**
     * The heredocs one line opens, in order: each delimiter, and whether its
     * `<<-` form lets the closing line be indented with tabs. The delimiter
     * is the whole word after `<<`, unquoted. A here-string (`<<<`), a `<<`
     * inside quotes and a shift inside `$(( ))` or `(( ))` open none.
     *
     * @return list<array{0: string, 1: bool}>
     */
    private static function heredocDelimiters(string $line): array
    {
        $heredocs = [];
        $quote = null;
        $arithmetic = 0;
        for ($at = 0, $length = strlen($line); $at < $length; ++$at) {
            $char = $line[$at];
            if ($quote !== null) {
                if ($char === '\\' && $quote === '"') {
                    ++$at;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '\\') {
                ++$at;
            } elseif ($char === '\'' || $char === '"') {
                $quote = $char;
            } elseif ($char === '(' && ($line[$at + 1] ?? '') === '(') {
                ++$arithmetic;
                ++$at;
            } elseif ($char === ')' && $arithmetic > 0 && ($line[$at + 1] ?? '') === ')') {
                --$arithmetic;
                ++$at;
            } elseif ($char === '<' && $arithmetic === 0 && substr($line, $at, 3) === '<<<') {
                $at += 2;
            } elseif ($char === '<' && $arithmetic === 0 && ($line[$at + 1] ?? '') === '<'
                && preg_match('/\G<<(-?)[ \t]*(?:\'([^\']+)\'|"([^"]+)"|\\\\?([^\s;&|<>()\'"\\\\]+))(?=[\s;&|<>)]|$)/', $line, $match, 0, $at) === 1) {
                $heredocs[] = [$match[2] . ($match[3] ?? '') . ($match[4] ?? ''), $match[1] === '-'];
                $at += strlen($match[0]) - 1;
            }
        }

        return $heredocs;
    }

    /**
     * The paths one line runs as a command, whatever their extension: the
     * command word itself when it is a path (`./tools/check`), or the script
     * an interpreter or `exec` is handed (`php bin/tool`). A word holding a
     * variable no single top-level assignment resolves, a glob or a home
     * directory names nothing literal, so it is left out, as is a
     * variable whose value holds several words (`exec $infection`). Each path
     * is read from the script's own directory, the project root and every
     * `cd` anchor of the line.
     *
     * @param list<string> $anchors
     * @param array<string, ?string> $variables
     * @return list<string>
     */
    private static function commandPaths(string $line, string $configPath, array $anchors, array $variables): array
    {
        $paths = [];
        foreach (preg_split('/&&|\|\||[;|()`]|\$\(/', $line) ?: [] as $command) {
            $words = preg_split('/\s+/', trim($command), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $word = null;
            $runner = false;
            $value = false;
            foreach ($words as $candidate) {
                $candidate = trim($candidate, '\'"');
                if ($value) {
                    $value = false;
                    continue;
                }
                if (in_array($candidate, self::RUNNERS, true)) {
                    $runner = $candidate;
                    continue;
                }
                // `xargs -n 1 php bin/x`: the option's value is no command.
                if ($runner === 'xargs' && in_array($candidate, self::XARGS_VALUE_OPTIONS, true)) {
                    $value = true;
                    continue;
                }
                // `FOO=1 bin/serve` sets a variable for the command; `python3 -u x.py` passes a flag to the runner.
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*=/', $candidate) === 1 || ($runner !== false && str_starts_with($candidate, '-'))) {
                    continue;
                }
                $word = $candidate;
                break;
            }
            $anchored = false;
            if ($word !== null) {
                $resolved = self::expand($word, $variables, ManifestPaths::manifestDirectory($configPath));
                [$word, $anchored] = $resolved ?? [null, false];
            }
            if ($word === null || !str_contains($word, '/') || preg_match('/[$*?~\\\\\s]/', $word) === 1 || str_starts_with($word, '/')) {
                continue;
            }
            $word = RelativePathRule::withoutDotSlash($word);
            // A word led by a computed directory is already read from the project root.
            $bases = $anchored ? [''] : array_unique([ManifestPaths::manifestDirectory($configPath), '', ...$anchors]);
            foreach ($bases as $anchor) {
                $path = ManifestPaths::withinProject(ManifestPaths::joinPath($anchor, $word));
                if ($path !== null && $path !== '' && !str_starts_with($path, 'node_modules/') && !str_starts_with($path, 'vendor/')) {
                    $paths[$path] = true;
                }
            }
        }

        return array_keys($paths);
    }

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
    private static function variables(array $lines): array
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
    private static function expand(string $word, array $variables, string $scriptDirectory, int $depth = 0): ?array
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

    /**
     * The project-relative directories the `cd` commands on one line change into.
     *
     * @return list<string>
     */
    private static function shellCdTargets(string $line, string $directory): array
    {
        preg_match_all('#\bcd\s+[\'"]?([A-Za-z0-9_][A-Za-z0-9_./-]*)#', $line, $matches);
        $anchors = [];
        foreach ($matches[1] as $target) {
            $target = rtrim(RelativePathRule::withoutDotSlash($target), '/');
            if ($target === '' || !RelativePathRule::isContained($target)) {
                continue;
            }
            $anchors[$target] = true;
            if ($directory !== '') {
                $anchors[$directory . '/' . $target] = true;
            }
        }

        return array_keys($anchors);
    }
}
