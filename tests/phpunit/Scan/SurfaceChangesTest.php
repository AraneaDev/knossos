<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scan;

use Knossos\Scan\CachedReads;
use Knossos\Scan\SurfaceChanges;
use Knossos\Scanner\Protocol\ScanContribution;
use Knossos\Scanner\Worker\ContributionDecoder;
use Knossos\Scanner\Worker\WorkerException;
use Knossos\Store\ContributionCacheEntry;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Which rebuilt files reach their readers: those whose surface is not the stored one. */
final class SurfaceChangesTest extends KnossosTestCase
{
    private const string STORED = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string OTHER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** @return iterable<string, array{?string, ?ContributionCacheEntry, list<string>}> */
    public static function rebuilt(): iterable
    {
        yield 'the same surface' => [self::STORED, self::entry(self::STORED), []];
        yield 'another surface' => [self::STORED, self::entry(self::OTHER), ['a.py']];
        yield 'no surface any more' => [self::STORED, self::entry(null), ['a.py']];
        yield 'reads that miss something' => [self::STORED, self::entry(self::STORED, incomplete: true), ['a.py']];
        yield 'no answer' => [self::STORED, null, ['a.py']];
        yield 'reused' => [self::STORED, self::entry(null, fromCache: true), []];
        // The walk reached its readers already.
        yield 'stored without one' => [null, self::entry(self::OTHER), []];
    }

    /** @param list<string> $expected */
    #[DataProvider('rebuilt')]
    public function testARebuiltFileReachesItsReadersUnlessItsSurfaceIsTheStoredOne(?string $stored, ?ContributionCacheEntry $entry, array $expected): void
    {
        $row = ['scanner_id' => 'knossos.python', 'file_path' => 'a.py', 'content_hash' => 'h', 'scanner_version' => '1', 'configuration_hash' => 'c', 'read_attribution' => true, 'read_group' => null, 'surface' => $stored];
        $other = ['scanner_id' => 'knossos.php', 'file_path' => 'b.php'] + $row;
        $cached = new CachedReads(['a' => $row, 'b' => $other], [], []);

        assertSame($expected, array_keys(SurfaceChanges::paths('knossos.python', $entry === null ? [] : [$entry], $cached)));
        assertSame([], SurfaceChanges::paths('knossos.python', $entry === null ? [] : [$entry], null));
    }

    public function testAWorkersSurfaceIsKeptUnlessItsFactsWereMalformed(): void
    {
        $answer = ['owner_key' => 'a', 'nodes' => [], 'edges' => [], 'diagnostics' => [], 'surface' => self::STORED];

        assertSame(self::STORED, ContributionDecoder::decode($answer)->surface);
        assertSame(self::STORED, ContributionDecoder::decode($answer)->jsonSerialize()['surface'] ?? null);
        assertSame(null, ContributionDecoder::decode(['nodes' => [['broken']]] + $answer, true)->surface);
        $this->expectException(WorkerException::class);
        ContributionDecoder::decode(['surface' => 'short'] + $answer);
    }

    private static function entry(?string $surface, bool $fromCache = false, bool $incomplete = false): ContributionCacheEntry
    {
        return new ContributionCacheEntry('a.py', 'h', 'knossos.python', '1', 'c', new ScanContribution('a', surface: $surface), readAttribution: true, fromCache: $fromCache, readsIncomplete: $incomplete);
    }
}
