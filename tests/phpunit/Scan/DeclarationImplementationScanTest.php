<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scan;

use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\ScanLimits;
use PHPUnit\Framework\Attributes\Group;

/**
 * Through the TypeScript worker, so its own coverage sees it: a JavaScript file
 * shipped with a `.d.ts` beside it is what its importers call, not the
 * declaration, whether the declaration file declares the name or leaves it
 * out. And a spy whose implementation only throws, a tripwire, is reported
 * as one, though a spy pinning a value is not.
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

    /**
     * The worker's facts for every file, read through the coverage-aware
     * client so the worker's own coverage sees this scan.
     *
     * @return list<\Knossos\Scanner\Protocol\FileContribution>
     */
    private function contributions(): array
    {
        $client = $this->typescriptWorkerClient();
        try {
            return iterator_to_array($client->scan(['limits' => ScanLimits::DEFAULT,
                'root' => $this->root,
                'files' => ['plugin.d.ts', 'plugin.js', 'src/vault.ts', 'tests/vault.test.ts', 'vite.config.js'],
                'config_files' => ['tsconfig.json'],
            ]), false);
        } finally {
            $client->shutdown();
        }
    }

    public function testTheConfigCallsTheJavaScriptBesideTheDeclarationFile(): void
    {
        $edges = [];
        foreach ($this->contributions() as $contribution) {
            foreach ($contribution->edges as $edge) {
                if (in_array($edge->kind, ['calls', 'imports'], true) && str_starts_with($edge->sourceReference, 'ts:module:vite.config.js')) {
                    $edges[] = $edge->kind . ' ' . $edge->targetReference;
                }
            }
        }
        sort($edges);

        self::assertSame([
            'calls ts:function:plugin.js#buildInputsPlugin',
            'calls ts:function:plugin.js#digest',
            'calls ts:method:plugin.js#Stamp::write',
            'imports ts:module:plugin.js',
        ], $edges);
    }

    public function testAThrowingSpyOfAPrivateMemberIsMarkedAsOne(): void
    {
        $facts = json_encode($this->contributions(), JSON_THROW_ON_ERROR);

        self::assertSame(1, substr_count($facts, '"replacement":"raises"'), $facts);
    }
}
