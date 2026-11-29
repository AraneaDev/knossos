<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\TestFidelity;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * A call matcher on an import of a `vi.mock`'d module is about the export
 * the factory replaces: `expect(copy).toHaveBeenCalledWith('x')` is held to
 * `copy(a, b, c)`, as a matcher on a `vi.spyOn` double is held to the member
 * it replaces. The finding stands at the double's line, the `vi.mock` call,
 * as a spy's does.
 */
#[Group('test-fidelity')]
#[Group('typescript-scanner')]
final class TypeScriptModuleMockArityTest extends KnossosTestCase
{
    public function testAMatcherOnAMockedImportIsHeldToTheExportSignature(): void
    {
        $root = self::scratchPath('knossos-stale-ts-module-mock-arity');
        foreach ([
            'src/clip.ts' => "export function copy(a: string, b: string, c: string) {}\n",
            'tests/clip.test.ts' => implode("\n", [
                "import { expect, it, vi } from 'vitest';",
                "import { copy } from '../src/clip';",
                "vi.mock('../src/clip', () => ({ copy: vi.fn() }));",
                "it('copies', () => {",
                "  expect(copy).toHaveBeenCalledWith('x');",
                '});',
                '',
            ]),
        ] as $path => $body) {
            is_dir(dirname($root . '/' . $path)) || mkdir(dirname($root . '/' . $path), 0o777, true);
            file_put_contents($root . '/' . $path, $body);
        }
        $pdo = $this->freshTestDatabase();
        $service = new ProjectScanService($pdo, self::repositoryRoot(), [$root]);
        $projectId = $service->scan($root)->projectId;

        assertSame(
            ['ARITY_MISMATCH/call_arity/definite@tests/clip.test.ts:3: copy needs 3 argument(s); the matcher expects 1'],
            self::arityFindings($pdo, $projectId),
        );
    }

    /** @return list<string> */
    private static function arityFindings(PDO $pdo, string $projectId): array
    {
        $items = ArchitectureQueryService::forDatabase($pdo)->services()->testFidelityQueries->auditTests($projectId, limit: 200)->data['items'];
        $found = [];
        foreach ($items as $item) {
            if ($item['category'] === 'ARITY_MISMATCH') {
                $found[] = sprintf('%s/%s/%s@%s:%d: %s', $item['category'], $item['sub_rule'], $item['confidence'], $item['file'], $item['line'], $item['message']);
            }
        }
        sort($found);

        return $found;
    }
}
