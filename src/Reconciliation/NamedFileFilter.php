<?php

declare(strict_types=1);

namespace Knossos\Reconciliation;

use InvalidArgumentException;
use Knossos\Discovery\FilesystemContentReader;
use Knossos\Discovery\GitIgnoreRules;
use Knossos\Discovery\IgnoreMatcher;
use Knossos\Scanner\Protocol\Evidence;
use Knossos\Scanner\Protocol\RelativePath;

/**
 * Which paths {@see NamedFiles} may make a file component of: a regular file
 * inside the project root, written from it, that discovery did not already
 * take as source and that neither the project's ignore patterns nor its
 * `.gitignore` files leave out.
 */
final readonly class NamedFileFilter
{
    /** The most of one `.gitignore` read. */
    private const GITIGNORE_MAX_BYTES = 2_000_000;

    private IgnoreMatcher $matcher;

    private GitIgnoreRules $gitIgnore;

    /**
     * @param string $root the project root's real path
     * @param array<string, true> $scanned the paths discovery took as source
     * @param list<string> $ignores the project's ignore patterns
     */
    public function __construct(private string $root, private array $scanned, array $ignores)
    {
        $this->matcher = new IgnoreMatcher($ignores);
        // What discovery leaves out the project's `.gitignore` files leave out here too.
        $this->gitIgnore = new GitIgnoreRules(static function (string $directory) use ($root): ?string {
            $path = $root . ($directory === '' ? '' : '/' . $directory) . '/.gitignore';

            return is_file($path) && !is_link($path) ? (new FilesystemContentReader())->read($path, self::GITIGNORE_MAX_BYTES)->bytes : null;
        });
    }

    /** Whether `$path` can be a file component: a project file no worker scans and nothing ignores. */
    public function admits(string $path): bool
    {
        return !isset($this->scanned[$path]) && self::isProjectFile($this->root, $path)
            && !$this->matcher->matchesWithAncestors($path) && !$this->gitIgnore->ignoresWithAncestors($path, false);
    }

    /**
     * Whether `$path`, as written from the root, is a regular file inside it.
     *
     * The path becomes the component's evidence, so it is held to the strict,
     * normalised form evidence requires: a looser check let a backslash or a
     * drive letter through to {@see Evidence}, which then refused it and
     * aborted the scan.
     */
    public static function isProjectFile(string $root, string $path): bool
    {
        try {
            RelativePath::assertValid($path);
        } catch (InvalidArgumentException) {
            return false;
        }
        $absolute = $root . '/' . $path;
        if (!is_file($absolute)) {
            return false;
        }
        $real = realpath($absolute);

        return $real !== false && str_starts_with($real, rtrim($root, '/') . '/');
    }
}
