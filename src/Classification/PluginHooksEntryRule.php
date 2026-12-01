<?php

declare(strict_types=1);

namespace Knossos\Classification;

use Knossos\Scanner\Protocol\Confidence;
use Knossos\Scanner\Protocol\NodeFact;
use Knossos\Scanner\Protocol\Origin;

/**
 * Tags the exported `register` of each hooks module a Claude Code plugin's
 * `hooks/hooks.json` names under `modules`: the function the engine calls
 * when it loads the plugin.
 *
 * The plugin's tests never import the module. They import the engine's
 * harness, and `claude plugin test` loads the plugin from its folder and runs
 * this `register`, whose hooks a test then drives. The role carries the
 * plugin's folder, so the untested-code walk can tell which tests load it.
 * Matching is by exact path, as for {@see ManifestEntryPointRule}, and the
 * paths come from discovery, the only stage that reads the manifest.
 */
final readonly class PluginHooksEntryRule implements ClassificationRule
{
    public const ROLE = 'plugin.hooks_entry';

    /** @param array<string, string> $modules project-relative path of a named hooks module => path of the `hooks/hooks.json` naming it */
    public function __construct(private array $modules) {}

    /** {@inheritDoc} */
    public function id(): string
    {
        return 'core.plugin.hooks_entry.v1';
    }

    /** {@inheritDoc} */
    public function classify(NodeFact $node): array
    {
        $path = $node->evidence->relativePath;
        $manifest = $this->modules[$path] ?? null;
        if ($manifest === null || $node->kind !== 'function' || $node->canonicalName !== $path . '#register' || ($node->attributes['exported'] ?? false) !== true) {
            return [];
        }

        return [
            new ClassificationFact(
                $node->localId,
                self::ROLE,
                $this->id(),
                Origin::Derived,
                // The harness loads every named module, so `register` runs;
                // which hooks then fire depends on what the test sends.
                Confidence::Probable,
                $node->evidence,
                // The folder above `hooks/`: where `claude plugin test` loads the plugin from.
                ['plugin_root' => self::pluginRoot($manifest), 'named_by' => $manifest],
            ),
        ];
    }

    /** The folder above the `hooks/` folder holding `$manifest`, `''` for the project root. */
    private static function pluginRoot(string $manifest): string
    {
        $root = dirname($manifest, 2);

        return $root === '.' ? '' : $root;
    }
}
