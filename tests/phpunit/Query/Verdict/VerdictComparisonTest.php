<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query\Verdict;

use Knossos\Query\Verdict\VerdictComparison;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** What a session's verdict calls worse, better or neither, from the findings at its start and now. */
final class VerdictComparisonTest extends TestCase
{
    private const NONE = ['dead' => [], 'cycles' => [], 'violations' => [], 'gods' => [], 'long' => [], 'dependents' => [], 'partial' => [], 'maybe' => [], 'settings' => ['gods' => 'x', 'violations' => 'x']];

    #[Group('query')]
    public function testNothingChangedSaysNothing(): void
    {
        $same = ['dead' => ['a' => self::at('a.ts', 1)], 'long' => ['f' => self::at('f.ts', 3, 200)], 'cycles' => [['a', 'b']]] + self::NONE;

        self::assertSame(['worse' => [], 'better' => [], 'reach' => []], self::compared($same, $same, ['a', 'b', 'f']));
    }

    #[Group('query')]
    public function testAFindingThatMovedDownItsFileIsNeitherWorseNorBetter(): void
    {
        $said = self::compared(['long' => ['f' => self::at('f.ts', 3, 200)]] + self::NONE, ['long' => ['f' => self::at('f.ts', 90, 204)]] + self::NONE, ['f']);

        self::assertSame([], [...$said['worse'], ...$said['better']]);
    }

    #[Group('query')]
    public function testARenamedFindingIsTheSameFinding(): void
    {
        $before = ['dead' => ['old/a.ts#helper' => self::at('old/a.ts', 1)], 'cycles' => [['old/a.ts', 'b.ts']]] + self::NONE;
        $now = ['dead' => ['new/a.ts#helper' => self::at('new/a.ts', 1)], 'cycles' => [['new/a.ts', 'b.ts']]] + self::NONE;

        self::assertSame(['worse' => [], 'better' => [], 'reach' => []], self::compared($before, $now, ['new/a.ts#helper', 'new/a.ts', 'b.ts']));
    }

    #[Group('query')]
    public function testANewFindingIsWorseAndOneThatWentIsBetter(): void
    {
        $before = ['dead' => ['gone' => self::at('g.ts', 1), 'used' => self::at('u.ts', 2)], 'cycles' => [['a', 'b']]] + self::NONE;
        $now = ['long' => ['f' => self::at('f.ts', 3, 160)], 'cycles' => [['c', 'd']], 'violations' => ['p|x|y' => self::at('x.ts', 7)]] + self::NONE;
        $said = self::compared($before, $now, ['used', 'f', 'a', 'b', 'c', 'd']);

        self::assertSame([['cycle', 'new', 'c'], ['boundary', 'new', 'p|x|y'], ['long', 'new', 'f']], self::brief($said['worse']));
        self::assertSame([['cycle', 'gone', 'a'], ['dead', 'gone', 'gone'], ['dead', 'gone', 'used']], self::brief($said['better']));
        // Whether the code went, or only what was wrong with it.
        self::assertSame([true, false], array_column(array_slice($said['better'], 1), 'removed'));
        self::assertSame(['c', 'd'], $said['worse'][0]['members']);
    }

    #[Group('query')]
    public function testAFunctionOrClassAlreadyOverItsLimitIsWorseOnceItGrewClearly(): void
    {
        $before = ['long' => ['f' => self::at('f.ts', 1, 200), 'g' => self::at('g.ts', 1, 200)], 'gods' => ['C' => self::at('c.ts', 1, 1000)]] + self::NONE;
        $now = ['long' => ['f' => self::at('f.ts', 1, 220), 'g' => self::at('g.ts', 1, 219)], 'gods' => ['C' => self::at('c.ts', 1, 1100)]] + self::NONE;
        $said = self::compared($before, $now, ['f', 'g', 'C']);

        self::assertSame([['god', 'grew', 'C'], ['long', 'grew', 'f']], self::brief($said['worse']));
        self::assertSame([200, 220], [$said['worse'][1]['from'], $said['worse'][1]['to']]);
        self::assertSame([['god', 'shrank', 'C'], ['long', 'shrank', 'f']], self::brief(self::compared($now, $before, ['f', 'g', 'C'])['better']));
    }

    #[Group('query')]
    public function testACycleThatGrewIsWorseAndOneThatShrankIsBetter(): void
    {
        $small = ['cycles' => [['a', 'b']]] + self::NONE;
        $large = ['cycles' => [['a', 'b', 'c']]] + self::NONE;

        self::assertSame([['cycle', 'grew', 'a']], self::brief(self::compared($small, $large, ['a', 'b', 'c'])['worse']));
        self::assertSame([['cycle', 'shrank', 'a']], self::brief(self::compared($large, $small, ['a', 'b', 'c'])['better']));
    }

