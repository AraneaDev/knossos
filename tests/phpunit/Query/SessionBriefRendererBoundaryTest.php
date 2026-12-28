<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\SessionBrief;
use Knossos\Query\SessionBriefRenderer;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClassConstant;

/**
 * The session brief's wording on its boundaries: each age unit where it
 * starts, one list item against several, the unscanned brief's two lines, and
 * a section that fills the budget to the byte.
 *
 * The renderer's tests checked what each state says. Mutation testing showed
 * the age could round across a unit boundary, the fresh verdict could lose its
 * full stop, the unscanned brief could grow an identity line, and the budget
 * could let one byte too many through, all with those tests green.
 */
final class SessionBriefRendererBoundaryTest extends KnossosTestCase
{
    private const POINTER = 'Ask Knossos first who calls an instance method whose name several classes define (list_usages) and what breaks when something changes (impact_analysis). Use native search alone for plain text, callers of a method declared static and names with one definition. Unsure which it is? Check the declaration, not the Class::method notation. Verify partial results in source. See the `knossos:graph` skill.';

    /** @return iterable<string, array{int|null, string}> */
    public static function ages(): iterable
    {
        yield 'no age' => [null, 'unknown'];
        yield 'under a minute' => [59, '1m'];
        yield 'two minutes' => [120, '2m'];
        yield 'just under an hour' => [3_599, '59m'];
        yield 'an hour' => [3_600, '1h'];
        yield 'two hours' => [7_200, '2h'];
        yield 'just under a day' => [86_399, '23h'];
        yield 'a day' => [86_400, '1d'];
        yield 'just under two days' => [172_799, '1d'];
        yield 'two days' => [172_800, '2d'];
    }

    #[DataProvider('ages')]
    #[Group('query')]
    public function testTheAgeIsOneCoarseToken(?int $seconds, string $shown): void
    {
        $first = strtok((new SessionBriefRenderer())->render(self::brief('fresh', ageSeconds: $seconds)), "\n");

        assertSame(sprintf('FRESH (scanned %s ago).', $shown), $first);
    }

    /** An unscanned path gets the verdict and the pointer, and nothing between them. */
    #[Group('query')]
    public function testAnUnscannedBriefIsTheVerdictAndThePointer(): void
    {
        $text = (new SessionBriefRenderer())->render(self::brief('unscanned', rules: ['core -x-> tests']));

        assertSame("NOT SCANNED. With permission, run scan_project path=/work/shop to map this repository.\n" . self::POINTER, $text);
    }

    /** An unscanned path with declared gates still puts the pointer straight after the verdict. */
    #[Group('query')]
    public function testAnUnscannedBriefWithGatesLeadsWithThePointer(): void
    {
        $brief = new SessionBrief(
            state: 'unscanned',
            projectId: null,
            projectName: null,
            path: '/work/shop',
            ageSeconds: null,
            changedFiles: 0,
            trackedFiles: 0,
            gates: ['declared' => [['name' => 'cs', 'command' => 'vendor/bin/php-cs-fixer fix']], 'found' => []],
        );
        $lines = explode("\n", (new SessionBriefRenderer())->render($brief));

        assertSame(self::POINTER, $lines[1], implode("\n", $lines));
        assertSame(true, str_contains(implode("\n", array_slice($lines, 2)), 'cs'), implode("\n", $lines));
    }

    /**
     * A scanned project's brief leads with the pointer, straight after the
     * verdict and identity, and ends with the standing note rule. Both sit
     * outside the section budget.
     */
    #[Group('query')]
    public function testAScannedBriefLeadsWithThePointerAndEndsWithTheNoteRule(): void
    {
        $rule = 'Record what a Knossos answer missed: when you find it by digging, write it with annotate_component before you answer, so a fresh session starts from your note. A standing instruction, not a side effect.';
        foreach (['fresh', 'stale'] as $state) {
            $text = (new SessionBriefRenderer())->render(self::brief($state, rules: ['core -x-> tests']));

            assertSame(self::POINTER, explode("\n", $text)[2], $text);
            assertSame(true, str_ends_with($text, "\n" . $rule), $text);
            // The rule and the pointer sit outside the budget, so they push out no section.
            assertSame(true, str_contains($text, "\nRules: core -x-> tests\n"), $text);
        }
    }

