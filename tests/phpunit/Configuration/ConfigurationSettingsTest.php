<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Configuration;

use Knossos\Configuration\ConfigurationSetting;
use Knossos\Configuration\ConfigurationSettings;
use Knossos\Configuration\ProjectConfiguration;
use Knossos\Configuration\ProjectConfigurationLoader;
use Knossos\Discovery\DiscoveryException;
use Knossos\Query\RefreshPolicy;
use Knossos\Watch\SharedWatch;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** The settings `knossos config` lists are the ones the loader takes, with its bounds and the defaults that hold. */
#[Group('configuration')]
final class ConfigurationSettingsTest extends TestCase
{
    public function testEverySettingTheLoaderTakesIsListedOnce(): void
    {
        $keys = array_map(static fn(ConfigurationSetting $setting): string => $setting->key, ConfigurationSettings::all());
        $expected = array_diff(ProjectConfigurationLoader::ROOT_KEYS, ['$schema', 'version', 'limits', 'history', 'god_class_limits', 'quality_budgets']);
        foreach (['limits' => ProjectConfigurationLoader::LIMIT_KEYS, 'history' => ProjectConfigurationLoader::HISTORY_KEYS, 'quality_budgets' => ProjectConfigurationLoader::BUDGET_KEYS, 'god_class_limits' => ['lines', 'methods', 'fan_out', 'reached']] as $group => $names) {
            $expected = [...$expected, ...array_map(static fn(string $name): string => "$group.$name", $names)];
        }
        self::assertEqualsCanonicalizing(array_values($expected), $keys);
        foreach (ConfigurationSettings::all() as $setting) {
            self::assertArrayHasKey($setting->group, ConfigurationSettings::GROUPS);
            self::assertStringEndsWith('.', $setting->about);
        }
    }

    public function testEveryBoundIsTheLoaders(): void
    {
        foreach (ConfigurationSettings::all() as $setting) {
            if ($setting->type !== ConfigurationSetting::INTEGER) {
                continue;
            }
            self::assertIsInt($setting->minimum);
            self::assertIsInt($setting->maximum);
            self::assertTrue(self::accepts($setting, $setting->minimum), $setting->key);
            self::assertTrue(self::accepts($setting, $setting->maximum), $setting->key);
            self::assertFalse(self::accepts($setting, $setting->minimum - 1), $setting->key);
            self::assertFalse(self::accepts($setting, $setting->maximum + 1), $setting->key);
        }
    }

    public function testDefaultsAreThoseThatHold(): void
    {
        $defaults = [];
        foreach (ConfigurationSettings::all() as $setting) {
            if ($setting->isSingle()) {
                $defaults[$setting->key] = $setting->default;
                self::assertSame($setting->default === null, $setting->unset !== '', $setting->key);
            }
        }
        self::assertSame(SharedWatch::DEFAULT_SCAN_TIMEOUT_MS, $defaults['limits.watch_scan_timeout_ms']);
        self::assertSame(RefreshPolicy::DEFAULT_BUDGET_MS, $defaults['limits.refresh_budget_ms']);
        $none = new ProjectConfiguration();
        self::assertSame($none->historyEnabled, $defaults['history.enabled']);
        self::assertSame($none->historyDays, $defaults['history.days']);
        // The planner writes these three as literals of its own.
        $planner = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Scan/ScanPlanner.php');
        foreach (['maxFiles' => 'limits.max_files', 'maxFileBytes' => 'limits.max_file_bytes', 'snapshotRetention' => 'snapshot_retention'] as $property => $key) {
            self::assertSame(1, preg_match('/\$configuration->' . $property . ' \?\? ([\d_]+);/', $planner, $found), $key);
            self::assertSame($defaults[$key], (int) str_replace('_', '', $found[1]), $key);
        }
    }

    private static function accepts(ConfigurationSetting $setting, int $value): bool
    {
        $data = $value;
        foreach (array_reverse($setting->path()) as $key) {
            $data = [$key => $data];
        }
        try {
            ProjectConfigurationLoader::fromContents(json_encode(['version' => 1] + $data, JSON_THROW_ON_ERROR));

            return true;
        } catch (DiscoveryException) {
            return false;
        }
    }
}
