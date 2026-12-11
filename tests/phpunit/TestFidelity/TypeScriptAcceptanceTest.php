<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\TestFidelity;

use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;

use function PHPUnit\Framework\assertCount;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * Acceptance against the tools test fidelity replaces: a real scan of the
 * Momus and Nemesis TypeScript fixtures stores what their own expectations
 * say, mapped onto Knossos's categories as `category/sub_rule/confidence@file:line`.
 *
 * Sources: Momus-MCP `test/golden/audit.test.ts` ("planted violations") over
 * `packages/parser-typescript/test/fixtures` (copied to `momus/`); Nemesis-MCP
 * `nemesis audit fixtures/ts --strictness=all` and `fixtures/dogfood-clean`
 * (copied to `nemesis/` and `nemesis/dogfood-clean/`).
 *
 * Disagreements, and where Knossos deliberately differs from a golden list:
 *
 * 1. `before-each`/`ledger.test.ts:39`: Momus reports TAUT-004 (mock_only) and
 *    TAUT-006 (unconfigured_spy) on one assertion. Knossos gives one finding
 *    per assertion, the narrower first, so only `unconfigured_spy`.
 * 2. `assignability.test.ts:30`: `mockImplementation(() => 'nope')` declares no
 *    return type, so the comparison rests on an inferred side and is a
 *    `warning`, as Momus's severity says; the drift at :9 and :37 pins a
 *    declared value and is `definite`.
 * 3. Momus's `*.fixture.ts` files are worker fixtures, not part of its golden;
 *    Knossos reads them as test code, so the Momus comparison is held to the
 *    `*.test.ts` files the golden list covers.
 * 4. `UserService.spec.ts:32` `expect(true).toBe(true)`: Momus reports TAUT-001
 *    and TAUT-003, Nemesis nothing (it has no tautology rules). It is a real
 *    tautology; Knossos gives one finding, `self_comparison`.
 * 5. `UserService.spec.ts:17`, `:23`: Nemesis reports return drift and a
 *    visibility breach, Momus nothing; Nemesis's outcome is expected. Nemesis
 *    gives one return-drift warning per missing field (two), Knossos one per
 *    pinned value.
 * 6. `packageMock.spec.ts:11`: both tools are silent on a spy of `node:fs`;
 *    Knossos is too, as code outside the project may reach a package's double.
 * 7. `dogfood-clean/tests/catalog.test.ts:1`: Momus's MOCK-001 (over-mocked)
 *    is no scan finding, and MOCKS_SUBJECT fires only on a mocked sole or
 *    named-for subject. MOCK-001 is the on-request OVER_MOCKING, which fires
 *    there too; `OnRequestAcceptanceTest` compares it and numbers its
 *    departures.
 * 8. `UserService.spec.ts:23`: Nemesis reports the spy on a `private` method
 *    as a definite visibility breach, and the spec maps VISIBILITY_BREACH to
 *    definite. TypeScript's `private` and `protected` hold at compile time
 *    only, so `vi.spyOn(s as any, 'secret')` does replace the method; Knossos
 *    reports a `warning` that the double bypasses the public interface. An
 *    ECMAScript `#name` member, which no double can reach, stays `definite`.
 *    A deviation from the spec's confidence mapping, decided in review.
 * 9. Nemesis over `momus/` (frozen in phase 6, not part of either golden
 *    above): it agrees on the ghost at `ledger.test.ts:16`; it gives two
 *    definite return drifts at `assignability.test.ts:36`, the spy of the
 *    `mockReturnValueOnce('nope')` that Knossos holds at `:37`, and resolves
 *    neither stub at `:9` nor `:30`, where Momus's outcome stands; its arity
 *    findings in `signature.fixture.ts` fall outside the golden (item 3).
 *
 * The frozen Momus and Nemesis output these lists come from is in
 * `tests/Fixtures/test-fidelity/goldens/{momus,nemesis}/typescript.json`.
 */
#[Group('test-fidelity')]
#[Group('typescript-scanner')]
final class TypeScriptAcceptanceTest extends KnossosTestCase
{
    use FrozenGoldens;
    private const FIXTURES = '/tests/Fixtures/test-fidelity/typescript';

    private const NEMESIS = ['nemesis/src' => 'src', 'nemesis/tests' => 'tests'];

