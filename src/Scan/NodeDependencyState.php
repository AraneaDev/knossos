<?php

declare(strict_types=1);

namespace Knossos\Scan;

use Knossos\Discovery\UnitKind;

/**
 * What is installed beside each package.json, as a part of the TypeScript
 * cache key.
 *
 * Installing dependencies changes what every import of a package resolves to,
 * yet touches no file discovery hashes, and when node_modules is absent the
 * compiler skips every probe below it, so no recorded read disagrees once it
 * exists. Without this a rescan after `npm ci` reused every contribution built
 * without the dependencies, and only a full scan saw them.
 *
 * Per package: the bytes of its lockfile, whether node_modules exists, and the
 * bytes of the metadata file the package manager rewrites on every install
 * (npm's `node_modules/.package-lock.json`, pnpm's `.modules.yaml`, yarn's
 * `.yarn-state.yml` or `.yarn-integrity`). Content rather than mtimes, so a
 * reinstall of the same tree keeps the cache.
 */
final class NodeDependencyState
{
    private const LOCKFILES = ['package-lock.json', 'npm-shrinkwrap.json', 'pnpm-lock.yaml', 'yarn.lock', 'bun.lock', 'bun.lockb'];

    private const INSTALL_MARKERS = ['.package-lock.json', '.modules.yaml', '.yarn-state.yml', '.yarn-integrity'];

    private function __construct() {}

    /**
     * One line per fact, sorted, or an empty list for a project with no
     * package.json, whose key then stays what it was.
     *
     * @param list<object> $units discovered units, each with `kind` and `configPath`
     * @return list<string>
     */
    public static function parts(string $rootRealpath, array $units): array
    {
        $parts = [];
        foreach ($units as $unit) {
            if ($unit->kind !== UnitKind::Node->value) {
                continue;
            }
            $directory = dirname((string) $unit->configPath);
            $prefix = $directory === '.' ? '' : $directory . '/';
            foreach (self::LOCKFILES as $lockfile) {
                $hash = self::fileHash($rootRealpath, $prefix . $lockfile);
                if ($hash !== null) {
                    $parts[] = 'lockfile:' . $prefix . $lockfile . '=' . $hash;
                }
            }
            $nodeModules = $prefix . 'node_modules';
            if (!self::insideDirectory($rootRealpath, $nodeModules)) {
                $parts[] = 'node_modules:' . $nodeModules . '=absent';
                continue;
            }
            $parts[] = 'node_modules:' . $nodeModules . '=present';
            foreach (self::INSTALL_MARKERS as $marker) {
                $hash = self::fileHash($rootRealpath, $nodeModules . '/' . $marker);
                if ($hash !== null) {
                    $parts[] = 'installed:' . $nodeModules . '/' . $marker . '=' . $hash;
                }
            }
        }
        $parts = array_values(array_unique($parts));
        sort($parts, SORT_STRING);

        return $parts;
    }

    /** Whether a relative path is a directory that resolves inside the root. */
    private static function insideDirectory(string $rootRealpath, string $relative): bool
    {
        $real = realpath($rootRealpath . '/' . $relative);

        return $real !== false && is_dir($real) && self::inside($rootRealpath, $real);
    }

    /** The SHA-256 of a regular file that resolves inside the root, or null. */
    private static function fileHash(string $rootRealpath, string $relative): ?string
    {
        $real = realpath($rootRealpath . '/' . $relative);
        if ($real === false || !is_file($real) || !self::inside($rootRealpath, $real)) {
            return null;
        }
        $hash = @hash_file('sha256', $real);

        return $hash === false ? null : $hash;
    }

    /** Whether a resolved path is the root or lies below it. */
    private static function inside(string $rootRealpath, string $real): bool
    {
        return $real === $rootRealpath || str_starts_with($real, rtrim($rootRealpath, '/') . '/');
    }
}
