<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Configuration;

use Knossos\Configuration\GodClassEntries;
use Knossos\Configuration\GodClassLimits;
use Knossos\Configuration\ProjectConfigurationLoader;
use Knossos\Discovery\DiscoveryException;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** The loader's `god_class_limits` and `god_class_suppressions`. */
#[Group('project-configuration-loader')]
final class GodClassConfigurationTest extends KnossosTestCase
{
    public function testEachLimitLeftOutKeepsItsDefault(): void
    {
        self::assertEquals(new GodClassLimits(500, 20, 15, 2), $this->load([])->godClassLimits);
        self::assertEquals(new GodClassLimits(500, 30, 15, 2), $this->load(['god_class_limits' => ['methods' => 30]])->godClassLimits);
        self::assertEquals(new GodClassLimits(1, 2, 4, 3), $this->load(['god_class_limits' => ['lines' => 1, 'methods' => 2, 'fan_out' => 4, 'reached' => 3]])->godClassLimits);
    }

    public function testSuppressionsAreRead(): void
    {
        $entries = [['component' => 'App\\Big', 'reason' => 'a parser table']];

        self::assertSame($entries, $this->load(['god_class_suppressions' => $entries])->godClassSuppressions);
    }

    /** @param array<string, mixed> $settings */
    #[DataProvider('malformed')]
    public function testMalformedSettingsAreRefused(array $settings, string $message): void
    {
        $this->expectException(DiscoveryException::class);
        $this->expectExceptionMessage('PROJECT_CONFIG_INVALID: ' . $message);

        $this->load($settings);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function malformed(): iterable
    {
        yield 'an unknown limit' => [['god_class_limits' => ['complexity' => 3]], 'god_class_limits takes lines, methods, fan_out, reached only.'];
        yield 'a list of limits' => [['god_class_limits' => [500]], 'god_class_limits takes'];
        yield 'a limit of zero' => [['god_class_limits' => ['lines' => 0]], 'god_class_limits.lines must be between 1 and 100000.'];
        yield 'a limit in words' => [['god_class_limits' => ['lines' => '500']], 'god_class_limits.lines must be'];
        yield 'more than three reached' => [['god_class_limits' => ['reached' => 4]], 'god_class_limits.reached must be between 1 and 3.'];
        yield 'no reason' => [['god_class_suppressions' => [['component' => 'A']]], 'god_class_suppressions entries need a component and a reason.'];
        yield 'a blank reason' => [['god_class_suppressions' => [['component' => 'A', 'reason' => ' ']]], 'god_class_suppressions entries need a component and a reason.'];
        yield 'an unknown key' => [['god_class_suppressions' => [['component' => 'A', 'reason' => 'b', 'path' => 'c']]], 'god_class_suppressions entries take component and reason only.'];
        yield 'no list' => [['god_class_suppressions' => ['component' => 'A', 'reason' => 'b']], 'god_class_suppressions must be a bounded list.'];
    }

    public function testTheSchemaAcceptsTheSameLimits(): void
    {
        $schema = json_decode((string) file_get_contents(self::repositoryRoot() . '/schemas/project-config-v1.schema.json'), true, 32, JSON_THROW_ON_ERROR);
        $properties = $schema['properties']['god_class_limits']['properties'];

        self::assertSame(GodClassEntries::LIMITS, array_column(array_map(static fn(string $key, array $limit): array => [$key, $limit['maximum']], array_keys($properties), $properties), 1, 0));
        self::assertSame(GodClassLimits::DEFAULTS, array_map(static fn(array $limit): int => $limit['default'], $properties));
    }

    /** @param array<string, mixed> $settings */
    private function load(array $settings): \Knossos\Configuration\ProjectConfiguration
    {
        $root = self::scratchPath('knossos-god-class-config');
        mkdir($root, 0o700);
        file_put_contents($root . '/knossos.json', json_encode(['version' => 1] + $settings, JSON_THROW_ON_ERROR));

        return ProjectConfigurationLoader::load($root, [$root]);
    }
}
