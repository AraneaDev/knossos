<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Discovery\Manifest;

use Knossos\Discovery\Manifest\AgentConfigManifest;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The hooks modules a Claude Code plugin's `hooks/hooks.json` names, which the
 * engine loads, and its test harness with them: only from the file at the
 * plugin's default place, and only the paths that stay in its folder.
 */
#[Group('discovery')]
final class AgentConfigManifestTest extends KnossosTestCase
{
    public function testHooksJsonNamesItsModulesBesideIt(): void
    {
        $contents = (string) json_encode(['hooks' => [], 'modules' => ['./register.tsx', 'mod/extra.ts']], JSON_THROW_ON_ERROR);

        $result = (new AgentConfigManifest())->read('plugins/notes/hooks/hooks.json', '/unused', $contents);

        self::assertSame(['plugins/notes/hooks/mod/extra.ts', 'plugins/notes/hooks/register.tsx'], $result['hook_modules']);
    }

    /**
     * A path that leaves the hooks folder, a glob, a file no engine loads and
     * a value that is no string name no module; a hooks.json outside a
     * `hooks` folder, or with no `modules`, names none, and neither does
     * another agent config's `modules`.
     */
    public function testOnlyTheModulesOfAHooksJsonAtTheDefaultPlaceAreNamed(): void
    {
        $reader = new AgentConfigManifest();
        $named = (string) json_encode(['modules' => ['../up.ts', 'mod/*.ts', 'notes.md', 'hook.py', 7, './register.ts']], JSON_THROW_ON_ERROR);

        self::assertSame(['hooks/register.ts'], $reader->read('hooks/hooks.json', '/unused', $named)['hook_modules']);
        self::assertArrayNotHasKey('hook_modules', $reader->read('config/hooks.json', '/unused', $named));
        self::assertArrayNotHasKey('hook_modules', $reader->read('hooks/plugin.json', '/unused', $named));
        self::assertArrayNotHasKey('hook_modules', $reader->read('hooks/hooks.json', '/unused', '{"hooks":{}}'));
        self::assertArrayNotHasKey('hook_modules', $reader->read('hooks/hooks.json', '/unused', '{"modules":"./register.ts"}'));
        self::assertArrayNotHasKey('hook_modules', $reader->read('hooks/hooks.json', '/unused', '{not json'));
    }
}
