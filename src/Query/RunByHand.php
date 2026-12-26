<?php

declare(strict_types=1);

namespace Knossos\Query;

/**
 * Which files a person or a build runs by path: scripts and seeds. Nothing in
 * the code names such a file, so having no caller says nothing about it.
 */
final class RunByHand
{
    /** Folders whose files are run by hand, wherever they are. */
    private const ANYWHERE = ['seeders', 'seeds', 'migrations'];

    /** And those only outside `src`: `src/tools` is as often a part of the product. */
    private const OUTSIDE_SOURCE = ['scripts', 'tools', 'bin'];

    private function __construct() {}

    /** Whether a file is run by hand: in a folder of scripts, or a seed itself. */
    public static function has(string $path): bool
    {
        $folders = explode('/', $path);
        $file = array_pop($folders);
        $folders = array_map(strtolower(...), $folders);
        $source = array_search('src', $folders, true);
        $outside = $source === false ? $folders : array_slice($folders, 0, $source);

        return array_intersect($folders, self::ANYWHERE) !== [] || array_intersect($outside, self::OUTSIDE_SOURCE) !== []
            || preg_match('/^[sS]eed(?![a-z])/', $file) === 1;
    }
}
