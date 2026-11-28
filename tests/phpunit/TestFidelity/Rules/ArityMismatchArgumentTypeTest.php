<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\TestFidelity\Rules;

use Knossos\TestFidelity\Facts\CallMatcher;
use Knossos\TestFidelity\FindingCategory;
use Knossos\TestFidelity\FindingConfidence;
use Knossos\TestFidelity\Rules\ArityMismatchRule;
use Knossos\TestFidelity\TestFinding;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertCount;
use function PHPUnit\Framework\assertNotNull;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * GS-15 (7): a TypeScript matcher's literal that the member's declared
 * parameter type refuses, as the worker's checker reads it, is
 * `ARITY_MISMATCH/argument_type`, definite.
 */
#[Group('test-fidelity')]
final class ArityMismatchArgumentTypeTest extends KnossosTestCase
{
    private const SIGNATURE = ['params' => [['name' => 'amount', 'type' => 'number'], ['name' => 'currency', 'type' => 'string']], 'returns' => 'boolean'];

    /** @var list<array{position: int, parameter: string, argument: string, declared: string}> */
    private const SWAPPED = [
        ['position' => 1, 'parameter' => 'amount', 'argument' => "'eur'", 'declared' => 'number'],
        ['position' => 2, 'parameter' => 'currency', 'argument' => '10', 'declared' => 'string'],
    ];

    /**
     * @param list<array<string, mixed>> $matchers
     * @param array<string, mixed> $signature
     * @return list<TestFinding>
     */
    private static function judge(array $matchers, array $signature = self::SIGNATURE, bool $overloaded = false): array
    {
        $graph = DriftFixtures::graph(
            [DriftFixtures::method('post', ['signature' => $signature] + ($overloaded ? ['overloaded' => true] : []))],
            [DriftFixtures::stub('post', null, [], $matchers)],
        );

        return [...(new ArityMismatchRule())->findings($graph)];
    }

    /**
     * @param list<mixed> $refused
     * @return array<string, mixed>
     */
    private static function matcher(array $refused = self::SWAPPED, int $count = 2): array
    {
        return ['api' => 'toHaveBeenCalledWith', 'line' => 8, 'count' => $count, 'spread' => false, 'refused_arguments' => $refused];
    }

    public function testSwappedLiteralsAreADefiniteArgumentType(): void
    {
        $findings = self::judge([self::matcher()]);

        assertCount(1, $findings);
        assertSame(FindingCategory::ArityMismatch, $findings[0]->category);
        assertSame(FindingConfidence::Definite, $findings[0]->confidence);
        assertSame('argument_type', $findings[0]->subRule);
        assertSame("post takes amount: number, currency: string; the matcher lists 'eur', 10 there (toHaveBeenCalledWith)", $findings[0]->message);
        assertSame(7, $findings[0]->evidence->startLine);
        assertSame(['member' => 'post', 'matcher' => 'toHaveBeenCalledWith', 'positions' => [1, 2]], $findings[0]->attributes);
    }

    public function testACountTheMemberCannotMeetIsReportedFirst(): void
    {
        $findings = self::judge([self::matcher(count: 3)]);

        assertSame(['call_arity'], array_map(static fn(TestFinding $finding): string => $finding->subRule, $findings));
    }

    public function testNegatedSpreadOverloadedAndUnsignedMatchersAreSilent(): void
    {
        assertSame([], self::judge([['negated' => true] + self::matcher()]));
        assertSame([], self::judge([['spread' => true] + self::matcher()]));
        assertSame([], self::judge([self::matcher()], overloaded: true));
        assertSame([], self::judge([self::matcher()], ['params' => [['name' => 'amount', 'type' => 'number'], ['name' => 'currency', 'type' => 'string']], 'truncated' => true]));
        assertSame([], self::judge([self::matcher([])]));
    }

    public function testAPositionPastTheSignatureIsSilent(): void
    {
        assertSame([], self::judge([self::matcher([['position' => 3, 'parameter' => 'extra', 'argument' => '1', 'declared' => 'string']])]));
    }

    public function testAMalformedRefusalCostsTheRefusalsNotTheMatcher(): void
    {
        $bad = [['position' => 0, 'parameter' => 'amount', 'argument' => "'eur'", 'declared' => 'number']];
        $matcher = CallMatcher::fromArray(self::matcher($bad));

        assertNotNull($matcher);
        assertSame([], $matcher->refusedArguments);
        assertSame(2, $matcher->count);
        assertSame([], CallMatcher::fromArray(self::matcher([['position' => 1]]))?->refusedArguments);
        assertSame([], CallMatcher::fromArray(self::matcher(['x']))?->refusedArguments);
        assertSame([], CallMatcher::fromArray(['refused_arguments' => 'x'] + self::matcher())?->refusedArguments);
        assertSame([], CallMatcher::fromArray(['refused_arguments' => ['amount' => self::SWAPPED[0], 'currency' => self::SWAPPED[1]]] + self::matcher())?->refusedArguments, 'a keyed list is no list');
        assertSame(self::SWAPPED, CallMatcher::fromArray(self::matcher())?->refusedArguments, 'the control');
    }

    public function testAnotherLanguageIsNeverJudged(): void
    {
        // Only the TypeScript worker's checker states refusals; a PHP double that carried one is not read.
        $signature = ['params' => [['name' => 'amount', 'type' => 'int'], ['name' => 'currency', 'type' => 'string']], 'returns' => 'bool'];
        $stub = ['name' => 'post', 'line' => 7, 'api' => 'method', 'returns' => [], 'called_with' => [['api' => 'with'] + self::matcher()]];

        assertSame([], [...(new ArityMismatchRule())->findings(DriftFixtures::phpGraph([['post', ['signature' => $signature]]], [$stub]))]);
    }
}