    /** One item sits on its label's line; several go one per indented line. */
    #[Group('query')]
    public function testASectionPutsOneItemInlineAndSeveralBelow(): void
    {
        $one = (new SessionBriefRenderer())->render(self::brief('stale', rules: ['core -x-> tests']));
        $two = (new SessionBriefRenderer())->render(self::brief('stale', rules: ['core -x-> tests', 'app --> only core']));

        assertSame(true, str_contains($one, "\nRules: core -x-> tests\n"));
        assertSame(true, str_contains($two, "\nRules:\n  core -x-> tests\n  app --> only core\n"));
    }

    /**
     * A section that brings the brief to exactly its budget is kept; one byte
     * more and it is dropped whole. Neither the pointer nor the note rule
     * counts against the budget.
     */
    #[Group('query')]
    public function testASectionThatFillsTheBudgetExactlyIsKept(): void
    {
        $budget = (new ReflectionClassConstant(SessionBriefRenderer::class, 'BUDGETS'))->getValue()['stale'];
        // The note rule's line sits outside the budget.
        $ruleLine = "\n" . (new ReflectionClassConstant(SessionBriefRenderer::class, 'NOTE_RULE'))->getValue();
        $pointerLine = "\n" . self::POINTER;
        $bare = (new SessionBriefRenderer())->render(self::brief('stale'));
        // Room left for "\nRules: <rule>" once the exempt lines are taken out.
        $room = $budget - (strlen($bare) - strlen($ruleLine) - strlen($pointerLine)) - strlen("\nRules: ");

        $exact = (new SessionBriefRenderer())->render(self::brief('stale', rules: [str_repeat('r', $room)]));
        $over = (new SessionBriefRenderer())->render(self::brief('stale', rules: [str_repeat('r', $room + 1)]));

        assertSame($budget + strlen($ruleLine) + strlen($pointerLine), strlen($exact));
        assertSame(true, str_contains($exact, 'Rules: '));
        assertSame($bare, $over, 'A section one byte over the budget is dropped whole.');
    }

    /** The gates block is exempt from the budget, so its bytes must not push Entry and Hubs out of a fresh brief. */
    #[Group('query')]
    public function testLongGateCommandsDoNotCrowdOutTheOtherSections(): void
    {
        $declared = [];
        foreach (range(1, 5) as $i) {
            $declared[] = ['name' => 'gate-' . $i, 'command' => str_repeat('x', 300)];
        }
        $brief = new SessionBrief(
            state: 'fresh',
            projectId: 'project_abc',
            projectName: 'Shop',
            path: '/work/shop',
            ageSeconds: 3_600,
            changedFiles: 0,
            trackedFiles: 10,
            entryPoints: ['src/Main.php'],
            hubs: ['App\\Core'],
            gates: ['declared' => $declared, 'found' => []],
        );

        $text = (new SessionBriefRenderer())->render($brief);

        assertSame(true, str_contains($text, 'Entry: src/Main.php'), $text);
        assertSame(true, str_contains($text, 'Hubs: App\\Core'), $text);
        assertSame(true, str_contains($text, str_repeat('x', 300)));
    }

    /** @param list<string> $rules */
    private static function brief(string $state, ?int $ageSeconds = 3_600, array $rules = []): SessionBrief
    {
        return new SessionBrief(
            state: $state,
            projectId: $state === 'unscanned' ? null : 'project_abc',
            projectName: $state === 'unscanned' ? null : 'Shop',
            path: '/work/shop',
            ageSeconds: $state === 'unscanned' ? null : $ageSeconds,
            changedFiles: 2,
            trackedFiles: 10,
            rules: $rules,
        );
    }
}
