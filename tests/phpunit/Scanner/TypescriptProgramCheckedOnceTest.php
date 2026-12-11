<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scanner;

use Knossos\Scanner\Worker\ProcessScannerClient;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\ScanLimits;
use PHPUnit\Framework\Attributes\Group;

/**
 * A project sent to the real TypeScript worker in several batches gets the
 * contributions one batch would have given it.
 *
 * The core names every file of the scan in `scan_files`, so the worker checks
 * each config's program once, in the first batch that builds it, and a later
 * batch answers from the facts that check kept. A file that changed between
 * batches, or a request without `scan_files`, checks the program again. Three
 * configs over the same files make each request build more programs than the
 * worker keeps built, so no later batch reuses a checked program either.
 */
#[Group('typescript-scanner')]
final class TypescriptProgramCheckedOnceTest extends KnossosTestCase
{
    private const FILES = ['e2e/flow.ts', 'src/a.ts', 'src/b.ts', 'src/c.ts', 'src/d.ts'];

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = self::scratchPath('knossos-stale');
        $files = [
            // A deprecated target names no file: it is reported program-wide.
            'tsconfig.json' => json_encode(['compilerOptions' => ['strict' => true, 'target' => 'ES5'], 'include' => ['src']]),
            'tsconfig.test.json' => json_encode(['extends' => './tsconfig.json', 'compilerOptions' => ['noUnusedLocals' => true], 'include' => ['src']]),
            'e2e/tsconfig.json' => json_encode(['compilerOptions' => ['strict' => true], 'include' => ['.']]),
            'src/a.ts' => "import { b } from './b';\nexport function a(): number { return b(1); }\n",
            // A type reference directive is part of what the program resolved.
            'node_modules/@types/shim/index.d.ts' => "declare const shimValue: number;\n",
            'src/b.ts' => "/// <reference types=\"shim\" />\nexport function b(value: number): number { return value + shimValue; }\n",
            'src/c.ts' => "import { a } from './a';\nexport const c: string = a();\nexport class C { run(): number { return a(); } }\n",
            'src/d.ts' => "import { C } from './c';\nexport function d({ size }) { return new C().run() + size; }\nd({ size: 2 });\n",
            'e2e/flow.ts' => "import { d } from '../src/d';\nexport const flow = d({ size: 1 });\n",
        ];
        foreach ($files as $relative => $contents) {
            $path = $this->root . '/' . $relative;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0o755, true);
            }
            file_put_contents($path, $contents);
        }
    }

    protected function tearDown(): void
    {
        $this->removeTempTree($this->root);
        parent::tearDown();
    }

    public function testBatchesThatShareAScanAnswerAsOneBatchDoes(): void
    {
        $whole = $this->scanInBatches([self::FILES], self::FILES);
        $batched = $this->scanInBatches([['src/a.ts'], ['src/b.ts', 'e2e/flow.ts'], ['src/c.ts'], ['src/d.ts']], self::FILES);

        assertSame($whole, $batched);
        assertSame(true, str_contains($batched['src/c.ts'], 'TS2322'), 'A later batch keeps the error its program check found.');
        assertSame(true, str_contains($batched['src/a.ts'], 'applies to the whole program'), 'The carrier keeps the program-wide diagnostic.');
    }

    public function testBatchesWithoutScanFilesAnswerAsOneBatchDoes(): void
    {
        $whole = $this->scanInBatches([self::FILES], self::FILES);
        $batched = $this->scanInBatches([['src/a.ts'], ['src/b.ts', 'e2e/flow.ts'], ['src/c.ts'], ['src/d.ts']], null);

        assertSame($whole, $batched);
    }

    /**
     * The program a later batch builds is not the one the first batch
     * checked, so what that check kept no longer describes it.
     */
    public function testAFileChangedBetweenBatchesIsCheckedAgain(): void
    {
        $changed = "export function changed(): number { return 1; }\n";
        $client = $this->typescriptWorkerClient();
        try {
            $this->scanOnce($client, ['src/a.ts'], self::FILES);
            file_put_contents($this->root . '/src/c.ts', $changed);
            $later = $this->scanOnce($client, ['src/c.ts', 'src/d.ts'], self::FILES);
        } finally {
            $client->shutdown();
        }
        $fresh = $this->scanInBatches([['src/c.ts', 'src/d.ts']], null);

        assertSame($fresh, $later);
        assertSame(true, str_contains($later['src/c.ts'], '"changed"'));
        assertSame(false, str_contains($later['src/c.ts'], 'TS2322'));
    }

    /**
     * Each batch's contributions by path, from one worker that answers them
     * all in turn.
     *
     * @param list<list<string>> $batches
     * @param list<string>|null $scanFiles null sends no `scan_files`
     * @return array<string, string> path to its contribution's JSON
     */
    private function scanInBatches(array $batches, ?array $scanFiles): array
    {
        $client = $this->typescriptWorkerClient();
        $byPath = [];
        try {
            foreach ($batches as $files) {
                $byPath += $this->scanOnce($client, $files, $scanFiles);
            }
        } finally {
            $client->shutdown();
        }
        ksort($byPath);

        return $byPath;
    }

    /**
     * @param list<string> $files
     * @param list<string>|null $scanFiles
     * @return array<string, string>
     */
    private function scanOnce(ProcessScannerClient $client, array $files, ?array $scanFiles): array
    {
        $params = [
            'limits' => ScanLimits::DEFAULT,
            'root' => $this->root,
            'files' => $files,
            'config_files' => ['e2e/tsconfig.json', 'tsconfig.json', 'tsconfig.test.json'],
            'source_files' => self::FILES,
        ];
        if ($scanFiles !== null) {
            $params['scan_files'] = $scanFiles;
        }
        $byPath = [];
        foreach ($client->scan($params) as $contribution) {
            $byPath[substr($contribution->ownerKey, (int) strrpos($contribution->ownerKey, ':file:') + 6)] = (string) json_encode($contribution);
        }
        ksort($byPath);

        return $byPath;
    }
}
