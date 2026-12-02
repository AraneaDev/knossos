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
 * The search behind test_impact and file_context reads a plugin's harness
 * tests from the hooks entries it meets, never from the whole project: by
 * the entries' own classifications, the engine package's one node, and the
 * edges into it.
 */
final class PluginHarnessPlanTest extends KnossosTestCase
{
    #[Group('query')]
    public function testTheHarnessTestsAreSoughtFromTheEntriesTheWalkMeets(): void
    {
        $root = self::scratchPath('knossos-stale-plugin-harness-plan');
        $files = [
            'package.json' => "{\"name\":\"fixture\",\"type\":\"module\"}\n",
            'tsconfig.json' => "{\"compilerOptions\":{\"strict\":true,\"lib\":[\"ES2022\"]},\"include\":[\"**/*.ts\"]}\n",
            'hooks/hooks.json' => "{\"modules\":[\"./register.ts\"]}\n",
            'hooks/register.ts' => "import { helper } from './helper'\nexport function register(on: (hook: () => number) => void): void {\n  on(() => helper())\n}\n",
            'hooks/helper.ts' => "export function helper(): number { return 1 }\n",
            'hooks/register.test.ts' => "import { test } from 'claude-code/testing'\ntest('runs', async () => {})\n",
        ];
        foreach ($files as $path => $contents) {
            @mkdir(dirname($root . '/' . $path), 0o777, true);
            file_put_contents($root . '/' . $path, $contents);
        }
        try {
            $pdo = $this->freshTestDatabase();
            $projectId = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root)->projectId;
            $idOf = $pdo->prepare('SELECT id FROM nodes WHERE project_id = ? AND canonical_name = ?');
            $idOf->execute([$projectId, 'hooks/helper.ts#helper']);
            $helper = (string) $idOf->fetchColumn();

            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class]);
            RecordingStatement::drain();
            try {
                $tests = (new TestReachSearch($pdo))->search($projectId, [$helper], 6, ['calls'], 1, PHP_INT_MAX)['tests'];
            } finally {
                $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
            }
            self::assertCount(1, $tests, 'The harness test was not met, so this test checked nothing.');

            $harnessReads = 0;
            $scans = [];
            foreach (RecordingStatement::drain() as [$sql, $params]) {
                if (!str_contains($sql, 'claude') && !in_array('plugin.hooks_entry', $params ?? [], true) && !in_array('claude-code', $params ?? [], true)) {
                    continue;
                }
                ++$harnessReads;
                foreach (RecordingStatement::plan($pdo, $sql, $params) as $detail) {
                    $detail = (string) $detail;
                    // An edge read by an endpoint, a node or a classification by its id or name: anything else reads the project's.
                    if (preg_match('/^(SCAN|SEARCH \w+ USING (COVERING )?INDEX \w+ \(project_id=\?( AND (kind|role)=\?)?\)$)/', $detail) === 1) {
                        $scans[] = $detail . '  <=  ' . substr((string) preg_replace('/\s+/', ' ', $sql), 0, 120);
                    }
                }
            }
            self::assertGreaterThanOrEqual(3, $harnessReads, 'The harness reads were not recorded, so this test checked nothing.');
            self::assertSame([], $scans);
        } finally {
            $this->removeTempTree($root);
        }
    }
}
