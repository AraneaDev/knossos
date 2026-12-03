<?php

declare(strict_types=1);

/**
 * A file's logical lines: trimmed, without blank lines, without block
 * comments (opened by a line starting `/*` or `/**`, closed by the first
 * star-slash after it, on that line or a later one) and without lines that
 * start a line comment (`//`, `#`) or continue a docblock (`*`). Code after
 * the closing star-slash on the same line is kept. Only a line's start opens
 * a comment, so a `/*` inside a string literal is text.
 *
 * @param list<string> $lines
 * @return list<string>
 */
function logicalLines(array $lines): array
{
    $logical = [];
    $inComment = false;
    foreach ($lines as $line) {
        $line = trim($line);
        if ($inComment) {
            $close = strpos($line, '*/');
            if ($close === false) {
                continue;
            }
            $inComment = false;
            $line = trim(substr($line, $close + 2));
        }
        while (str_starts_with($line, '/*')) {
            $close = strpos($line, '*/', 2);
            if ($close === false) {
                $inComment = true;
                $line = '';
                break;
            }
            $line = trim(substr($line, $close + 2));
        }
        if ($line !== '' && !str_starts_with($line, '//') && !str_starts_with($line, '#') && !str_starts_with($line, '*')) {
            $logical[] = $line;
        }
    }

    return $logical;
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
