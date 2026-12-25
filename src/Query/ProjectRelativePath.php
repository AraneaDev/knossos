<?php

declare(strict_types=1);

namespace Knossos\Query;

use InvalidArgumentException;
use Knossos\Filesystem\RelativePathRule;

/**
 * A path a caller wrote, as the project-relative path the graph stores:
 * `./src/x.php`, `src/x.php` and the absolute path under the project root all
 * name `src/x.php`. Shared by every reader that takes a path from a caller, so
 * one spelling never finds a file another misses.
 */
final class ProjectRelativePath
{
    /** Preserve literal Git names on request. Graph readers accept surrounding whitespace and alternate separators. */
    public static function of(string $root, string $path, bool $literal = false): string
    {
        $name = $literal ? $path : trim(str_replace('\\', '/', $path));
        $relative = str_starts_with($name, '/')
            ? (str_starts_with($name, $root . '/') ? substr($name, strlen($root) + 1) : null)
            : preg_replace('#^(\./)+#', '', $name);
        if ($relative === null || $relative === '' || !RelativePathRule::isContained($relative)) {
            if ($literal) {
                throw new InvalidArgumentException('File path is empty or outside the project.');
            }
            throw new InvalidArgumentException(sprintf('%s is outside the project (%s).', $path, $root));
        }

        return $relative;
    }
}
