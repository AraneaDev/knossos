<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\CallersByFile;
use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** impact_analysis grouped by file: whole names, tests counted, and an honest state. */
#[Group('query')]
final class CallersByFileTest extends TestCase
{
    public function testProductionCallersAreNamedPerFileAndTestsAreCounted(): void
    {
        $result = CallersByFile::present(
            self::envelope([
                self::row('far', 'App\\Reader::all', 2, 20),
                self::row('near', 'App\\Reader::one', 1, 10),
                self::row('other', 'App\\Helper::run', 2, 30),
                self::row('test', 'Tests\\ReaderTest::testOne', 1, 5),
            ], Answer::complete()),
            ['far' => 'src/Reader.php', 'near' => 'src/Reader.php', 'other' => 'src/Reader.php', 'test' => 'tests/ReaderTest.php'],
            ['test' => true],
        );

        self::assertSame([['path' => 'src/Reader.php', 'callers' => ['one:10' => '1 T::go', 'all:20' => '2 Reader::one', 'Helper::run:30' => '2 Reader::one']]], $result->data['callers']);
        self::assertSame(['found' => 1, 'files' => 1, 'nearest_files' => ['tests/ReaderTest.php']], $result->data['test_callers']);
        self::assertArrayNotHasKey('dependants', $result->data);
        self::assertSame('Found 4 potential static dependants within depth 4: 3 in 1 file, and 1 in tests.', $result->summary);
    }

    public function testTheDepthAskedForIsCompleteAndSaysThatMoreExistsBeyondIt(): void
    {
        $result = CallersByFile::present(self::envelope([self::row('a', 'App\\A::go', 1, 3)], Answer::partial('depth_horizon')), ['a' => 'src/A.php'], []);

        self::assertSame('complete', $result->answer?->state);
        self::assertTrue($result->data['more_beyond_max_depth']);
        self::assertStringEndsWith('More exist beyond this depth.', $result->summary);
    }

    public function testAWalkCutShortStaysPartial(): void
    {
        $result = CallersByFile::present(self::envelope([self::row('a', 'App\\A::go', 1, 3)], Answer::partial('depth_horizon', 'time_limit')), ['a' => 'src/A.php'], []);

        self::assertSame('partial', $result->answer?->state);
        self::assertSame(['time_limit'], $result->answer->reasons);
        self::assertStringStartsWith('Found at least 1 ', $result->summary);
    }

    public function testAnUncertainEdgeAndASecondClassOfOneNameKeepTheirOwnLabel(): void
    {
        $result = CallersByFile::present(
            self::envelope([
                ['path_confidence' => 'probable'] + self::row('a', 'App\\One\\B::go', 1, 3),
                ['path_confidence' => 'probable'] + self::row('b', 'App\\Two\\B::go', 1, 3),
                ['via_member' => 'App\\T::make'] + self::row('c', 'App\\C', 1, 9, 'extends'),
            ], Answer::complete()),
            ['a' => 'src/x.php', 'b' => 'src/x.php', 'c' => 'src/x.php'],
            [],
        );

        self::assertSame(['B::go:3 [probable]', 'App\\Two\\B::go:3 [probable]', 'C:9 [extends, via App\\T::make]'], array_keys($result->data['callers'][0]['callers']));
    }

    /** @return array<string, mixed> */
    private static function row(string $id, string $name, int $distance, int $line, string $kind = 'calls'): array
    {
        return [
            'node' => ['id' => $id, 'kind' => 'method', 'canonical_name' => $name],
            'distance' => $distance,
            'path_confidence' => 'certain',
            'via' => ['kind' => $kind, 'target_id' => $distance === 1 ? 'target' : 'near', 'evidence' => ['path' => 'ignored.php', 'start_line' => $line, 'end_line' => $line]],
        ];
    }

    /** @param list<array<string, mixed>> $rows */
    private static function envelope(array $rows, Answer $answer): ResultEnvelope
    {
        return ResultFactory::analysis(
            'project',
            'scan',
            'summary',
            ['target' => ['id' => 'target', 'canonical_name' => 'App\\T::go'], 'dependants' => $rows, 'entry_points' => [], 'bounds' => ['max_depth' => 4]],
            evidence: [],
            answer: $answer,
        );
    }
}
