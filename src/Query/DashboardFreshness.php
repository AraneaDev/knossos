<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use Knossos\Query\Drift\DriftCounts;
use PDO;

/**
 * The `freshness` of a dashboard: how old the project's active snapshot is
 * and which files drifted since, asked of the working tree as it is now.
 */
final class DashboardFreshness
{
    /**
     * How old the active snapshot is and what drifted since.
     *
     * @param Closure(list<string>): array<string, string|null> $boundariesOf the boundary label of each path that has one
     *
     * @return array<string, mixed>
     */
    public static function now(PDO $pdo, string $projectId, Closure $boundariesOf, string $snapshotId = ''): array
    {
        $staleness = (new StalenessProbe($pdo))->snapshot($projectId);
        $probe = $staleness->forScan($snapshotId) ?? [];
        $drift = $snapshotId === '' || $snapshotId === $staleness->activeScanId ? $staleness->drift : null;

        return [
            'state' => (string) ($probe['state'] ?? 'missing'),
            'age_seconds' => isset($probe['age_seconds']) ? (int) $probe['age_seconds'] : null,
            'drift_files' => (int) ($probe['changed_files_since'] ?? 0)
                + (int) ($probe['added_files_since'] ?? 0)
                + (int) ($probe['deleted_files_since'] ?? 0),
        ] + (($probe['added_files_truncated'] ?? false) ? ['added_files_lower_bound' => true] : []) + self::drifted($drift, $boundariesOf);
    }

    /**
     * Which files drifted since the snapshot: `drifted` the first few the
     * drift oracle named, by path, each with how it drifted and its own
     * boundary label (null for a file without one, such as one the graph
     * does not hold yet), and
     * `drifted_truncated` when the oracle counted more than it named or
     * stopped counting additions, so the list is not all of them.
     *
     * @param Closure(list<string>): array<string, string|null> $boundariesOf
     *
     * @return array{drifted: list<array{path: string, change: string, boundary: string|null}>, drifted_truncated: bool}
     */
    private static function drifted(?DriftCounts $drift, Closure $boundariesOf): array
    {
        $named = $drift === null ? [] : $drift->paths;
        usort($named, static fn(array $a, array $b): int => $a['path'] <=> $b['path']);
        $boundaries = $named === [] ? [] : $boundariesOf(array_column($named, 'path'));

        return [
            'drifted' => array_map(static fn(array $p): array => $p + ['boundary' => $boundaries[$p['path']] ?? null], $named),
            'drifted_truncated' => $drift !== null && ($drift->additionsTruncated || $drift->total() > count($named)),
        ];
    }
}
