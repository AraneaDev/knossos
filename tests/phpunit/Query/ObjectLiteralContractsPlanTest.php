<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\TestReachSearch;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\Group;

/**
 * The search behind test_impact and file_context reads an object literal's
 * declared contract from the literals it meets, never from the whole
 * project: the `implements` edges out of each literal, and each literal's
 * own node for an inline type.
 */
final class ObjectLiteralContractsPlanTest extends KnossosTestCase
{
    #[Group('query')]
    public function testTheContractsAreSoughtFromTheLiteralsTheWalkMeets(): void
    {
        $root = self::scratchPath('knossos-stale-literal-contracts-plan');
        $files = [
            'package.json' => "{\"name\":\"fixture\",\"type\":\"module\"}\n",
            'tsconfig.json' => "{\"compilerOptions\":{\"strict\":true,\"lib\":[\"ES2022\"]},\"include\":[\"src/**/*.ts\"]}\n",
            'src/helper.ts' => "export function helper(): number { return 1 }\n",
            'src/mode.ts' => "import { helper } from './helper'\n"
                . "export function mode(): { enter(): void } {\n  return { enter() { helper() } }\n}\n"
                . "export function wrap<T extends object>(target: T): T {\n  return new Proxy(target, { get(on, key) { helper(); return Reflect.get(on, key) } })\n}\n",
            'src/mode.spec.ts' => "import { test } from 'vitest'\nimport { mode, wrap } from './mode'\ntest('modes', () => { mode(); wrap({}) })\n",
        ];
        foreach ($files as $path => $contents) {
            @mkdir(dirname($root . '/' . $path), 0o777, true);
            file_put_contents($root . '/' . $path, $contents);
        }
        try {
            $pdo = $this->freshTestDatabase();
            $projectId = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root)->projectId;
            $idOf = $pdo->prepare('SELECT id FROM nodes WHERE project_id = ? AND canonical_name = ?');
            $idOf->execute([$projectId, 'src/helper.ts#helper']);
            $helper = (string) $idOf->fetchColumn();

            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class]);
            RecordingStatement::drain();
            try {
                $tests = (new TestReachSearch($pdo))->search($projectId, [$helper], 6, ['calls'], 1, PHP_INT_MAX)['tests'];
            } finally {
                $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
            }
            self::assertCount(1, $tests, 'The test was not met through the literals, so this test checked nothing.');

            $contractReads = [];
            $scans = [];
            foreach (RecordingStatement::drain() as [$sql, $params]) {
                if (!str_contains($sql, '$.declared_as')) {
                    continue;
                }
                $contractReads[str_contains($sql, 'FROM nodes o') ? 'node' : 'edge'] = true;
                foreach (RecordingStatement::plan($pdo, $sql, $params) as $detail) {
                    $detail = (string) $detail;
                    // A literal, its edges or its methods by id: anything else reads the project's.
                    if (preg_match('/^(SCAN|SEARCH \w+ USING (COVERING )?INDEX \w+ \(project_id=\?( AND kind=\?)?\)$)/', $detail) === 1) {
                        $scans[] = $detail . '  <=  ' . substr((string) preg_replace('/\s+/', ' ', $sql), 0, 120);
                    }
                }
            }
            self::assertSame(['edge' => true, 'node' => true], $contractReads, 'Both contract reads must be recorded, or this test checked nothing.');
            self::assertSame([], $scans);
        } finally {
            $this->removeTempTree($root);
        }
    }
}