    /**
     * What the frozen Momus run over each fixture reports (`goldens/momus/typescript.json`),
     * as `RULE/severity@file:line`: the runs this docblock describes.
     */
    private const MOMUS_GOLDEN = [
        'momus' => [
            'DRIFT-001/error@tests/ledger.test.ts:16',
            'DRIFT-003/warning@tests/assignability.test.ts:30',
            'DRIFT-003/warning@tests/assignability.test.ts:37',
            'DRIFT-003/warning@tests/assignability.test.ts:9',
            'TAUT-002/error@tests/before-each.test.ts:18',
            'TAUT-002/error@tests/before-each.test.ts:22',
            'TAUT-002/error@tests/before-each.test.ts:39',
            'TAUT-002/error@tests/before-each.test.ts:49',
            'TAUT-002/error@tests/ledger.test.ts:11',
            'TAUT-004/warning@tests/ledger.test.ts:39',
            'TAUT-006/warning@tests/ledger.test.ts:39',
        ],
        'nemesis' => [
            'DRIFT-001/error@tests/UserService.spec.ts:7',
            'TAUT-001/error@tests/UserService.spec.ts:32',
            'TAUT-003/error@tests/UserService.spec.ts:32',
        ],
        'nemesis/dogfood-clean' => [
            'MOCK-001/warning@tests/catalog.test.ts:1',
        ],
    ];

    /** The same for the frozen Nemesis run (`goldens/nemesis/typescript.json`), as `TYPE/confidence@file:line`. */
    private const NEMESIS_GOLDEN = [
        'momus' => [
            'ARITY_MISMATCH/definite@tests/signature.fixture.ts:6',
            'ARITY_MISMATCH/definite@tests/signature.fixture.ts:9',
            'GHOST_METHOD/definite@tests/ledger.test.ts:16',
            'RETURN_DRIFT/definite@tests/assignability.test.ts:36',
            'RETURN_DRIFT/definite@tests/assignability.test.ts:36',
        ],
        'nemesis' => [
            'ARITY_MISMATCH/definite@tests/UserService.spec.ts:29',
            'GHOST_METHOD/definite@tests/UserService.spec.ts:7',
            'RETURN_DRIFT/warning@tests/UserService.spec.ts:17',
            'RETURN_DRIFT/warning@tests/UserService.spec.ts:17',
            'VISIBILITY_BREACH/definite@tests/UserService.spec.ts:23',
        ],
        'nemesis/dogfood-clean' => [],
    ];

    /**
     * A project made of copies of fixture directories (fixture path => path in
     * the project), scanned once.
     *
     * @param array<string, string> $trees
     * @return array{0: PDO, 1: ProjectScanService, 2: string}
     */
    private function scanned(array $trees): array
    {
        $root = self::scratchPath('ts-acceptance');
        foreach ($trees as $from => $to) {
            $this->copyTree(self::repositoryRoot() . self::FIXTURES . '/' . $from, rtrim($root . '/' . $to, '/'));
        }
        $pdo = $this->freshTestDatabase();
        $service = new ProjectScanService($pdo, self::repositoryRoot(), [$root]);
        $service->scan($root);

        return [$pdo, $service, $root];
    }

    /**
     * Every finding of the active scan as `category/sub_rule/confidence@file:line`, sorted.
     *
     * @return list<string>
     */
    private static function findings(PDO $pdo): array
    {
        $rows = $pdo->query(
            'SELECT f.category, f.sub_rule, f.confidence, fl.relative_path, f.start_line FROM test_findings f '
            . 'JOIN projects p ON p.id = f.project_id AND f.last_scan_id = p.active_scan_id JOIN files fl ON fl.id = f.file_id',
        )->fetchAll(PDO::FETCH_NUM);

        return self::sorted(array_map(static fn(array $row): string => vsprintf('%s/%s/%s@%s:%d', $row), $rows));
    }

    /**
     * @param list<string> $list
     * @return list<string>
     */
    private static function sorted(array $list): array
    {
        sort($list);

        return $list;
    }

    public function testMomusPlantedViolations(): void
    {
        [$pdo] = $this->scanned(['momus' => '']);
        $golden = array_values(array_filter(self::findings($pdo), static fn(string $finding): bool => str_contains($finding, '.test.ts:')));

        assertSame(self::sorted([
            'GHOST_MEMBER/missing_member/definite@tests/ledger.test.ts:16',
            'RETURN_DRIFT/return_type/definite@tests/assignability.test.ts:9',
            'RETURN_DRIFT/return_type/warning@tests/assignability.test.ts:30',
            'RETURN_DRIFT/return_type/definite@tests/assignability.test.ts:37',
            'TAUTOLOGY/mock_echo/definite@tests/ledger.test.ts:11',
            'TAUTOLOGY/mock_echo/definite@tests/before-each.test.ts:18',
            'TAUTOLOGY/mock_echo/definite@tests/before-each.test.ts:22',
            'TAUTOLOGY/mock_echo/definite@tests/before-each.test.ts:39',
            'TAUTOLOGY/mock_echo/definite@tests/before-each.test.ts:49',
            'TAUTOLOGY/unconfigured_spy/warning@tests/ledger.test.ts:39',
        ]), $golden);
    }

