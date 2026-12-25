<?php

declare(strict_types=1);

namespace Knossos\Configuration;

use Knossos\Discovery\DiscoveryException;

/**
 * Reads `god_class_limits` and `god_class_suppressions` of `knossos.json`.
 *
 * Beside {@see ProjectConfigurationLoader} rather than in it, which is close
 * to being a god class itself.
 */
final class GodClassEntries
{
    /** What `god_class_limits` accepts, and the largest value of each. */
    public const LIMITS = ['lines' => 100_000, 'methods' => 100_000, 'fan_out' => 100_000, 'reached' => 3];

    /** What a `god_class_suppressions` entry needs, and how long each may be. */
    private const SUPPRESSION = ['component' => 1000, 'reason' => 2000];

    /** When a class is said to carry too much, each limit left out at its default. */
    public static function limits(mixed $value): GodClassLimits
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value)) || array_diff_key($value, self::LIMITS) !== []) {
            throw new DiscoveryException('PROJECT_CONFIG_INVALID: god_class_limits takes ' . implode(', ', array_keys(self::LIMITS)) . ' only.');
        }
        foreach ($value as $key => $limit) {
            if (!is_int($limit) || $limit < 1 || $limit > self::LIMITS[$key]) {
                throw new DiscoveryException(sprintf('PROJECT_CONFIG_INVALID: god_class_limits.%s must be between 1 and %d.', $key, self::LIMITS[$key]));
            }
        }
        $limits = $value + GodClassLimits::DEFAULTS;

        return new GodClassLimits($limits['lines'], $limits['methods'], $limits['fan_out'], $limits['reached']);
    }

    /**
     * The god classes a project accepts, each with why: a large class is a
     * true finding, so putting one aside is a decision to write down.
     *
     * @return list<array{component: string, reason: string}>
     */
    public static function suppressions(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 200) {
            throw new DiscoveryException('PROJECT_CONFIG_INVALID: god_class_suppressions must be a bounded list.');
        }
        $suppressions = [];
        foreach ($value as $item) {
            if (!is_array($item) || array_diff_key($item, self::SUPPRESSION) !== []) {
                throw new DiscoveryException('PROJECT_CONFIG_INVALID: god_class_suppressions entries take component and reason only.');
            }
            foreach (self::SUPPRESSION as $key => $length) {
                if (!is_string($item[$key] ?? null) || trim($item[$key]) === '' || strlen($item[$key]) > $length) {
                    throw new DiscoveryException('PROJECT_CONFIG_INVALID: god_class_suppressions entries need a component and a reason.');
                }
            }
            $suppressions[] = ['component' => $item['component'], 'reason' => $item['reason']];
        }

        return $suppressions;
    }
}
