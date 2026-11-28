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
 * Common healthy TypeScript test idioms give no false finding, beside planted
 * twins that still report, through a real scan of `typescript/healthy-idioms`:
 *
 * - a stub's implementation pins a value only when every `return` of its own
 *   body hands back the same literal; a `return` inside a nested function is
 *   that function's (G1-09);
 * - `it.fails` passes only when an assertion fails, so none of its assertions
 *   is a tautology, though `it.concurrent`, `it.skipIf()` and both tests of one
 *   line are read as tests (G1-10); a vacuous negated matcher in an
 *   `it.fails` test is no tautology either;
 * - `expect(true).not.toBe(true)` cannot pass, and says so, though
 *   `expect(1).not.toBeGreaterThan(1)` cannot fail (G1-17);
 * - `expect(spy).not.toHaveBeenCalledWith()` for a member that needs an
 *   argument cannot fail: a vacuous assertion, not arity drift, though the
 *   same matcher without `.not` is drift; `.rejects` is read (G3-02);
 * - a method named by the string `'#x'` is public, though a `#hidden` member
 *   is no property a double can replace (G1-27);
 * - `tests/db.test.ts` is named for `src/db.ts` as much as for
 *   `src/legacy/db.ts`, so mocking the legacy one is mocking a dependency,
 *   though `tests/legacy/db.test.ts` is named for it (G1-19);
 * - a string enum's case and a string-literal union's member listed in a
 *   matcher are silent: the TypeScript worker sends no matcher literals,
 *   and its checker judges a pin's type (G3-19);
 * - a value resolved for `Promise<T>`, `T` a type parameter of the method,
 *   constrained or not, is held to no type, since the caller picks `T`
 *   (Momus `experiments/fixtures/ts/tests/ledger.test.ts:10`), though a
 *   string resolved for `Promise<number>` is drift;
 * - a resolved pin read back without `await` or `.resolves` compares a
 *   promise with the value, which fails every run, so it is no echo, though
 *   the awaited read and `.resolves` are;
 * - a module-mocked import or an object-literal fake checked only for
 *   existence, in a test that runs no production code, is `mock_only`
 *   (GS-15 (3)), though the same check in a test that runs production, a
 *   real object checked for existence and a call record on a module mock are
 *   silent;
 * - a promise pinned on a member that may return one (a promise, a union
 *   with one, a custom thenable, `any`, `unknown`, a type parameter) and the
 *   object itself pinned on a fluent member (returning `this` or its own
 *   class, or typed `any`) are silent, though a promise for `number` and the
 *   object for `string` are drift (GS-15 (5), (6));
 * - a manual mock whose exports the module all has, and one of a module that
 *   re-exports a package nothing resolves, are silent, though an export the
 *   module lacks is a ghost (GS-15 (8)); so are a CommonJS or `export =`
 *   mock, a mock of a CommonJS module, a `__` helper export, a type the mock
 *   declares and a file nested deeper under `__mocks__`;
 * - a spy pinned only with `mockReturnThis()` is pinned: its assertion is
 *   `mock_only` where it was `unconfigured_spy`, and one nothing reaches is
 *   `zero_reach`, each a warning;
 * - a call matcher listing literals of the parameter types, asymmetric
 *   matchers, a negated swap, `undefined` for an optional parameter, and
 *   literals for a rest parameter, a literal union, an overloaded member, a
 *   type parameter or `unknown` are silent, though the arguments swapped are
 *   `argument_type` drift (GS-15 (7)); so are `null` for a `string`
 *   parameter and a number for a standard-library alias that production
 *   hands on typed `any`, a `this` parameter, a branded string, `${number}`
 *   and, in the non-strict `loose/` project, `null` for a number;
 * - `null` or `undefined` cast away, an object literal cast to `any` that
 *   fits, a partial fake cast through `unknown` pinned for an object
 *   return and a string cast to `any` for a weak type (every property
 *   optional) are silent, though a string cast to `any` for an object return
 *   is drift (GS-15 (9)).
 */
