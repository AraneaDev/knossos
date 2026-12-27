<?php

declare(strict_types=1);

namespace Knossos\Configuration;

use Knossos\Scanner\Worker\WorkerExecutionPolicy;

/**
 * Every setting a project's `knossos.json` takes, in the order
 * `knossos config` and the pane's Config tab show them.
 *
 * The bounds are the loader's, and the defaults those of the code that reads
 * each setting, kept literal where that code sits above this layer.
 * {@see \Knossos\Tests\Phpunit\Configuration\ConfigurationSettingsTest}
 * compares both with their source.
 */
final class ConfigurationSettings
{
    /** The groups, in order, each with the name it is shown under. */
    public const GROUPS = [
        'limits' => 'Limits',
        'god_classes' => 'God classes',
        'budgets' => 'Quality budgets',
        'rules' => 'Rules',
        'ignores' => 'Ignores',
        'suppressions' => 'Suppressions',
        'gates' => 'Gates',
        'other' => 'Other',
    ];

    private function __construct() {}

    /**
     * Every setting, in the order of {@see self::GROUPS}.
     *
     * @return list<ConfigurationSetting>
     */
    public static function all(): array
    {
        static $all = null;

        return $all ??= [...self::limits(), ...self::godClasses(), ...self::budgets(), ...self::rules(), ...self::suppressions(), ...self::rest()];
    }

    /** The setting at `$key`, or null when there is none. */
    public static function find(string $key): ?ConfigurationSetting
    {
        foreach (self::all() as $setting) {
            if ($setting->key === $key) {
                return $setting;
            }
        }

        return null;
    }

    /**
     * How much a scan or a question may take.
     *
     * @return list<ConfigurationSetting>
     */
    private static function limits(): array
    {
        $limit = static fn(string $key, int $minimum, int $maximum, ?int $default, string $unit, bool $nextScan, string $about, string $unset = ''): ConfigurationSetting => new ConfigurationSetting('limits.' . $key, 'limits', ConfigurationSetting::INTEGER, $about, $default, $unset, $minimum, $maximum, $unit, $nextScan);

        return [
            $limit('max_files', 1, 100_000, 100_000, 'files', true, 'The most files one scan reads.'),
            $limit('max_file_bytes', 1, 100_000_000, 2_000_000, 'bytes', true, 'The largest file a scan reads; a larger one is left out.'),
            $limit('worker_timeout_ms', WorkerExecutionPolicy::MIN_REQUEST_TIMEOUT_MS, WorkerExecutionPolicy::MAX_REQUEST_TIMEOUT_MS, WorkerExecutionPolicy::DEFAULT_REQUEST_TIMEOUT_MS, 'ms', true, 'How long a language worker may stay silent before a scan gives up on it.'),
            $limit('worker_memory_mb', 64, 65_536, null, 'MB', true, 'The most memory one language worker may use.', "the worker's own"),
            $limit('language_concurrency', 1, WorkerExecutionPolicy::MAX_LANGUAGE_CONCURRENCY, WorkerExecutionPolicy::DEFAULT_LANGUAGE_CONCURRENCY, 'languages', true, 'How many languages a scan reads at the same time; 1 uses the least memory.'),
            $limit('watch_scan_timeout_ms', 10_000, 3_600_000, 300_000, 'ms', false, 'How long one scan of the watcher may run.'),
            $limit('refresh_budget_ms', 0, 600_000, 5_000, 'ms', false, 'How long a question may wait for a rescan of what changed; 0 never waits.'),
            $limit('walk_timeout_ms', 1_000, 60_000, null, 'ms', false, 'How long a search through the graph may run.', 'grows with the graph'),
            new ConfigurationSetting('limits.warm_metrics', 'limits', ConfigurationSetting::BOOLEAN, 'Whether a scan prepares the figures the pane shows next, in the background.', true, nextScan: true),
        ];
    }

    /**
     * When a class counts as too large.
     *
     * @return list<ConfigurationSetting>
     */
    private static function godClasses(): array
    {
        $about = [
            'lines' => 'The lines from which a class counts as large.',
            'methods' => 'The methods from which a class counts as large.',
            'fan_out' => 'The other classes a class may use before it counts as large.',
            'reached' => 'How many of the three limits a class must reach to be reported.',
        ];
        $settings = [];
        foreach ($about as $key => $sentence) {
            $settings[] = new ConfigurationSetting('god_class_limits.' . $key, 'god_classes', ConfigurationSetting::INTEGER, $sentence, GodClassLimits::DEFAULTS[$key], minimum: 1, maximum: GodClassEntries::LIMITS[$key], higherIsLooser: true);
        }

        return $settings;
    }

