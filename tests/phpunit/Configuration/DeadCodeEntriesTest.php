<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Configuration;

use Knossos\Configuration\ProjectConfigurationLoader;
use Knossos\Discovery\DiscoveryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A dead-code suppression is a name, or a component with why it is put aside. */
final class DeadCodeEntriesTest extends TestCase
{
    public function testBothFormsPutTheirNameAside(): void
    {
        $why = ['component' => 'App\\Plugins\\*', 'reason' => 'loaded by name'];

        self::assertSame(['App\\Legacy', 'App\\Plugins\\*'], self::load(['App\\Legacy', $why]));
    }

    /** @return iterable<string, array{mixed}> */
    public static function refused(): iterable
    {
        yield 'no reason' => [['component' => 'A']];
        yield 'an empty reason' => [['component' => 'A', 'reason' => ' ']];
        yield 'no component' => [['reason' => 'b']];
        yield 'another key' => [['component' => 'A', 'reason' => 'b', 'path' => 'src']];
        yield 'an empty name' => [''];
        yield 'an empty object' => [[]];
        yield 'a number' => [42];
    }

    #[DataProvider('refused')]
    public function testAnythingElseIsRefused(mixed $entry): void
    {
        $this->expectException(DiscoveryException::class);
        $this->expectExceptionMessage('dead_code_suppressions');
        self::load([$entry]);
    }

    /**
     * @param list<mixed> $entries
     * @return list<string>
     */
    private static function load(array $entries): array
    {
        return ProjectConfigurationLoader::fromContents(json_encode(['version' => 1, 'dead_code_suppressions' => $entries], JSON_THROW_ON_ERROR))->deadCodeSuppressions;
    }
}
