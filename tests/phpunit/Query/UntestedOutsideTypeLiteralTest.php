<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\TestReachSearch;
use Knossos\Query\UnseenDispatch;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * An object literal handed to a type the project does not declare, a
 * library's (`ProxyHandler`) or an inline type literal, is called through
 * that type by code the graph does not hold: its methods the type declares
 * are reached where the literal is built. A literal at a position with no
 * declared type, a method the type does not declare and a literal built by
 * code no test reaches stay listed.
 */
final class UntestedOutsideTypeLiteralTest extends KnossosTestCase
{
    private const FILES = [
        'package.json' => "{\"name\":\"fixture\",\"type\":\"module\"}\n",
        'tsconfig.json' => "{\"compilerOptions\":{\"strict\":true,\"lib\":[\"ES2022\"]},\"include\":[\"src/**/*.ts\"]}\n",
        'src/helper.ts' => "export function helper(): number { return 1 }\nexport function other(): number { return 2 }\nexport function loose(): number { return 3 }\n",
        'src/mode.ts' => "import { helper, other, loose } from './helper'\n"
            . "export function mode(): { enter(): void; leave(): void } {\n  return { enter() { helper() }, leave() {}, stray() {} }\n}\n"
            . "export function wrap<T extends object>(target: T): T {\n  return new Proxy(target, { get(on, key) { return Reflect.get(on, key) } })\n}\n"
            . "export function orphan(): { enter(): void } {\n  return { enter() { other() } }\n}\n"
            . "export function untyped(o: any): void { void o }\n"
            . "export function plain() {\n  untyped({ run() { loose() } })\n  return { leave() {} }\n}\n",
        'src/mode.spec.ts' => "import { test } from 'vitest'\nimport { mode, wrap, plain } from './mode'\n"
            . "test('modes', () => { mode().enter(); wrap({}); plain() })\n",
    ];

    #[Group('query')]
    public function testALiteralOfATypeFromOutsideTheProjectIsReachedWhereItIsBuilt(): void
    {
        [$pdo, $projectId, $root] = $this->scan();
        try {
            $tested = ['src/mode.ts#mode.{object}@3:10::enter', 'src/mode.ts#mode.{object}@3:10::leave', 'src/helper.ts#helper', 'src/mode.ts#wrap.{object}@6:28::get'];
            $untested = ['src/mode.ts#mode.{object}@3:10::stray', 'src/mode.ts#orphan.{object}@9:10::enter', 'src/helper.ts#other', 'src/mode.ts#plain.{object}@13:11::run', 'src/helper.ts#loose', 'src/mode.ts#plain.{object}@14:10::leave'];
            $names = $this->untested($pdo, $projectId, [...$tested, ...$untested]);
            foreach ($tested as $name) {
                self::assertNotContains($name, $names);
            }
            foreach ($untested as $name) {
                self::assertContains($name, $names);
            }
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** The search behind test_impact reads the same stand-in backward, and its seeded read agrees with the whole one. */
    #[Group('query')]
    public function testTheSeededAndBackwardReadsAgree(): void
    {
        [$pdo, $projectId, $root] = $this->scan();
        try {
            self::assertNotSame([], self::testsReaching($pdo, $projectId, 'src/helper.ts#helper'));
            self::assertSame([], self::testsReaching($pdo, $projectId, 'src/helper.ts#other'));
            self::assertSame([], self::testsReaching($pdo, $projectId, 'src/helper.ts#loose'));

            $statement = $pdo->prepare("SELECT id FROM nodes WHERE project_id = ? AND kind = 'method'");
            $statement->execute([$projectId]);
            $whole = (new UnseenDispatch($pdo))->of($projectId);
            $seeded = (new UnseenDispatch($pdo))->ofMethods($projectId, array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)));
            self::assertCount(4, $whole);
            ksort($whole);
            ksort($seeded);
            self::assertSame($whole, $seeded);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * The test nodes the search behind test_impact finds from one component, over calls.
     *
     * @return list<string>
     */
    private static function testsReaching(PDO $pdo, string $projectId, string $component): array
    {
        $idOf = $pdo->prepare('SELECT id FROM nodes WHERE project_id = ? AND canonical_name = ?');
        $idOf->execute([$projectId, $component]);
        $id = $idOf->fetchColumn();
        self::assertIsString($id, $component);

        return array_map('strval', array_keys((new TestReachSearch($pdo))->search($projectId, [$id], 6, ['calls'], 1, PHP_INT_MAX)['tests']));
    }

    /**
     * The untested components' names, each checked first to be a node of the scan.
     *
     * @param list<string> $expected names asserted to exist
     * @return list<string>
     */
    private function untested(PDO $pdo, string $projectId, array $expected): array
    {
        $count = $pdo->prepare('SELECT COUNT(*) FROM nodes WHERE project_id = ? AND canonical_name = ?');
        foreach ($expected as $name) {
            $count->execute([$projectId, $name]);
            self::assertGreaterThan(0, (int) $count->fetchColumn(), $name);
        }
        $result = ArchitectureQueryService::forDatabase($pdo)->services()->untestedQueries->untested($projectId, granularity: 'components', limit: 100);

        return array_column($result->data['components'], 'canonical_name');
    }

    /** @return array{0: PDO, 1: string, 2: string} */
    private function scan(): array
    {
        $root = self::scratchPath('knossos-stale-outside-type-literal');
        foreach (self::FILES as $path => $contents) {
            @mkdir(dirname($root . '/' . $path), 0o777, true);
            file_put_contents($root . '/' . $path, $contents);
        }
        $pdo = $this->freshTestDatabase();

        return [$pdo, (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root)->projectId, $root];
    }
}
