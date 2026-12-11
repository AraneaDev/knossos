<?php

declare(strict_types=1);

namespace Knossos\Scan;

use Knossos\Scanner\Protocol\ScanContribution;

/**
 * How a later pass over a language ({@see LanguageScanRunner}, for languages
 * whose program environment changed) is narrowed to what it still has to
 * scan, and laid over the pass before it.
 */
final class LanguagePassMerge
{
    private function __construct() {}

    /**
     * Of the given paths, those an outcome reused from the cache and did not
     * leave out: what a later pass still has to scan. One the pass before
     * already scanned carries that pass's answer; one left out would be left
     * out again.
     *
     * @param array<string, mixed> $outcome
     * @param array<string, true> $paths
     * @return array<string, true>
     */
    public static function reusedAmong(array $outcome, array $paths): array
    {
        foreach ($outcome['cache_entries'] as $entry) {
            if (!$entry->fromCache) {
                unset($paths[$entry->filePath]);
            }
        }
        foreach ($outcome['left_out_paths'] as $path) {
            unset($paths[$path]);
        }

        return $paths;
    }

    /**
     * The first pass's outcome with a later pass's answers laid over it.
     *
     * The later pass scanned only the owners it was sent, so its contributions
     * and cache entries replace the first's for those owners and nothing else.
     * Its reads and the environments it saw are merged with the later pass
     * winning; what it read beyond discovery is checked against the first
     * pass's reads as one request's are against another's. The counts are
     * summed, less the reused entries the later pass rescanned; the language's
     * time is every pass.
     *
     * @param array<string, mixed> $first
     * @param array<string, mixed> $second
     * @return array<string, mixed>
     */
    public static function mergedOutcome(array $first, array $second): array
    {
        $replaced = [];
        foreach ($second['contributions'] as $contribution) {
            $replaced[$contribution->ownerKey] = true;
        }
        $kept = static fn(ScanContribution $contribution): bool => !isset($replaced[$contribution->ownerKey]);
        $contributions = [...array_filter($first['contributions'], $kept), ...$second['contributions']];
        usort($contributions, static fn(ScanContribution $a, ScanContribution $b): int => strcmp($a->ownerKey, $b->ownerKey));
        $reusedBefore = 0;
        $entries = [];
        foreach ($first['cache_entries'] as $entry) {
            if ($kept($entry->contribution)) {
                $entries[] = $entry;
            } elseif ($entry->fromCache) {
                ++$reusedBefore;
            }
        }
        $undiscovered = new UndiscoveredInputs();
        $undiscovered->add($first['undiscovered_inputs']);
        $undiscovered->add($second['undiscovered_inputs']);
        $metadata = [];
        foreach (array_keys($first['scanner_metadata'] + $second['scanner_metadata']) as $scanner) {
            $metadata[$scanner] = LanguageRunAccumulator::mergeScanResult($first['scanner_metadata'][$scanner] ?? [], $second['scanner_metadata'][$scanner] ?? []);
        }

        return [
            'manifest' => $second['manifest'],
            'contributions' => $contributions,
            'cache_entries' => [...$entries, ...$second['cache_entries']],
            'left_out_paths' => array_values(array_unique([...$first['left_out_paths'], ...$second['left_out_paths']])),
            'parsed' => $first['parsed'] + $second['parsed'],
            'unchanged' => $first['unchanged'] - $reusedBefore + $second['unchanged'],
            'added' => $first['added'] + $second['added'],
            'changed' => $first['changed'] + $second['changed'],
            'scanner_metadata' => $metadata,
            'milliseconds' => $first['milliseconds'] + $second['milliseconds'],
            'undiscovered_inputs' => $undiscovered->all(),
            'read_groups' => $second['read_groups'] + $first['read_groups'],
            'program_environments' => $second['program_environments'] + $first['program_environments'],
        ];
    }
}
