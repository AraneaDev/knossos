<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use InvalidArgumentException;
use Knossos\Query\SearchArguments;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * search_architecture's offset, filter and word-count checks, asked directly:
 * each refusal with its message, in the order they are checked, and the
 * words of a query that passes.
 */
#[Group('query')]
final class SearchArgumentsTest extends KnossosTestCase
{
    public function testAQueryThatPassesIsSplitIntoItsWords(): void
    {
        self::assertSame(['order', 'repository'], SearchArguments::validatedTerms("  order \t repository ", 0, ['class'], [], [], ['certain']));
        self::assertCount(8, SearchArguments::validatedTerms('a b c d e f g h', 100_000, [], [], [], []));
    }

    /** @return iterable<string, array{string, int, list<mixed>, list<mixed>, list<mixed>, list<mixed>, string}> */
    public static function refusals(): iterable
    {
        yield 'negative offset' => ['x', -1, [], [], [], [], 'offset must be between 0 and 100000.'];
        yield 'offset past the cap' => ['x', 100_001, [], [], [], [], 'offset must be between 0 and 100000.'];
        yield 'a filter that is not a list' => ['x', 0, ['a' => 'class'], [], [], [], 'Search filters must be lists of at most 20 values.'];
        yield 'a filter of 21 values' => ['x', 0, [], array_fill(0, 21, 'role'), [], [], 'Search filters must be lists of at most 20 values.'];
        yield 'an empty boundary' => ['x', 0, [], [], [''], [], 'Search filters must contain non-empty strings.'];
        yield 'a kind that is not a string' => ['x', 0, [7], [], [], [], 'Search filters must contain non-empty strings.'];
        yield 'an unknown confidence' => ['x', 0, [], [], [], ['sure'], 'confidence filter is invalid.'];
        yield 'nine words' => ['a b c d e f g h i', 0, [], [], [], [], 'query must contain at most 8 words.'];
        // The offset is checked before the filters, and the filters before the words.
        yield 'a bad offset and a bad filter' => ['a b c d e f g h i', -1, [''], [], [], ['sure'], 'offset must be between 0 and 100000.'];
        yield 'a bad filter and too many words' => ['a b c d e f g h i', 0, [''], [], [], [], 'Search filters must contain non-empty strings.'];
    }

    /**
     * @param list<mixed> $kinds @param list<mixed> $roles @param list<mixed> $boundaryIds @param list<mixed> $confidences
     */
    #[DataProvider('refusals')]
    public function testEachRefusalNamesWhatIsWrong(string $query, int $offset, array $kinds, array $roles, array $boundaryIds, array $confidences, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        /** @phpstan-ignore argument.type (malformed filters are what is being refused) */
        SearchArguments::validatedTerms($query, $offset, $kinds, $roles, $boundaryIds, $confidences);
    }
}
