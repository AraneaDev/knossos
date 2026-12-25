<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Result;

use InvalidArgumentException;
use Knossos\Result\Answer;
use Knossos\Result\Presentation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('result-envelope')]
final class AnswerTest extends TestCase
{
    public static function verdicts(): iterable
    {
        yield 'complete empty' => [[['complete']], 'complete', []];
        yield 'all complete' => [[['complete'], ['complete']], 'complete', []];
        yield 'partial with reasons' => [
            [['partial', 'depth_horizon', 'deadline'], ['partial', 'deadline']],
            'partial', ['depth_horizon', 'deadline'],
        ];
        yield 'mixed' => [[['complete'], ['inconclusive', 'deadline']], 'partial', ['deadline']];
        yield 'explicitly blocked' => [[['inconclusive', 'missing_baseline']], 'inconclusive', ['missing_baseline']];
        yield 'optional unconfigured' => [[['complete'], ['notEvaluated', 'missing_baseline']], 'complete', []];
        yield 'no support' => [[['notEvaluated', 'missing_baseline']], 'inconclusive', ['no_evaluated_sections']];
        yield 'nothing requested' => [[], 'inconclusive', ['no_evaluated_sections']];
    }

    #[DataProvider('verdicts')]
    public function testAggregate(array $inputs, string $state, array $reasons): void
    {
        $sections = [];
        foreach ($inputs as $input) {
            $factory = array_shift($input);
            $sections[] = Answer::$factory(...$input);
        }

        $answer = Answer::aggregate($sections);
        assertSame(['state' => $state, 'reasons' => $reasons], $answer->jsonSerialize());
    }

    public function testOptionalReasonStaysLocal(): void
    {
        $optional = Answer::notEvaluated('missing_baseline');
        $aggregate = Answer::aggregate(['tests' => Answer::complete(), 'gate' => $optional]);

        assertSame([], $aggregate->reasons);
        assertSame(['state' => 'not_evaluated', 'reasons' => ['missing_baseline']], $optional->jsonSerialize());
    }

    public function testPresentationDoesNotAddSearchReasons(): void
    {
        assertSame(['found' => 26, 'shown' => 5, 'more' => true], Presentation::list(26, 5));
        assertSame(['found' => 0, 'shown' => 0, 'more' => false], Presentation::list(0, 0));
        assertSame(['found' => 5, 'shown' => 5, 'more' => false], Presentation::list(5, 5));
    }

    public static function impossibleCounts(): iterable
    {
        yield [-1, 0];
        yield [0, -1];
        yield [4, 5];
    }

    #[DataProvider('impossibleCounts')]
    public function testRejectsImpossibleCounts(int $found, int $shown): void
    {
        $this->expectException(InvalidArgumentException::class);
        Presentation::list($found, $shown);
    }

    public function testRejectsEmptyReason(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Answer::partial(' ');
    }
}
