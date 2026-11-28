<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\TestFidelity\Rules;

use Knossos\Scanner\Protocol\NodeFact;
use Knossos\TestFidelity\FindingConfidence;
use Knossos\TestFidelity\Rules\TautologyRule;
use Knossos\TestFidelity\TestFinding;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * GS-15 (3): a test whose only assertions check that a double exists, and
 * that runs no production code, is TAUT-004 (`mock_only`, a warning), as
 * PHP's `assertNotNull($double)` already is. Python's `assert x is not None`
 * compares the double with the literal `None`; TypeScript's module-mocked
 * import and object-literal fake reach the core as `fake` operands.
 */
#[Group('test-fidelity')]
final class TautologyExistenceTest extends KnossosTestCase
{
    private const PY_DOUBLE = 'tests/test_repo.py#double:11:11';

    public function testAPythonDoubleComparedNotIdenticalToNoneIsMockOnly(): void
    {
        $double = CaseFixtures::operand('mock-call', ['text' => 'client', 'double' => self::PY_DOUBLE]);
        $none = CaseFixtures::operand('literal', ['text' => 'None']);

        assertSame(['mock_only warning'], self::python([CaseFixtures::assertion('assert is not', [$double, $none], true)]));
        assertSame(['mock_only warning'], self::python([CaseFixtures::assertion('assert is not', [$none, $double], true)]));
        assertSame(['mock_only warning'], self::python([CaseFixtures::assertion('assertIsNot', [$double, $none], true)]));
        $finding = self::pythonFindings([CaseFixtures::assertion('assert is not', [$double, $none], true)])[0];
        assertSame('the test only checks that a double exists and runs no production code', $finding->message);
        assertSame(FindingConfidence::Warning, $finding->confidence);
    }

    public function testAPythonExistenceCheckTwinsAreSilent(): void
    {
        $double = CaseFixtures::operand('mock-call', ['text' => 'client', 'double' => self::PY_DOUBLE]);
        $none = CaseFixtures::operand('literal', ['text' => 'None']);
        $existence = CaseFixtures::assertion('assert is not', [$double, $none], true);

        // The test runs production code.
        assertSame([], self::python([$existence], 1));
        // A real object, not a double.
        assertSame([], self::python([CaseFixtures::assertion('assert is not', [CaseFixtures::operand('production', ['text' => 'repo']), $none], true)]));
        // `is None` of a double fails every run: not an existence check.
        assertSame([], self::python([CaseFixtures::assertion('assert is', [$double, $none])]));
        // Another literal than `None`, and a comparison under `!=`, a double may answer.
        assertSame([], self::python([CaseFixtures::assertion('assert is not', [$double, CaseFixtures::operand('literal', ['text' => '0'])], true)]));
        assertSame([], self::python([CaseFixtures::assertion('assert !=', [$double, $none], true)]));
        // Another assertion of the test checks something no double gives.
        assertSame([], self::python([$existence, CaseFixtures::assertion('assert ==', [CaseFixtures::operand('unknown'), CaseFixtures::operand('literal', ['text' => '3'])], line: 13)]));
        assertSame([], self::python([$existence, CaseFixtures::assertion('pytest.raises', [], line: 13)]));
    }

    public function testATypeScriptFakeCheckedOnlyForExistenceIsMockOnly(): void
    {
        $fake = CaseFixtures::operand('unknown', ['text' => 'sendEmail', 'fake' => true]);
        foreach ([['toBeDefined', false], ['toBeTruthy', false], ['toBeNull', true], ['toBeUndefined', true], ['toBeFalsy', true]] as [$api, $negated]) {
            assertSame([$api, ['mock_only']], [$api, self::subRules(self::judge(CaseFixtures::testCase([CaseFixtures::assertion($api, [$fake], $negated)])))]);
        }
        // Beside an existence check on a double the worker names.
        assertSame(['mock_only', 'mock_only'], self::subRules(self::judge(CaseFixtures::testCase([
            CaseFixtures::assertion('toBeNull', [$fake], true),
            CaseFixtures::assertion('toBeDefined', [CaseFixtures::operand('mock-call', ['double' => CaseFixtures::FILE . '#double:14:16'])], line: 13),
        ]))));
    }