    /**
     * What a change may add before the quality gate fails.
     *
     * @return list<ConfigurationSetting>
     */
    private static function budgets(): array
    {
        $about = [
            'new_cycles' => 'New dependency cycles a change may add.',
            'boundary_violations' => 'Broken architecture rules a change may leave.',
            'error_diagnostics' => 'Errors in the scanned code a change may add.',
            'warning_diagnostics' => 'Warnings in the scanned code a change may add.',
            'hub_degree_growth' => 'How much the busiest component may grow in connections.',
            'unreferenced_candidates' => 'Components nothing seems to use a change may add.',
            'public_surface_changes' => 'Public classes and functions a change may add or remove.',
            'new_definite_test_findings' => 'Tests a change may add that cannot fail or that check something gone.',
            'new_god_classes' => 'Classes a change may push over the god class limits.',
        ];

        return array_map(
            static fn(string $key): ConfigurationSetting => new ConfigurationSetting('quality_budgets.' . $key, 'budgets', ConfigurationSetting::INTEGER, $about[$key], unset: 'not checked', minimum: 0, maximum: 100_000, higherIsLooser: true),
            array_keys($about),
        );
    }

    /**
     * The parts of the project, the rules between them, and what a scan leaves out.
     *
     * @return list<ConfigurationSetting>
     */
    private static function rules(): array
    {
        return [
            new ConfigurationSetting('boundaries', 'rules', ConfigurationSetting::OBJECTS, 'The parts of the project, each named and placed by a folder or a PHP namespace.', nextScan: true),
            new ConfigurationSetting('policies', 'rules', ConfigurationSetting::OBJECTS, 'Which part may not use which other, or may only use some.'),
            new ConfigurationSetting('ignores', 'ignores', ConfigurationSetting::STRINGS, 'Files and folders a scan leaves out; a pattern after ! is read after all.', nextScan: true),
        ];
    }

    /**
     * The findings a project has put aside.
     *
     * @return list<ConfigurationSetting>
     */
    private static function suppressions(): array
    {
        return [
            new ConfigurationSetting('dead_code_suppressions', 'suppressions', ConfigurationSetting::STRINGS, 'Components never reported as unused; a * at the end takes every name that starts so.', nextScan: true),
            new ConfigurationSetting('diagnostic_suppressions', 'suppressions', ConfigurationSetting::OBJECTS, 'Errors and warnings in the scanned code not to report.', nextScan: true),
            new ConfigurationSetting('test_finding_suppressions', 'suppressions', ConfigurationSetting::OBJECTS, 'Findings about tests not to report.'),
            new ConfigurationSetting('god_class_suppressions', 'suppressions', ConfigurationSetting::OBJECTS, 'Large classes the project accepts, each with why.'),
        ];
    }

    /**
     * The gates, and what fits no other group.
     *
     * @return list<ConfigurationSetting>
     */
    private static function rest(): array
    {
        $inFile = 'It is changed in the file itself.';

        return [
            new ConfigurationSetting('gates', 'gates', ConfigurationSetting::OBJECTS, 'Commands to run before a commit.', readOnly: 'Gates name commands that run on your machine, so they are changed in the file itself.'),
            new ConfigurationSetting('snapshot_retention', 'other', ConfigurationSetting::INTEGER, 'How many earlier scans are kept to compare with.', 5, minimum: 0, maximum: 20, unit: 'scans', nextScan: true),
            new ConfigurationSetting('history.enabled', 'other', ConfigurationSetting::BOOLEAN, 'Whether the local Git history is read.', true, nextScan: true),
            new ConfigurationSetting('history.days', 'other', ConfigurationSetting::INTEGER, 'How far back the Git history is read.', 365, minimum: 1, maximum: 3_650, unit: 'days', nextScan: true),
            new ConfigurationSetting('frameworks', 'other', ConfigurationSetting::STRINGS, 'Frameworks to assume where the project does not name them itself.', nextScan: true),
            new ConfigurationSetting('web_roots', 'other', ConfigurationSetting::MAP, 'Which folder a web server serves a URL prefix from.', nextScan: true, readOnly: $inFile),
            new ConfigurationSetting('enrichers', 'other', ConfigurationSetting::STRINGS, 'Installed programs that add facts to a scan.', nextScan: true, readOnly: 'Enrichers run programs on your machine, so they are changed in the file itself.'),
        ];
    }
}
