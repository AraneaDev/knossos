<?php

declare(strict_types=1);

namespace Knossos\Configuration;

use Knossos\Discovery\DiscoveryException;

/**
 * The shapes a project configuration's values take, each checked with the
 * error {@see ProjectConfigurationLoader} reports: an object, a list of
 * strings or of objects, a bounded whole number, true or false, and no key
 * the settings do not name.
 */
final class ConfigurationValues
{
    private function __construct() {}

    /**
     * A configuration value required to be an object.
     *
     * @return array<string, mixed>
     */
    public static function object(mixed $value, string $field): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new DiscoveryException('PROJECT_CONFIG_INVALID: ' . $field . ' must be an object.');
        }
        return $value;
    }

    /**
     * A configuration value required to be a list of objects, such as boundary definitions.
     *
     * @return list<array<string, mixed>>
     */
    public static function objectList(mixed $value, string $field, int $limit): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > $limit) {
            throw new DiscoveryException('PROJECT_CONFIG_INVALID: ' . $field . ' must be a bounded list.');
        }
        foreach ($value as $item) {
            if (!is_array($item) || array_is_list($item)) {
                throw new DiscoveryException('PROJECT_CONFIG_INVALID: ' . $field . ' entries must be objects.');
            }
        }
        return $value;
    }

    /**
     * A configuration value required to be a list of strings.
     *
     * @return list<string>
     */
    public static function stringList(mixed $value, string $field, int $limit): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > $limit) {
            throw new DiscoveryException('PROJECT_CONFIG_INVALID: ' . $field . ' must be a bounded list.');
        }
        foreach ($value as $item) {
            if (!is_string($item) || $item === '') {
                throw new DiscoveryException('PROJECT_CONFIG_INVALID: ' . $field . ' must contain non-empty strings.');
            }
        }
        return $value;
    }

    /**
     * Reject unrecognised configuration keys, so a typo is reported rather than ignored.
     *
     * @param array<string, mixed> $data @param list<string> $allowed
     */
    public static function knownKeys(array $data, array $allowed, string $scope): void
    {
        $unknown = array_values(array_diff(array_keys($data), $allowed));
        if ($unknown !== []) {
            throw new DiscoveryException('PROJECT_CONFIG_UNKNOWN_KEY: unknown ' . $scope . ' key(s): ' . implode(', ', $unknown) . '.');
        }
    }

    /**
     * An optional integer setting, validated within bounds when present.
     *
     * @param array<string, mixed> $data
     */
    public static function optionalInteger(array $data, string $key, int $minimum, int $maximum): ?int
    {
        if (!array_key_exists($key, $data)) {
            return null;
        }
        $value = $data[$key];
        if (!is_int($value) || $value < $minimum || $value > $maximum) {
            throw new DiscoveryException(sprintf('PROJECT_CONFIG_INVALID: %s must be between %d and %d.', $key, $minimum, $maximum));
        }
        return $value;
    }

    /**
     * An optional true-or-false setting, null when absent.
     *
     * @param array<string, mixed> $data
     */
    public static function optionalBoolean(array $data, string $key): ?bool
    {
        if (!array_key_exists($key, $data)) {
            return null;
        }
        if (!is_bool($data[$key])) {
            throw new DiscoveryException(sprintf('PROJECT_CONFIG_INVALID: %s must be true or false.', $key));
        }
        return $data[$key];
    }
}