#[Group('test-fidelity')]
#[Group('typescript-scanner')]
final class TypeScriptHealthyIdiomsTest extends KnossosTestCase
{
    public function testHealthyIdiomsGiveNoFalseFinding(): void
    {
        $root = self::scratchPath('ts-healthy-idioms');
        $this->copyTree(self::repositoryRoot() . '/tests/Fixtures/test-fidelity/typescript/healthy-idioms', $root);
        $pdo = $this->freshTestDatabase();
        (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);
        $rows = $pdo->query(
            'SELECT f.category, f.sub_rule, f.confidence, fl.relative_path, f.start_line, f.message FROM test_findings f '
            . 'JOIN projects p ON p.id = f.project_id AND f.last_scan_id = p.active_scan_id JOIN files fl ON fl.id = f.file_id',
        )->fetchAll(PDO::FETCH_NUM);
        $findings = array_map(static fn(array $row): string => vsprintf('%s/%s/%s@%s:%d %s', $row), $rows);

        assertSame(self::sorted([
            // Genuine (G1-10, G1-17): a constant under `.not` cannot pass; a concurrent test and both tests of line 14 are read.
            'TAUTOLOGY/constant/definite@tests/calc.test.ts:10 true is compared with true, both constants; the assertion cannot pass',
            'TAUTOLOGY/self_comparison/definite@tests/calc.test.ts:13 1 is compared with itself; the assertion cannot fail',
            'TAUTOLOGY/self_comparison/definite@tests/calc.test.ts:14 2 is compared with itself; the assertion cannot fail',
            'TAUTOLOGY/self_comparison/definite@tests/calc.test.ts:14 3 is compared with itself; the assertion cannot fail',
            // Genuine (G1-17): a strict ordering under `.not` of a constant with itself cannot fail.
            'TAUTOLOGY/constant/definite@tests/calc.test.ts:19 1 is compared with 1, both constants; the assertion cannot fail',
            // Genuine (G1-09): every return of the stub is 4.
            'TAUTOLOGY/mock_echo/definite@tests/echo.test.ts:20 the assertion compares the stubbed value 4 with itself; it cannot fail',
            // Genuine (GS-15 (3)): a module-mocked import and an object-literal fake checked only for existence, and no production runs.
            'TAUTOLOGY/mock_only/warning@tests/exist.test.ts:12 the test only checks that a double exists and runs no production code',
            'TAUTOLOGY/mock_only/warning@tests/exist.test.ts:18 the test only checks that a double exists and runs no production code',
            // Genuine (G1-19): the test's path names the legacy module it mocks.
            "MOCKS_SUBJECT/mock_of_self/warning@tests/legacy/db.test.ts:6 vi.mock ../../src/legacy/db replaces src/legacy/db.ts, which the test 'queries the legacy db' exercises",
            // Vacuous (G3-02), then the genuine drift of the same matcher without `.not`.
            'TAUTOLOGY/vacuous_negation/warning@tests/not.test.ts:9 rate needs 1 argument(s); the negated toHaveBeenCalledWith expects 0, so it cannot fail',
            'ARITY_MISMATCH/call_arity/definite@tests/not.test.ts:15 rate needs 1 argument(s); the matcher expects 0',
            // Genuine: a string resolved for Promise<number>, beside the silent Promise<T> pins of lines 11 and 12.
            'RETURN_DRIFT/return_type/definite@tests/rows.test.ts:19 count returns Promise<number>; the double pins a value it does not admit (mockResolvedValue)',
            // Genuine: the awaited read and `.resolves` echo the pin; the un-awaited read of line 8 is a promise, no echo.
            "TAUTOLOGY/mock_echo/definite@tests/svc.test.ts:15 the assertion compares the stubbed value 'x' with itself; it cannot fail",
            "TAUTOLOGY/mock_echo/definite@tests/svc.test.ts:22 the assertion compares the stubbed value 'x' with itself; it cannot fail",
            // Genuine (GS-15 (5), (6)): a promise for a number member, the object itself for a string member.
            'RETURN_DRIFT/return_type/definite@tests/shapes.test.ts:29 count returns number; the double hands back a promise, which it does not admit (mockResolvedValue)',
            'RETURN_DRIFT/return_type/definite@tests/shapes.test.ts:30 label returns string; the double hands back the object itself, which it does not admit (mockReturnThis)',
            // Genuine (GS-15 (8)): the manual mock exports a name the module lacks, beside the silent mailer and vendor mocks.
            'GHOST_MEMBER/missing_export/definite@src/__mocks__/notify.ts:5 manual-mock ../notify stubs remind, which notify.ts no longer has',
            // Pinned (GS-15 (6)): a spy configured only with mockReturnThis() is pinned, so no unconfigured_spy; the one nothing reaches is zero_reach.
            'TAUTOLOGY/mock_only/warning@tests/fluent.test.ts:8 every operand comes from a double and the test runs no production code',
            'TAUTOLOGY/zero_reach/warning@tests/fluent.test.ts:14 vi.spyOn Shapes.order is configured but never invoked or asserted',
            // Genuine (GS-15 (7)): the matcher's literals swapped, beside the silent literals, asymmetric matchers and open parameters of line 9's test.
            "ARITY_MISMATCH/argument_type/definite@tests/ledger.test.ts:32 post takes amount: number, currency: string; the matcher lists 'eur', 10 there (toHaveBeenCalledWith)",
            // Genuine (GS-15 (9)): a string cast away for an object return, beside the silent `null`, `undefined`, object, partial-fake and weak-type casts.
            'RETURN_DRIFT/return_type/definite@tests/catalog.test.ts:21 load returns Item; the double pins a value it does not admit (mockReturnValue)',
            // Genuine (G1-27): a real ECMAScript private member.
            'VISIBILITY_BREACH/visibility/definite@tests/odd.test.ts:14 #hidden is private; a double cannot replace it',
        ]), self::sorted($findings));
    }

    /**
     * A manual mock stands in for a module; it is no test, so OVER_MOCKING,
     * which reads a test file's doubles against its assertions, never judges
     * one, healthy or not.
     */
    public function testAManualMockIsNotOverMocked(): void
    {
        $root = self::scratchPath('ts-healthy-idioms-on-request');
        $this->copyTree(self::repositoryRoot() . '/tests/Fixtures/test-fidelity/typescript/healthy-idioms', $root);
        $pdo = $this->freshTestDatabase();
        $projectId = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root)->projectId;
        $items = ArchitectureQueryService::forDatabase($pdo)->services()->testFidelityQueries->auditTests($projectId, tier: 'on_request')->data['items'];
        $over = array_map(static fn(array $item): string => $item['file'], array_filter($items, static fn(array $item): bool => $item['category'] === 'OVER_MOCKING'));

        // The rule still reads the test files: `svc.test.ts` mocks its one dependency and asserts no production.
        assertSame(true, in_array('tests/svc.test.ts', $over, true));
        assertSame([], array_values(array_filter($over, static fn(string $file): bool => str_contains($file, '__mocks__/'))));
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
}
