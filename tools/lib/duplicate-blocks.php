<?php

declare(strict_types=1);

/**
 * A file's logical lines: trimmed, without blank lines and without lines that
 * start a comment (`//`, `#`, `/*`, `/**`) or continue a block comment (`*`).
 *
 * @param list<string> $lines
 * @return list<string>
 */
function logicalLines(array $lines): array
{
    $trimmed = array_map(static fn(string $line): string => trim($line), $lines);

    return array_values(array_filter($trimmed, static fn(string $line): bool => $line !== '' && !str_starts_with($line, '//') && !str_starts_with($line, '#') && !str_starts_with($line, '/*') && !str_starts_with($line, '*')));
}

/**
 * How many logical lines a file's import prelude takes: the leading run of
 * `<?php`, `declare(`, `namespace` and `use` lines, a grouped `use` to the line
 * that ends it. Files that share their imports are not duplicates, so the
 * duplicate windows start after it.
 *
 * @param list<string> $logical
 */
function importPreludeLength(array $logical): int
{
    $length = 0;
    $inUse = false;
    foreach ($logical as $line) {
        if ($inUse) {
            $inUse = !str_ends_with($line, ';');
        } elseif (str_starts_with($line, 'use ')) {
            $inUse = !str_ends_with($line, ';');
        } elseif (!str_starts_with($line, '<?php') && !str_starts_with($line, 'declare(') && !str_starts_with($line, 'namespace ')) {
            break;
        }
        ++$length;
    }

    return $length;
}
