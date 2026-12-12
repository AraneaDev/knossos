<?php

declare(strict_types=1);

namespace Knossos\Scan;

use Knossos\Store\ContributionCacheEntry;

/**
 * The rebuilt files that offer their readers something else than before.
 *
 * A file's facts follow the bytes it read and what the files it read pass on
 * in turn. A worker that says what that is, as a digest of everything another
 * file can learn from a contribution's own (`surface`), lets a scan stop where
 * nothing changed: a file whose bytes are the same, and whose reads' bytes and
 * surfaces are the same, has the facts it had. So the readers of changed bytes
 * are always rebuilt, and theirs only when the rebuilt file's surface is not
 * the stored one.
 */
final class SurfaceChanges
{
    private function __construct() {}

    /**
     * The files of one scanner that were stored with a surface and are no
     * longer reused, and whose new contribution has another surface or none.
     *
     * A file the scan has no entry for counts as changed: the worker did not
     * answer for it, or its answer could not be trusted.
     *
     * @param list<ContributionCacheEntry> $entries the scanner's cache entries from this scan
     * @return array<string, true> keyed by path
     */
    public static function paths(string $scannerId, array $entries, ?CachedReads $cached): array
    {
        $kept = [];
        foreach ($entries as $entry) {
            $owner = $entry->contribution->ownerKey;
            $surface = $entry->readsIncomplete ? null : $entry->contribution->surface;
            if ($entry->fromCache || ($surface !== null && $surface === ($cached->rows[$owner]['surface'] ?? null))) {
                $kept[$owner] = true;
            }
        }
        $changed = [];
        foreach ($cached->rows ?? [] as $owner => $row) {
            if ($row['scanner_id'] === $scannerId && ($row['surface'] ?? null) !== null && !isset($kept[(string) $owner])) {
                $changed[$row['file_path']] = true;
            }
        }

        return $changed;
    }
}