    #[Group('query')]
    public function testDependentsThatGrewClearlyAreReachAndNotWorse(): void
    {
        $before = ['dependents' => ['few' => [2, 'few.ts', 1], 'many' => [40, 'many.ts', 1], 'some' => [9, 'some.ts', 1]]] + self::NONE;
        $now = ['dependents' => ['few' => [7, 'few.ts', 1], 'many' => [49, 'many.ts', 1], 'some' => [13, 'some.ts', 1], 'fresh' => [9, 'fresh.ts', 1]]] + self::NONE;
        $said = self::compared($before, $now, ['few', 'many', 'some', 'fresh']);

        // 40 to 49 is under a quarter, 9 to 13 under five, and `fresh` is new code.
        self::assertSame([['dependents', 'grew', 'few']], self::brief($said['reach']));
        self::assertSame([], $said['worse']);
    }

    #[Group('query')]
    public function testAFileAndItsExportAreOneLine(): void
    {
        $before = ['dependents' => ['u.ts' => [9, 'u.ts', 1], 'u.ts#useIt' => [9, 'u.ts', 4]]] + self::NONE;
        $now = ['dependents' => ['u.ts' => [15, 'u.ts', 1], 'u.ts#useIt' => [15, 'u.ts', 4]]] + self::NONE;

        self::assertSame([['dependents', 'grew', 'u.ts#useIt']], self::brief(self::compared($before, $now, ['u.ts', 'u.ts#useIt'])['reach']));
    }

    #[Group('query')]
    public function testAMarkedFindingIsNeitherWorseNorBetter(): void
    {
        $before = ['dead' => ['kept' => self::at('k.ts', 1)], 'cycles' => [['a', 'b']]] + self::NONE;
        $now = ['long' => ['f' => self::at('f.ts', 1, 300)], 'cycles' => [['c', 'd']]] + self::NONE;
        $said = VerdictComparison::of($before, $now, array_fill_keys(['kept', 'f', 'a', 'b', 'c', 'd'], true), ['kept' => true, 'f' => true, 'a' => true, 'b' => true, 'c' => true, 'd' => true]);

        self::assertSame(['worse' => [], 'better' => [], 'reach' => []], $said);
    }

    #[Group('query')]
    public function testAListEitherSideCutShortIsNotCompared(): void
    {
        $before = ['partial' => ['dead']] + self::NONE;
        $now = ['dead' => ['a' => self::at('a.ts', 1)], 'long' => ['f' => self::at('f.ts', 3, 160)]] + self::NONE;

        self::assertSame([['long', 'new', 'f']], self::brief(self::compared($before, $now, ['a', 'f'])['worse']));
    }

    #[Group('query')]
    public function testASecondViolationOfTheSameTargetIsNotTakenForTheFirstMoved(): void
    {
        $before = ['violations' => ['p|App\\A|Db\\Y' => self::at('a.php', 1)]] + self::NONE;
        $now = ['violations' => ['p|App\\A|Db\\Y' => self::at('a.php', 1), 'p|App\\B|Db\\Y' => self::at('b.php', 1)]] + self::NONE;

        self::assertSame([['boundary', 'new', 'p|App\\B|Db\\Y']], self::brief(self::compared($before, $now, [])['worse']));
        // One resolved and another made are two lines, not one that moved.
        $swapped = self::compared($before, ['violations' => ['p|App\\B|Db\\Y' => self::at('b.php', 1)]] + self::NONE, ['App\\A', 'App\\B', 'Db\\Y']);
        self::assertSame([1, 1], [count($swapped['worse']), count($swapped['better'])]);
    }

    /**
     * Whatever name or file changed, code that only got another name says nothing.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $now
     */
    #[Group('query')]
    #[TestWith(['long', ['src/a.ts#build' => ['src/a.ts', 9, 300]], ['src/a.ts#compose' => ['src/a.ts', 9, 310]]])]
    #[TestWith(['gods', ['App\\Store' => ['src/Store.php', 9, 1200]], ['App\\Repo' => ['src/Repo.php', 9, 1210]]])]
    #[TestWith(['long', ['pkg.old.build' => ['pkg/old.py', 9, 200]], ['pkg.new.build' => ['pkg/new.py', 9, 210]]])]
    #[TestWith(['dead', ['a.php#A::run' => ['a.php', 1, 0], 'a.php#B::run' => ['a.php', 9, 0]], ['b.php#A::run' => ['b.php', 1, 0], 'b.php#B::run' => ['b.php', 9, 0]]])]
    #[TestWith(['dead', ['src/old.ts' => ['src/old.ts', 1, 0]], ['src/new.ts' => ['src/new.ts', 1, 0]]])]
    #[TestWith(['violations', ['p|a.ts#x|b.ts#y' => ['a.ts', 1, 0]], ['p|a.ts#z|b.ts#y' => ['a.ts', 1, 0]]])]
    public function testRenamedCodeIsNeitherNewNorGone(string $list, array $before, array $now): void
    {
        self::assertSame(['worse' => [], 'better' => [], 'reach' => []], self::compared([$list => $before] + self::NONE, [$list => $now] + self::NONE, [...array_map(strval(...), array_keys($now)), 'a.ts#z', 'b.ts#y']));
    }

