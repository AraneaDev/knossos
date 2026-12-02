<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Classification;

use Knossos\Classification\PluginHooksEntryRule;
use Knossos\Scanner\Protocol\Confidence;
use Knossos\Scanner\Protocol\Evidence;
use Knossos\Scanner\Protocol\NodeFact;
use Knossos\Scanner\Protocol\Origin;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The exported `register` of a hooks module a plugin's `hooks/hooks.json`
 * names: what the engine calls, and its test harness with it.
 */
#[Group('classification')]
final class PluginHooksEntryRuleTest extends TestCase
{
    public function testTheExportedRegisterOfANamedModuleIsItsEntry(): void
    {
        $rule = new PluginHooksEntryRule(['plugins/notes/hooks/register.tsx' => 'plugins/notes/hooks/hooks.json']);

        $facts = $rule->classify(self::node('plugins/notes/hooks/register.tsx', 'register'));

        self::assertCount(1, $facts);
        self::assertSame(PluginHooksEntryRule::ROLE, $facts[0]->role);
        self::assertSame('core.plugin.hooks_entry.v1', $facts[0]->ruleId);
        self::assertSame(Confidence::Probable, $facts[0]->confidence);
        self::assertSame(['plugin_root' => 'plugins/notes', 'named_by' => 'plugins/notes/hooks/hooks.json'], $facts[0]->attributes);
        // A plugin at the project root.
        $root = (new PluginHooksEntryRule(['hooks/register.tsx' => 'hooks/hooks.json']))->classify(self::node('hooks/register.tsx', 'register'));
        self::assertSame('', $root[0]->attributes['plugin_root'] ?? null);
    }

    /**
     * Another declaration of the module, a `register` it does not export, one
     * that is no function, and the `register` of a module the manifest does
     * not name are no entry.
     */
    public function testAnythingButANamedModulesExportedRegisterIsNoEntry(): void
    {
        $rule = new PluginHooksEntryRule(['hooks/register.tsx' => 'hooks/hooks.json']);

        self::assertSame([], $rule->classify(self::node('hooks/register.tsx', 'portOf')));
        self::assertSame([], $rule->classify(self::node('hooks/register.tsx', 'register', exported: false)));
        self::assertSame([], $rule->classify(self::node('hooks/register.tsx', 'register', kind: 'variable')));
        self::assertSame([], $rule->classify(self::node('hooks/spare.tsx', 'register')));
    }

    private static function node(string $path, string $name, bool $exported = true, string $kind = 'function'): NodeFact
    {
        return new NodeFact("ts:{$kind}:{$path}#{$name}", $kind, "{$path}#{$name}", $name, Origin::Ast, Confidence::Certain, new Evidence($path, 3, 8), ['exported' => $exported]);
    }
}