    public function testMomusHealthyTwinIsSilent(): void
    {
        [$pdo] = $this->scanned(['momus' => '']);
        $healthy = array_filter(self::findings($pdo), static function (string $finding): bool {
            $line = (int) substr($finding, (int) strrpos($finding, ':') + 1);

            return str_contains($finding, '@tests/before-each.test.ts:') && $line >= 23 && $line <= 27;
        });

        assertSame([], array_values($healthy));
    }

    public function testNemesisTsFixtures(): void
    {
        [$pdo] = $this->scanned(self::NEMESIS);

        assertSame(self::sorted([
            'GHOST_MEMBER/missing_member/definite@tests/UserService.spec.ts:7',
            'RETURN_DRIFT/return_type/warning@tests/UserService.spec.ts:17',
            'VISIBILITY_BREACH/visibility/warning@tests/UserService.spec.ts:23',
            'ARITY_MISMATCH/call_arity/definite@tests/UserService.spec.ts:29',
            'TAUTOLOGY/self_comparison/definite@tests/UserService.spec.ts:32',
        ]), self::findings($pdo));
    }

    public function testDogfoodCleanIsSilent(): void
    {
        [$pdo] = $this->scanned(['nemesis/dogfood-clean' => '']);

        assertSame([], self::findings($pdo));
    }

    /**
     * A NodeNext project writes `.js`, `.jsx` and `.mjs` for the sources it
     * compiles (`.ts`, `.tsx`, `.mts`), in mocks as in imports. The healthy
     * mocks are silent; a factory key the module lacks and a module no source
     * names are the ghosts.
     */
    public function testNodeNextMocksResolveTheirJsSpecifierToTheTypeScriptSource(): void
    {
        [$pdo] = $this->scanned(['nodenext' => '']);

        assertSame(self::sorted([
            'GHOST_MEMBER/missing_module/definite@tests/gone.test.ts:3',
            'GHOST_MEMBER/missing_export/definite@tests/stale.test.ts:3',
        ]), self::findings($pdo));
    }

    /**
     * A module mock names its module as an import does, through the program's
     * `paths` (`@/*` to `./src/*`), and the specs a project's `tsconfig.json`
     * excludes still resolve through the `tsconfig.vitest.json` that covers
     * them. The healthy aliased and relative mocks are silent; a module no
     * source holds and a factory key the module lost are the ghosts.
     */
    public function testAnAliasedModuleMockResolvesThroughThePathsOfItsProgram(): void
    {
        [$pdo] = $this->scanned(['aliased-mocks' => '']);

        assertSame(self::sorted([
            'GHOST_MEMBER/missing_export/definite@frontend/src/composables/__tests__/usePaging.spec.ts:3',
            'GHOST_MEMBER/missing_module/definite@frontend/src/views/__tests__/MonitorView.spec.ts:3',
        ]), self::findings($pdo));
    }

    /**
     * A test that calls the code under test and then asserts on a double that
     * code called is an interaction test, not a tautology, also when the
     * function comes from `await import()` in setup and reaches the test
     * through a variable typed by the module (`ReporterModule['useReporter']`),
     * and when the test calls what that function hands back (`report()`).
     * Only the test that calls nothing but its double is mock-only.
     */
    public function testAnAssertionOnADoubleTheCodeUnderTestCalledIsNoTautology(): void
    {
        [$pdo] = $this->scanned(['probes/interaction' => '']);

        assertSame(['TAUTOLOGY/mock_only/warning@src/composables/__tests__/useReporter.spec.ts:33'], self::findings($pdo));
    }

    /**
     * The subject of a spec is what it mounts and tests, not a collaborator it
     * replaces and then fetches with `await import()` to configure: that
     * import hands back the double, so `ExecPanel.spec.ts` mocking
     * `services/ws` is silent. A spec named for the module it mocks and
     * fetches (`ws.spec.ts`) still replaces its own subject.
     */
    public function testAModuleFetchedThroughImportOfItsMockIsNoSubject(): void
    {
        [$pdo] = $this->scanned(['probes/mounted-subject' => '']);

        assertSame(['MOCKS_SUBJECT/mock_of_self/warning@src/services/__tests__/ws.spec.ts:3'], self::findings($pdo));
    }

