<?php

declare(strict_types=1);

namespace Knossos\Discovery\Manifest;

use Knossos\Discovery\DiscoveryException;
use Knossos\Discovery\JsonConfig;

/**
 * Reads a Claude Code plugin's hooks, MCP server and settings files for the
 * scripts their commands run, and the hooks modules a plugin's
 * `hooks/hooks.json` names under `modules`, which the engine loads (and its
 * test harness, `claude plugin test`, with them).
 */
final class AgentConfigManifest implements ManifestReader
{
    /** The suffixes of a file the engine loads as a hooks module. */
    private const MODULE_SUFFIXES = ['ts', 'tsx', 'jsx', 'js', 'mjs', 'cjs', 'mts', 'cts'];

    /** The entry points the commands in an agent config run. */
    public function read(string $relative, string $absolute, string $contents): array
    {
        // Read as text for paths, as a YAML file is: the commands are shell
        // lines, and `$CLAUDE_PLUGIN_ROOT/src/x.ts` leaves a token the path
        // reader anchors at the project root.
        $read = [
            'entry_points' => YamlPaths::entryPoints(
                // `$CLAUDE_PLUGIN_ROOT/src/x.ts` names `src/x.ts` in the
                // plugin; left in, the variable's name reads as a directory.
                preg_replace('#\$\{?[A-Za-z_][A-Za-z0-9_]*\}?/#', '/', self::jsonStrings($contents)) ?? '',
                $relative,
            ),
        ];
        $modules = self::hookModules($relative, $contents);
        if ($modules !== []) {
            $read['hook_modules'] = $modules;
        }

        return $read;
    }

    /**
     * The hooks modules a plugin's `hooks/hooks.json` names, resolved against
     * its folder, each once and sorted.
     *
     * Only the file at the plugin's default place counts, so the plugin is the
     * folder above `hooks/`; a `hooks.json` a `plugin.json` points at
     * elsewhere names none. A path that leaves the folder, a glob or a file
     * the engine does not load is no module either.
     *
     * @return list<string>
     */
    private static function hookModules(string $relative, string $contents): array
    {
        if (basename($relative) !== 'hooks.json' || basename(ManifestPaths::manifestDirectory($relative)) !== 'hooks') {
            return [];
        }
        try {
            $modules = JsonConfig::decode($contents)['modules'] ?? null;
        } catch (DiscoveryException) {
            return [];
        }
        if (!is_array($modules)) {
            return [];
        }

        $named = array_filter($modules, static fn(mixed $module): bool => is_string($module) && in_array(strtolower(pathinfo($module, PATHINFO_EXTENSION)), self::MODULE_SUFFIXES, true));

        return ManifestPaths::entryPoints(array_values($named), ManifestPaths::manifestDirectory($relative));
    }

    /**
     * Every string value in a JSON document, one per line, or the raw text when it does not parse.
     *
     * JSON may escape a slash as `\/`, which hides a path from a reader of
     * the raw text; the decoded strings carry it plainly.
     */
    private static function jsonStrings(string $contents): string
    {
        try {
            $decoded = JsonConfig::decode($contents, true);
        } catch (DiscoveryException) {
            return $contents;
        }
        $strings = [];
        array_walk_recursive($decoded, static function (mixed $value) use (&$strings): void {
            if (is_string($value)) {
                $strings[] = $value;
            }
        });

        return implode("\n", $strings);
    }
}
