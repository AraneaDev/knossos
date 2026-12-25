<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Configuration;

use Knossos\Configuration\ProjectConfiguration;
use Knossos\Configuration\ProjectConfigurationLoader;
use Knossos\Discovery\DiscoveryException;
use Knossos\Git\GitProcessRunnerInterface;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** Local history settings control both Git access and generation reuse. */
#[Group('configuration')]
final class HistoryConfigurationTest extends KnossosTestCase
{
    /** @return iterable<string, array{?string, ?bool, ?int}> */
    public static function settings(): iterable
    {
        yield 'no file' => [null, true, 365];
        yield 'absent' => ['', true, 365];
        yield 'empty object' => [',"history":{}', true, 365];
        yield 'disabled' => [',"history":{"enabled":false}', false, 365];
        yield 'minimum' => [',"history":{"days":1}', true, 1];
        yield 'maximum' => [',"history":{"days":3650,"enabled":true}', true, 3650];
        foreach (['0', '3651', 'true', '1.5', '"5"', 'null', '[]', '{}'] as $days) {
            yield "days $days" => [',"history":{"enabled":false,"days":' . $days . '}', null, null];
        }
        foreach (['null', '1', '"false"', '[]', '{}'] as $enabled) {
            yield "enabled $enabled" => [',"history":{"enabled":' . $enabled . '}', null, null];
        }
        foreach (['null', 'false', '[]', '[1]', '{"day":5}'] as $history) {
            yield "history $history" => [',"history":' . $history, null, null];
        }
    }

    /** Reject invalid settings even if the index is disabled. */
    #[DataProvider('settings')]
    public function testHistoryWindowAndDisable(?string $settings, ?bool $enabled, ?int $days): void
    {
        if ($enabled === null) {
            $this->expectException(DiscoveryException::class);
        }
        $config = self::load($settings);
        self::assertSame($enabled, $config->historyEnabled);
        self::assertSame($days, $config->historyDays);

        $git = $this->createMock(GitProcessRunnerInterface::class);
        $git->expects($enabled ? $this->once() : $this->never())->method('run')->willReturn('digest');
        $config->historyFingerprint(static fn(): string => $git->run(['git', 'check-attr'], 100, 'generated attributes'));
    }

    /** Include effective ordered filters and attributes, ignoring unrelated settings. */
    public function testGenerationFingerprint(): void
    {
        $config = self::load(',"ignores":["a","!a"]');
        $attributes = static fn(): string => 'attributes';
        $id = $config->historyFingerprint($attributes);
        self::assertSame($id, self::load(',"history":{"days":365},"snapshot_retention":2,"ignores":["a","!a"]')->historyFingerprint($attributes));
        self::assertNotSame($id, $config->historyFingerprint(static fn(): string => 'changed'));
        self::assertNotSame($id, self::load(',"ignores":["!a","a"]')->historyFingerprint($attributes));
        self::assertNotSame($id, self::load(',"ignores":["a","!a"],"history":{"days":30}')->historyFingerprint($attributes));
        self::assertNotSame($config->historyFingerprint(), self::load(',"ignores":["a","!a"],"history":{"enabled":false}')->historyFingerprint());
    }

    /** Editors and runtime agree on the accepted history keys and bounds. */
    public function testHistorySchema(): void
    {
        $schema = self::json('/schemas/project-config-v1.schema.json')['properties']['history'];
        self::assertSame('object', $schema['type']);
        self::assertFalse($schema['additionalProperties']);
        self::assertSame(ProjectConfigurationLoader::HISTORY_KEYS, array_keys($schema['properties']));
        self::assertSame(['type' => 'boolean', 'default' => true], $schema['properties']['enabled']);
        self::assertSame(['type' => 'integer', 'minimum' => 1, 'maximum' => 3650, 'default' => 365], $schema['properties']['days']);
    }

    /** Every benchmark size needs positive integer caps and a single writer. */
    public function testHistoryBudgets(): void
    {
        $sizes = self::json('/benchmarks/history-budgets.json')['sizes'];
        $lower = 0;
        foreach (self::json('/benchmarks/budgets.json')['sizes'] as $name => $baseline) {
            self::assertArrayHasKey($name, $sizes);
            $size = $sizes[$name];
            self::assertSame(3 * $baseline['files_per_language'], $size['source_files']);
            foreach (['subprocess_bytes', 'chunk_ms', 'retained_bytes', 'worker_concurrency'] as $key) {
                self::assertArrayHasKey($key, $size);
                self::assertIsInt($size[$key]);
                self::assertGreaterThan(0, $size[$key]);
            }
            self::assertSame(1, $size['worker_concurrency']);
            $upper = $size['source_files'];
            unset($size['source_files']);
            self::assertSame($size, ProjectConfiguration::historyLimits($lower));
            self::assertSame($size, ProjectConfiguration::historyLimits($upper));
            $lower = $upper + 1;
        }
        self::assertSame(ProjectConfiguration::historyLimits(300), ProjectConfiguration::historyLimits(PHP_INT_MAX));
    }

    /** @return array<string, mixed> */
    private static function json(string $path): array
    {
        self::assertFileExists(self::repositoryRoot() . $path);
        return json_decode((string) file_get_contents(self::repositoryRoot() . $path), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Load each case from an isolated project, allowing trailing commas and comments. */
    private static function load(?string $settings): ProjectConfiguration
    {
        $root = self::scratchPath('knossos-history');
        mkdir($root, 0o700, true);
        if ($settings !== null) {
            file_put_contents($root . '/knossos.jsonc', '{"version":1' . $settings . ', /* test */}');
        }
        return ProjectConfigurationLoader::load($root, [$root]);
    }
}