    /** A double the worker names, checked only for existence, keeps the message every operand-from-a-double check gives. */
    public function testANamedDoubleCheckedForExistenceKeepsTheMockOnlyMessage(): void
    {
        $findings = self::judge(CaseFixtures::testCase([CaseFixtures::assertion('toBeDefined', [CaseFixtures::operand('mock-call', ['double' => CaseFixtures::FILE . '#double:14:16'])])]));

        assertSame(['every operand comes from a double and the test runs no production code'], array_map(static fn(TestFinding $finding): string => $finding->message, $findings));
    }

    public function testATypeScriptFakeTwinsAreSilent(): void
    {
        $fake = CaseFixtures::operand('unknown', ['text' => 'sendEmail', 'fake' => true]);
        $defined = CaseFixtures::assertion('toBeDefined', [$fake]);

        // The test runs production code.
        assertSame([], self::subRules(self::judge(CaseFixtures::testCase([$defined], 1))));
        // A call record is an interaction check, not an existence check.
        assertSame([], self::subRules(self::judge(CaseFixtures::testCase([CaseFixtures::assertion('toHaveBeenCalled', [$fake])]))));
        assertSame([], self::subRules(self::judge(CaseFixtures::testCase([CaseFixtures::assertion('toHaveBeenCalledWith', [$fake, CaseFixtures::operand('literal', ['text' => '1'])])]))));
        // `.not.toBeDefined()` and `toBeNull()` fail every run.
        assertSame([], self::subRules(self::judge(CaseFixtures::testCase([CaseFixtures::assertion('toBeDefined', [$fake], true)]))));
        assertSame([], self::subRules(self::judge(CaseFixtures::testCase([CaseFixtures::assertion('toBeNull', [$fake])]))));
        // A real object, and an operand that is no fake.
        assertSame([], self::subRules(self::judge(CaseFixtures::testCase([CaseFixtures::assertion('toBeDefined', [CaseFixtures::operand('production', ['text' => 'repo'])])]))));
        assertSame([], self::subRules(self::judge(CaseFixtures::testCase([CaseFixtures::assertion('toBeDefined', [CaseFixtures::operand('unknown', ['text' => 'repo'])])]))));
        // Another assertion of the test checks a value no double gives.
        assertSame([], self::subRules(self::judge(CaseFixtures::testCase([$defined, CaseFixtures::assertion('toBe', [CaseFixtures::operand('unknown'), CaseFixtures::operand('literal', ['text' => '1'])], line: 13)]))));
        // A test the runner expects to fail.
        $failing = DriftFixtures::node('test_case', CaseFixtures::FILE . '#test:10', 'fails', ['name' => 'fails', 'production_calls' => 0, 'subjects' => [], 'fails' => true, 'assertions' => [$defined]], 10);
        assertSame([], self::subRules(self::judge($failing)));
    }

    public function testAMalformedFakeFlagIsNoFake(): void
    {
        assertSame([], self::subRules(self::judge(CaseFixtures::testCase([CaseFixtures::assertion('toBeDefined', [CaseFixtures::operand('unknown', ['text' => 'x', 'fake' => 'yes'])])]))));
    }

    /**
     * @param list<array<string, mixed>> $assertions
     * @return list<TestFinding>
     */
    private static function pythonFindings(array $assertions, int $productionCalls = 0): array
    {
        $case = PythonFixtures::node('test_case', 'tests/test_repo.py#test:10', ['name' => 'test_it', 'production_calls' => $productionCalls, 'subjects' => [], 'assertions' => $assertions], 'tests/test_repo.py');
        $double = PythonFixtures::node('test_double', self::PY_DOUBLE, [
            'framework' => 'unittest.mock', 'pattern' => 'unittest.mock.create_autospec', 'target' => ['kind' => 'unknown'], 'automock' => true, 'invocations' => 1, 'members' => [],
        ], 'tests/test_repo.py');

        return [...(new TautologyRule())->findings(CaseFixtures::graph([$case, $double]))];
    }

    /**
     * @param list<array<string, mixed>> $assertions
     * @return list<string>
     */
    private static function python(array $assertions, int $productionCalls = 0): array
    {
        return array_map(static fn(TestFinding $finding): string => $finding->subRule . ' ' . $finding->confidence->value, self::pythonFindings($assertions, $productionCalls));
    }

    /** @return list<TestFinding> */
    private static function judge(NodeFact ...$nodes): array
    {
        return [...(new TautologyRule())->findings(CaseFixtures::graph(array_values($nodes)))];
    }

    /**
     * @param list<TestFinding> $findings
     * @return list<string>
     */
    private static function subRules(array $findings): array
    {
        return array_map(static fn(TestFinding $finding): string => $finding->subRule, $findings);
    }
}