    /**
     * GS-15 (3): Nemesis's `experiments/typescript/module-mock`, copied as it
     * is, checks a module-mocked import only for existence, and the
     * side-by-side probe `ts-exist` an object-literal fake and a
     * `vi.mocked()` instance; no test runs production code. Each is TAUT-004
     * (`mock_only`, a warning), as PHP's `assertNotNull($double)` is. The
     * `vi.mocked()` line was reported before GS-15 (3), as a double the
     * worker names.
     */
    public function testAnExistenceCheckOnADoubleAloneIsMockOnly(): void
    {
        [$pdo] = $this->scanned(['nemesis-experiments/module-mock' => 'module-mock', 'probes/ts-exist' => 'ts-exist']);

        assertSame(self::sorted([
            // The experiment's own planted drift: the factory keeps `sendSms`, which the module no longer exports.
            'GHOST_MEMBER/missing_export/definite@module-mock/tests/notifications.test.ts:8',
            'TAUTOLOGY/mock_only/warning@module-mock/tests/notifications.test.ts:12',
            'TAUTOLOGY/mock_only/warning@ts-exist/tests/notifications.test.ts:10',
            'TAUTOLOGY/mock_only/warning@ts-exist/tests/notifications.test.ts:16',
            'TAUTOLOGY/mock_only/warning@ts-exist/tests/notifications.test.ts:17',
        ]), self::findings($pdo));
    }

    /**
     * GS-15 (5), (6): Nemesis's `experiments/typescript/awaited`, copied as
     * it is. `mockResolvedValue` and `mockRejectedValue` hand back a promise
     * from `latest(): string` and `retry(): boolean`, which return none, and
     * `mockReturnThis()` hands back the feed from `next(): string`: each is
     * RETURN_DRIFT, definite, as Nemesis says. Nemesis's fourth, at `:9`, is
     * `Channel.Sms`, a case the enum lost; TypeScript refuses it (TS2339), and
     * the worker holds a value of an unresolved type to none.
     */
    public function testAPinThatSettlesUnlikeTheMemberIsReturnDrift(): void
    {
        [$pdo] = $this->scanned(['nemesis-experiments/awaited' => '']);

        assertSame(self::sorted([
            'RETURN_DRIFT/return_type/definite@tests/Feed.test.ts:7',
            'RETURN_DRIFT/return_type/definite@tests/Feed.test.ts:11',
            'RETURN_DRIFT/return_type/definite@tests/Feed.test.ts:13',
        ]), self::findings($pdo));
    }

    /**
     * GS-15 (8): Nemesis's `experiments/typescript/manual-mock`, copied as it
     * is. `src/__mocks__/registry.ts` stands in for `src/registry.ts`, and
     * still exports `resolve`, which the module renamed to `lookup`: a ghost
     * export, at the export's own line where Nemesis names line 1.
     */
    public function testAManualMockExportingANameTheModuleLacksIsAGhost(): void
    {
        [$pdo] = $this->scanned(['nemesis-experiments/manual-mock' => '']);

        assertSame(['GHOST_MEMBER/missing_export/definite@src/__mocks__/registry.ts:7'], self::findings($pdo));
    }

    /**
     * GS-15 (7): Nemesis's `experiments/typescript/arg-types`, copied as it
     * is. `toHaveBeenCalledWith('eur', 10)` lists as many arguments as
     * `post(amount: number, currency: string)` takes, the wrong way round:
     * ARITY_MISMATCH, definite, at the spy's line as Nemesis says. Nemesis
     * reports it once per argument; Knossos once per matcher.
     */
    public function testALiteralTheParameterTypeRefusesIsAnArgumentTypeMismatch(): void
    {
        [$pdo] = $this->scanned(['nemesis-experiments/arg-types' => '']);

        assertSame(['ARITY_MISMATCH/argument_type/definite@tests/Ledger.test.ts:6'], self::findings($pdo));
    }

    /**
     * GS-15 (9): Nemesis's `fixtures/dogfood-repo`, copied as it is.
     * `mockReturnValue('A-1' as any)` for `findBySku(): CatalogItem` hands a
     * string to callers that read an object; the cast hides it from the
     * checker, not from them. RETURN_DRIFT, definite, beside the ghost and
     * the call count the repo also plants, as Nemesis's three.
     */
    public function testAScalarCastAwayForAnObjectReturnIsReturnDrift(): void
    {
        [$pdo] = $this->scanned(['nemesis-experiments/dogfood-repo' => '']);

        assertSame(self::sorted([
            'ARITY_MISMATCH/call_arity/definite@test/catalog.test.ts:13',
            'GHOST_MEMBER/missing_member/definite@test/catalog.test.ts:7',
            'RETURN_DRIFT/return_type/definite@test/catalog.test.ts:20',
        ]), self::findings($pdo));
    }

