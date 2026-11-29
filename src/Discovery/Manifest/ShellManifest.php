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
        foreach ($lines as $number => [$line, $anchors]) {
            $named = YamlPaths::entryPoints($line, $relative, $anchors);
            foreach ($named as $path) {
                $entryPoints[$path] = true;
            }
            foreach ([...$named, ...self::commandPaths($line, $relative, $anchors, $variables)] as $path) {
                $launches[$path] ??= $number;
            }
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
     * directory names nothing literal, so it is left out. Each path is read from the script's own directory, the
     * project root and every `cd` anchor of the line.
     *
     * @param list<string> $anchors
     * @param array<string, string> $variables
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
            if ($word !== null) {
                $word = self::expand($word, $variables);
            }
            if ($word === null || !str_contains($word, '/') || preg_match('/[$*?~\\\\]/', $word) === 1 || str_starts_with($word, '/')) {
                continue;
            }
            $word = RelativePathRule::withoutDotSlash($word);
            foreach (array_unique([ManifestPaths::manifestDirectory($configPath), '', ...$anchors]) as $anchor) {
                $path = ManifestPaths::withinProject(ManifestPaths::joinPath($anchor, $word));
                if ($path !== null && $path !== '' && !str_starts_with($path, 'node_modules/') && !str_starts_with($path, 'vendor/')) {
                    $paths[$path] = true;
                }
            }
        }

        return array_keys($paths);
    }

    /**
     * The variables the script assigns exactly once, at the top level and
     * unconditionally (`NAME=word`, `NAME="…"`, `NAME='…'`), by name. A value
     * that holds a command substitution is kept as written, for `expand()` to
     * recognise the `$(cd … && pwd)` idiom. A variable assigned again, in a
     * branch, a loop or a function, or one with a value it cannot read, is
     * left out: the value at the command is unknown.
     *
     * @param array<int, array{0: string, 1: list<string>}> $lines
     * @return array<string, string>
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
                $value = self::assignedValue($match[2]);
                if ($value !== null) {
                    $found[$match[1]] = $value;
                }
            }
            $depth += preg_match_all('/(?:^|[;&|]|\bthen|\bdo|\belse)\s*(?:if|case|for|while|until|select)\b|\)\s*\{\s*$|^\s*\{\s*$/', $line);
            $depth = max(0, $depth);
        }

        return array_filter($found, static fn(string $name): bool => ($count[$name] ?? 0) === 1, ARRAY_FILTER_USE_KEY);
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
     * A command word with its simple variables replaced by their values. A
     * `${X:-default}` or `${X-default}` is its default, and a leading
     * `$ROOT/` is dropped when ROOT holds the `$(cd … && pwd)` idiom, so the
     * path is read from the project root and the script directory like any
     * other. Null when a `$` is left that no assigned value answers.
     *
     * @param array<string, string> $variables
     */
    private static function expand(string $word, array $variables, int $depth = 0): ?string
    {
        if (!str_contains($word, '$')) {
            return $word;
        }
        if ($depth > 5) {
            return null;
        }
        if (preg_match('/^\$\{[A-Za-z_][A-Za-z0-9_]*:?-(.*)\}$/', $word, $match) === 1) {
            return self::expand($match[1], $variables, $depth + 1);
        }
        if (preg_match('/^\$(?:\{([A-Za-z_][A-Za-z0-9_]*)\}|([A-Za-z_][A-Za-z0-9_]*))\/(.*)$/', $word, $match) === 1
            && self::isRoot($match[1] . $match[2], $variables, $depth)) {
            return self::expand($match[3], $variables, $depth + 1);
        }
        $failed = false;
        $expanded = preg_replace_callback(
            '/\$(?:\{([A-Za-z_][A-Za-z0-9_]*)\}|([A-Za-z_][A-Za-z0-9_]*))/',
            static function (array $match) use ($variables, $depth, &$failed): string {
                $name = $match[1] . ($match[2] ?? '');
                $value = isset($variables[$name]) && !self::isRoot($name, $variables, $depth)
                    ? self::expand($variables[$name], $variables, $depth + 1)
                    : null;
                $failed = $failed || $value === null;

                return $value ?? '';
            },
            $word,
        );

        return $failed || $expanded === null || str_contains($expanded, '$') ? null : $expanded;
    }

    /**
     * Whether a variable holds a directory, the `$(cd … && pwd)` idiom or a path under one.
     *
     * @param array<string, string> $variables
     */
    private static function isRoot(string $name, array $variables, int $depth): bool
    {
        $value = $variables[$name] ?? '';
        if (preg_match('/^\$\(\s*(?:\w+=\S*\s+)?cd\s.*&&\s*pwd\s*\)$/', $value) === 1) {
            return true;
        }

        return $depth <= 5 && preg_match('/^\$(?:\{(\w+)\}|(\w+))\//', $value, $match) === 1
            && self::isRoot($match[1] . ($match[2] ?? ''), $variables, $depth + 1);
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
