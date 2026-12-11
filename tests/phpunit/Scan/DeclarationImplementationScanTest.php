<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scan;

use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * Through a real scan, so the worker's own coverage sees it: a JavaScript file
 * shipped with a `.d.ts` beside it is what its importers call, not the
 * declaration, whether the declaration file declares the name or leaves it
 * out. And a spy whose implementation only throws, a tripwire, replaces a
 * private member without bypassing anything, though a spy pinning a value does.
 */
#[Group('scan')]
#[Group('typescript-scanner')]
final class DeclarationImplementationScanTest extends KnossosTestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = self::scratchPath('knossos-declaration-implementation');
        $files = [
            'tsconfig.json' => '{"compilerOptions":{"module":"ESNext","moduleResolution":"bundler","strict":true,"noEmit":true},"include":["src/**/*.ts","tests/**/*.ts","plugin.d.ts"]}',
            'plugin.js' => "export function buildInputsPlugin() {\n    return { name: 'x' };\n}\nexport function digest() {\n    return 'd';\n}\nexport class Stamp {\n    write() {}\n}\n",
            'plugin.d.ts' => "export declare function digest(): string;\nexport declare class Stamp {\n    write(): void;\n}\n",
            'vite.config.js' => "import { buildInputsPlugin, digest, Stamp } from './plugin.js'\nnew Stamp().write()\ndigest()\nexport default { plugins: [buildInputsPlugin()] }\n",
            'src/vault.ts' => "export class Vault {\n    private secret(): string {\n        return 's';\n    }\n    open(): string {\n        return this.secret();\n    }\n}\n",
            'tests/vault.test.ts' => "import { expect, it, vi } from 'vitest';\nimport { Vault } from '../src/vault';\n\nit('never reads the secret when closed', () => {\n    const vault = new Vault();\n    vi.spyOn(vault as any, 'secret').mockImplementation(() => {\n        throw new Error('the secret was read');\n    });\n    expect(vault).toBeDefined();\n});\n\nit('opens with a pinned secret', () => {\n    const vault = new Vault();\n    vi.spyOn(vault as any, 'secret').mockReturnValue('x');\n    expect(vault.open()).toBe('x');\n});\n",
        ];
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname($this->root . '/' . $path))) {
                mkdir(dirname($this->root . '/' . $path), 0o700, true);
            }
            file_put_contents($this->root . '/' . $path, $contents);
        }
    }

    public function testTheConfigCallsTheJavaScriptBesideTheDeclarationFile(): void
    {
        $pdo = $this->freshTestDatabase();
        (new ProjectScanService($pdo, self::repositoryRoot(), [$this->root]))->scan($this->root);

        $targets = $pdo->query(
            "SELECT e.kind || ' ' || t.canonical_name FROM edges e JOIN nodes s ON s.id = e.source_id JOIN files sf ON sf.id = s.file_id"
            . " JOIN nodes t ON t.id = e.target_id JOIN files tf ON tf.id = t.file_id WHERE sf.relative_path = 'vite.config.js' AND e.kind IN ('calls', 'imports') ORDER BY 1",
        )->fetchAll(PDO::FETCH_COLUMN);

        self::assertSame(['calls plugin.js#Stamp::write', 'calls plugin.js#buildInputsPlugin', 'calls plugin.js#digest', 'imports plugin.js'], $targets);
    }

    public function testAThrowingSpyOfAPrivateMemberIsNoVisibilityBreach(): void
    {
        $pdo = $this->freshTestDatabase();
        (new ProjectScanService($pdo, self::repositoryRoot(), [$this->root]))->scan($this->root);

        $lines = $pdo->query(
            "SELECT f.start_line FROM test_findings f JOIN projects p ON p.id = f.project_id AND f.last_scan_id = p.active_scan_id WHERE f.category = 'VISIBILITY_BREACH' ORDER BY 1",
        )->fetchAll(PDO::FETCH_COLUMN);

        self::assertSame([14], array_map('intval', $lines));
    }
}