    /** The manual mock's ghost follows the module: gone when it exports `resolve` again, and back when it stops, the mock unedited. */
    public function testAManualMockGhostFollowsTheModuleInBothDirections(): void
    {
        [$pdo, $service, $root] = $this->scanned(['nemesis-experiments/manual-mock' => '']);
        $module = $root . '/src/registry.ts';
        $original = (string) file_get_contents($module);

        file_put_contents($module, $original . "\nexport function resolve(key: string): string {\n  return key;\n}\n");
        $service->scan($root);
        assertSame([], self::findings($pdo));

        file_put_contents($module, $original);
        $service->scan($root);
        assertSame(['GHOST_MEMBER/missing_export/definite@src/__mocks__/registry.ts:7'], self::findings($pdo));
    }

    public function testFindingsAreDeterministic(): void
    {
        $ids = static fn(PDO $pdo): array => $pdo->query('SELECT id FROM test_findings ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        [$first, , $root] = $this->scanned(['momus' => '']);
        $second = $this->freshTestDatabase();
        (new ProjectScanService($second, self::repositoryRoot(), [$root]))->scan($root);

        assertCount(count(self::findings($first)), $ids($first));
        self::assertNotEmpty($ids($first), 'A determinism test over zero findings proves nothing.');
        assertSame($ids($first), $ids($second));
    }

    /**
     * Findings follow an edit to the target, in both directions, though the
     * test file is not edited. The worker's read set reaches the target, so
     * the test file is parsed again (directly, through a barrel, or through
     * a base class in another file alike); a test file the edit did not
     * reach is reused and keeps its findings. That a reused contribution is
     * judged against a changed one is pinned in ReusedContributionTest.
     */
    public function testFindingsFollowAnEditToTheTargetInBothDirections(): void
    {
        [$pdo, $service, $root] = $this->scanned(['momus' => '']);
        $before = self::findings($pdo);
        $production = $root . '/src/services/invoice.ts';
        $original = (string) file_get_contents($production);

        file_put_contents($production, str_replace('totalCents(): number', 'totalCents(): string', $original));
        $changed = $service->scan($root);
        $drift = array_values(array_filter(self::findings($pdo), static fn(string $finding): bool => str_starts_with($finding, 'RETURN_DRIFT/')));

        // The edited file and the test that reads it were parsed again; the rest were reused.
        assertSame([2, 10], [$changed->data['parsed_files'], $changed->data['unchanged_files']]);
        assertSame(['RETURN_DRIFT/return_type/definite@tests/assignability.test.ts:16'], $drift);
        assertSame(array_values(array_filter($before, static fn(string $finding): bool => !str_contains($finding, 'assignability'))), array_values(array_filter(self::findings($pdo), static fn(string $finding): bool => !str_contains($finding, 'assignability'))));

        file_put_contents($production, $original);
        $service->scan($root);

        assertSame($before, self::findings($pdo));
    }

    /** A member renamed in the target makes its double a ghost, and renaming it back leaves the arity finding the spec holds there. */
    public function testAGhostFollowsARenameOfTheTargetInBothDirections(): void
    {
        [$pdo, $service, $root] = $this->scanned(self::NEMESIS);
        $production = $root . '/src/UserService.ts';
        $original = (string) file_get_contents($production);
        $at29 = static fn(): array => array_values(array_filter(self::findings($pdo), static fn(string $finding): bool => str_ends_with($finding, ':29')));

        file_put_contents($production, str_replace('updateProfile(', 'patchProfile(', $original));
        $service->scan($root);
        assertSame(['GHOST_MEMBER/missing_member/definite@tests/UserService.spec.ts:29'], $at29());

        file_put_contents($production, $original);
        $service->scan($root);
        assertSame(['ARITY_MISMATCH/call_arity/definite@tests/UserService.spec.ts:29'], $at29());
    }

    /**
     * The frozen goldens still hold the tool runs this docblock describes;
     * `OnRequestAcceptanceTest` checks each against its fixture and commit.
     */
    public function testTheFrozenGoldensHoldWhatThisDocblockDescribes(): void
    {
        assertSame(self::MOMUS_GOLDEN, self::goldenFindings('momus', 'typescript'));
        assertSame(self::NEMESIS_GOLDEN, self::goldenFindings('nemesis', 'typescript'));
        assertSame([self::MOMUS_COMMIT, self::NEMESIS_COMMIT], [self::golden('momus', 'typescript')['commit'], self::golden('nemesis', 'typescript')['commit']]);
    }
}
