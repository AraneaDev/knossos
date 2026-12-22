<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Result;

use Knossos\Cancellation\Deadline;
use Knossos\Cancellation\WorkBudget;
use Knossos\Result\Answer;
use Knossos\Result\BudgetedResult;
use Knossos\Result\PageScope;
use Knossos\Result\ResultFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('result-envelope')]
final class ResultFactoryTest extends TestCase
{
    public function testAnalysisKeepsRankingsPrivateAndMeasuresThePublishedPage(): void
    {
        $action = PageScope::action('p', 'rows', 'cursor');
        $result = ResultFactory::analysis(
            'p',
            's',
            'Matches',
            ['rows' => ['a/b']],
            answer: Answer::partial('time_limit'),
            nextSteps: [$action],
            presentation: ['rows' => ['found' => 2, 'shown' => 1, 'more' => true]],
            ranked: ['rows' => ['a/b', 'private']],
            historyGeneration: 'private',
        );
        self::assertSame(['a/b', 'private'], $result->ranked['rows']);
        self::assertSame('private', $result->historyGeneration);
        $clock = WorkBudget::start(5, static fn(): int => 5_000_000, 0);
        self::assertTrue($clock->spent());
        $wire = BudgetedResult::fit($result, 2000, 'minimal', $clock)->jsonSerialize();
        self::assertSame(['state' => 'partial', 'reasons' => ['time_limit']], $wire['answer']);
        self::assertSame([['kind' => 'query', 'tool' => 'continue_result', 'section' => 'rows', 'args' => ['project_id' => 'p', 'cursor' => 'cursor']]], $wire['actions']);
        $bytes = json_encode($wire, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString('private', $bytes);
        self::assertSame(strlen($bytes), $wire['meta']['result_bytes']);
    }

    public function testPageReservationLeavesTheFormattingReserveIntact(): void
    {
        $now = 95_000_000;
        $clock = WorkBudget::start(100, static fn(): int => $now, 0);
        self::assertInstanceOf(Deadline::class, $clock);
        self::assertSame(5, $clock->remainingMs());
        $page = ResultFactory::analysis(
            'p',
            's',
            'Matches',
            ['rows' => [1]],
            Answer::complete(),
            presentation: ['rows' => ['found' => 2, 'shown' => 1, 'more' => true]],
            ranked: ['rows' => [1, 2]],
        );
        self::assertNull(BudgetedResult::reserve($page, $page, $page, static fn() => self::fail('Reservation started after the work deadline'), 2000, $clock));
    }

    public function testOperationReportsNoSearchVerdict(): void
    {
        $operation = ResultFactory::operation('p', 's', 'Preview', ['changed' => false], warnings: ['dry run'], truncated: true);
        self::assertSame([
            'project_id' => 'p', 'snapshot_id' => 's', 'summary' => 'Preview',
            'data' => ['changed' => false], 'evidence' => [], 'warnings' => ['dry run'], 'truncated' => true,
        ], $operation->jsonSerialize());
    }
}
