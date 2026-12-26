<?php

declare(strict_types=1);

namespace Knossos\Store;

use RuntimeException;

/**
 * How a cached scan result is stored: its JSON, compressed.
 *
 * The JSON repeats the same keys on every fact and shrinks to about a
 * fourteenth, while unpacking it takes less time than decoding it. Rows from
 * before are plain JSON and stay readable; a scan rewrites them when their
 * file changes, {@see StoredPayloadCompactor} all at once. A version older
 * than this one cannot decode a compressed row, and scans its file again.
 */
final readonly class CachedPayload
{
    /** Level 6 took twice the time of level 3 for 15% less. */
    private const LEVEL = 3;

    /** The stored bytes of a payload's JSON, to be bound as a BLOB. */
    public static function encode(string $json): string
    {
        return (string) gzcompress($json, self::LEVEL);
    }

    /**
     * A stored payload's JSON.
     *
     * @throws RuntimeException when it is neither JSON nor intact compressed bytes
     */
    public static function decode(string $stored): string
    {
        // The JSON is always an object, and no zlib header starts with a brace.
        if (str_starts_with($stored, '{')) {
            return $stored;
        }
        $json = @gzuncompress($stored);
        if ($json === false) {
            throw new RuntimeException('A cached scan result could not be decompressed.');
        }

        return $json;
    }
}
