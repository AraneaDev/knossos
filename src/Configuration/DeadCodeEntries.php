<?php

declare(strict_types=1);

namespace Knossos\Configuration;

use Knossos\Discovery\DiscoveryException;

/**
 * Reads `dead_code_suppressions` of `knossos.json`: an entry is a component's
 * name, or an object that also says why it is put aside.
 */
final class DeadCodeEntries
{
    /** What an entry with a reason needs, and how long each may be. */
    private const ENTRY = ['component' => 1000, 'reason' => 2000];

    private function __construct() {}

    /**
     * The names put aside, whichever way each is written: the reason is for who reads the file.
     *
     * @return list<string>
     */
    public static function names(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 200) {
            throw new DiscoveryException('PROJECT_CONFIG_INVALID: dead_code_suppressions must be a bounded list.');
        }

        return array_map(self::name(...), $value);
    }

    /** The name one entry puts aside. */
    private static function name(mixed $entry): string
    {
        if (is_string($entry) && $entry !== '') {
            return $entry;
        }
        if (!is_array($entry) || array_diff_key($entry, self::ENTRY) !== []) {
            throw new DiscoveryException('PROJECT_CONFIG_INVALID: dead_code_suppressions entries are a non-empty name, or a component and a reason.');
        }
        foreach (self::ENTRY as $key => $length) {
            if (!is_string($entry[$key] ?? null) || trim($entry[$key]) === '' || strlen($entry[$key]) > $length) {
                throw new DiscoveryException('PROJECT_CONFIG_INVALID: dead_code_suppressions entries that are not a name need a component and a reason.');
            }
        }

        return $entry['component'];
    }
}
