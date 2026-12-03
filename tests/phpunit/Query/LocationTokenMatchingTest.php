<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\LocationTokenMatcher;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * suggest_location's word matching, against the matching it replaced.
 *
 * The matcher memoises per distinct text and skips the word split when a plain
 * ASCII text cannot hold a token at all. Both are only allowed to change how
 * fast the answer arrives, so the pre-0.57 per-token, per-word matching is kept
 * here as the oracle.
 */
final class LocationTokenMatchingTest extends KnossosTestCase
{
    /**
     * @return iterable<string, array{0: string, 1: list<string>}>
     */
    public static function texts(): iterable
    {
        $tokens = ['worker', 'ndjson', 'json', 'channel', 'billing', 'invoic', 'http', 'élan', 'straße', '42', 'sigma', 'ς', 'parse', 'x'];
        foreach (
            [
                'NdjsonRpcChannel', 'testRunWithVersionAndJsonFlagReturnsZero', 'App\\Billing\\InvoiceService', 'NDJSONChannel', 'HTTPServer parseHTTPResponse',
                'workers', 'Worker', 'rework', 'snake_case_worker_name', 'kebab-case-billing', 'Élan Vital', 'élanVital', 'Straße', 'STRASSE', 'ΟΔΟΣ Σίσυφος', 'ΣΑΣ',
                'x', '', '   ', 'php:file:src/Billing.php', 'Part042', 'part42Of', 'İstanbul', 'sigmaΣ', 'a1B2c3', 'JSON', 'json',
            ] as $text
        ) {
            yield $text => [$text, $tokens];
        }
        // Invalid UTF-8, as a name read from a file in another encoding can be:
        // the /u split fails on it, and the matcher must fail the same way.
        yield 'invalid UTF-8 inside a word' => ["Billing\xC3\x28Worker", $tokens];
        yield 'invalid UTF-8 lead bytes' => ["\xFF\xFEjsonChannel", $tokens];
        yield 'a truncated sequence at the end' => ["parseHttp\xE2\x82", $tokens];
        yield 'an overlong encoding' => ["\xC0\xAFworker", $tokens];
    }

    /**
     * @param list<string> $tokens
     */
    #[Group('query')]
    #[DataProvider('texts')]
    public function testTheMatcherAgreesWithThePerWordMatchingItReplaced(string $text, array $tokens): void
    {
        $expected = self::oracle($text, $tokens);
        $matcher = new LocationTokenMatcher($tokens);

        assertSame($expected, $matcher->matching($text));
        assertSame($expected, $matcher->matching($text), 'A repeated text answers from the memo with the same tokens.');
        assertSame($expected, (new LocationTokenMatcher($tokens))->matching($text));
    }

    #[Group('query')]
    public function testWordsSplitAcrossCaseAndSeparators(): void
    {
        assertSame(['ndjson', 'rpc', 'channel'], LocationTokenMatcher::words('NdjsonRpcChannel'));
        assertSame(['ndjson', 'channel'], LocationTokenMatcher::words('NDJSONChannel'));
        assertSame(['app', 'billing', 'part042'], LocationTokenMatcher::words('App\\Billing\\Part042'));
    }

    #[Group('query')]
    public function testATokenMustStartAWordNotJustAppearInsideOne(): void
    {
        $matcher = new LocationTokenMatcher(['ndjson', 'worker']);

        assertSame([], $matcher->matching('testRunWithVersionAndJsonFlagReturnsZero'));
        assertSame(['worker'], $matcher->matching('BackgroundWorkers'));
        assertSame([], $matcher->matching('rework'));
    }

    /**
     * member_limit reads like a failure when a big project reaches it,
     * so the result names it as a bound of its own, apart from the time budget.
     */
    #[Group('query')]
    public function testMemberLimitIsReportedAsItsOwnBound(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $billing = StableId::boundary($project, 'Billing', 'explicit');
        $repository->saveBoundary($billing, $project, 'Billing', ['path_prefix' => 'src'], 'explicit', $ids['scan']);
        foreach (['checkout', 'invoice'] as $key) {
            $repository->saveBoundaryMembership($billing, $project, $ids[$key], $ids['scan']);
        }
        $repository->completeScan($project, $ids['scan']);
        $queries = ArchitectureQueryService::forDatabase($pdo)->services()->locationQueries;

        $capped = $queries->suggestLocation($project, 'billing invoice', maxMembers: 1);
        $whole = $queries->suggestLocation($project, 'billing invoice');

        assertSame(['member_limit'], $capped->data['bounds']['truncation_reasons']);
        assertSame(1, $capped->data['bounds']['members_examined']);
        assertSame(true, $capped->truncated);
        assertSame(true, str_contains($capped->summary, 'member_limit is a bound of its own, not the time budget: the project has more boundary members than max_members (1, up to 50000)'), $capped->summary);
        assertSame([], $whole->data['bounds']['truncation_reasons']);
        assertSame(false, str_contains($whole->summary, 'member_limit'));
    }

    /**
     * The matching as it was: split the text into words, then test every token against every word.
     *
     * @param list<string> $tokens
     *
     * @return list<string>
     */
    private static function oracle(string $text, array $tokens): array
    {
        $spaced = preg_replace(['/(\p{Ll}|\p{N})(\p{Lu})/u', '/(\p{Lu}+)(\p{Lu}\p{Ll})/u'], ['$1 $2', '$1 $2'], $text) ?? $text;
        $split = preg_split('/[^\pL\pN]+/u', mb_strtolower($spaced), -1, PREG_SPLIT_NO_EMPTY);
        $words = is_array($split) ? $split : [];

        return array_values(array_filter($tokens, static function (string $token) use ($words): bool {
            foreach ($words as $word) {
                if (str_starts_with($word, $token)) {
                    return true;
                }
            }

            return false;
        }));
    }
}