    #[Group('query')]
    public function testAnotherFunctionOfTheSameNameIsNotTheOneThatWent(): void
    {
        $said = self::compared(['long' => ['x/a.ts#main' => self::at('x/a.ts', 1, 160)]] + self::NONE, ['long' => ['y/b.ts#main' => self::at('y/b.ts', 1, 400)]] + self::NONE, ['y/b.ts#main']);

        self::assertSame([['long', 'new', 'y/b.ts#main']], self::brief($said['worse']));
        self::assertSame([['long', 'gone', 'x/a.ts#main']], self::brief($said['better']));
    }

    #[Group('query')]
    public function testARenamedMemberKeepsItsCycleAndAnotherCycleOfOneMemberIsNew(): void
    {
        $before = ['cycles' => [['src/a.ts', 'src/b.ts']]] + self::NONE;
        $now = ['cycles' => [['src/a.ts', 'src/renamed.ts']]] + self::NONE;

        self::assertSame(['worse' => [], 'better' => [], 'reach' => []], self::compared($before, $now, ['src/a.ts', 'src/renamed.ts']));
        // With the old member still there it is one cycle solved and another made.
        $said = self::compared($before, $now, ['src/a.ts', 'src/b.ts', 'src/renamed.ts']);
        self::assertSame([1, 1], [count($said['worse']), count($said['better'])]);
    }

    /** A name called elsewhere on a value of unknown type moves a candidate between sure and unsure: its use did not change. */
    #[Group('query')]
    public function testUnusedCodeTheGraphIsNoLongerSureOfIsNotUsedAgain(): void
    {
        $sure = ['dead' => ['Job::run' => self::at('j.php', 1)]] + self::NONE;
        $unsure = ['maybe' => ['Job::run']] + self::NONE;
        $nothing = ['worse' => [], 'better' => [], 'reach' => []];

        self::assertSame($nothing, self::compared($sure, $unsure, ['Job::run']));
        self::assertSame($nothing, self::compared($unsure, $sure, ['Job::run']));
        $tested = self::compared(self::NONE, ['dead' => ['Job::run' => ['j.php', 1, 0, true]]] + self::NONE, ['Job::run'])['worse'];
        self::assertTrue($tested[0]['tests'] ?? false);
    }

    #[Group('query')]
    public function testAListReadWithOtherSettingsIsNotCompared(): void
    {
        $before = ['gods' => ['C' => self::at('c.ts', 1, 1200)], 'long' => ['f' => self::at('f.ts', 1, 200)]] + self::NONE;
        $now = ['settings' => ['gods' => 'y', 'violations' => 'x']] + self::NONE;

        self::assertSame([['long', 'gone', 'f']], self::brief(self::compared($before, $now, ['C', 'f'])['better']));
        self::assertSame(['gods'], VerdictComparison::uncompared($before, $now));
    }

    #[Group('query')]
    public function testAMarkOnEitherEndCoversAViolationAndAMeantLengthOnlyTheLength(): void
    {
        $now = ['violations' => ['p|A|B' => self::at('a.php', 1)], 'dead' => ['f' => self::at('f.ts', 1)], 'long' => ['f' => self::at('f.ts', 1, 300)]] + self::NONE;
        $said = VerdictComparison::of(self::NONE, $now, ['A' => true, 'B' => true, 'f' => true], ['B' => true], ['f' => true]);

        self::assertSame([['dead', 'new', 'f']], self::brief($said['worse']));
    }

    /** @return array{0: string, 1: int, 2: int} */
    private static function at(string $path, int $line, int $lines = 0): array
    {
        return [$path, $line, $lines];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $now
     * @param list<string> $there
     * @return array{worse: list<array<string, mixed>>, better: list<array<string, mixed>>, reach: list<array<string, mixed>>}
     */
    private static function compared(array $before, array $now, array $there): array
    {
        return VerdictComparison::of($before, $now, array_fill_keys($there, true), []);
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function brief(array $lines): array
    {
        return array_map(static fn(array $line): array => [$line['type'], $line['change'], $line['name']], $lines);
    }
}
