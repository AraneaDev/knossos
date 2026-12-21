<?php

declare(strict_types=1);

namespace Knossos\Git;

use Closure;
use Knossos\Query\RequestBudget;
use PDO;
use RuntimeException;

/**
 * Coverage and a checked view of one published revision. A diagnostic
 * (including staged progress) never carries a reader or generation id.
 *
 * @phpstan-type Membership array{commit_id:string,timestamp:int,author_key:string,path:string,kind:string,from_path:?string}
 */
final readonly class HistoryGeneration
{
    /**
     * @param list<string> $reasons
     * @param array<string|int,true> $excluded
     * @param null|Closure(?RequestBudget):PDO $open revalidate before a new read
     */
    public function __construct(
        public string $state,
        public array $reasons = [],
        public ?string $id = null,
        public ?string $head = null,
        public ?int $cutoff = null,
        public int $offset = 0,
        private ?Closure $open = null,
        public array $excluded = [],
    ) {}

    /**
     * Stream by descending batch, then Git traversal position and literal
     * path. Pin the pointer and its rows in the same SQLite read transaction.
     *
     * @return iterable<Membership>
     */
    public function records(?RequestBudget $budget = null): iterable
    {
        foreach ($this->walk($budget) as $row) {
            if ($row['timestamp'] >= $this->cutoff) {
                yield $row;
            }
        }
    }

    /**
     * Include non-counting transitions between retained commits. Compacted
     * transitions have no Git identity, only a unique traversal position.
     * @return iterable<Membership>
     */
    private function walk(?RequestBudget $budget): iterable
    {
        if ($this->open === null || $this->id === null) {
            throw new RuntimeException('History unavailable.');
        }
        $db = ($this->open)($budget);
        $db->beginTransaction();
        try {
            $published = $db->query("SELECT * FROM generations WHERE slot='published'")->fetch(PDO::FETCH_ASSOC);
            if (!$published || $published['id'] !== $this->id) {
                throw new RuntimeException('History superseded.');
            }
            $rows = $db->prepare(<<<'SQL'
                SELECT coalesce(c.commit_id, c.batch || ':' || c.position) AS commit_id,
                       coalesce(c.timestamp, -1) AS timestamp, coalesce(c.author_key, '') AS author_key,
                       m.path, m.kind, m.from_path
                FROM commits c CROSS JOIN memberships m USING (batch, position)
                WHERE c.batch BETWEEN ? AND ? ORDER BY c.batch DESC, c.position, m.path
                SQL);
            $rows->execute([$published['first_batch'], $published['batch']]);
            while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                if ($budget?->spent()) {
                    throw new GitTimeout('History read timed out.');
                }
                yield $row;
            }
        } finally {
            $db->rollBack();
        }
    }

    /**
     * Walk current lifetimes backwards. Each name at a commit resolves to
     * its present spelling or a tombstone. Apply rename sources together
     * after the destinations, so a new file can reuse the old path.
     *
     * @return array{commits:int, counts:array<string|int,int>,authors:array<string|int,int>,latest:array<string|int,int>,limited:bool}
     */
    public function activity(int $since, ?RequestBudget $budget = null, int $maxCommits = PHP_INT_MAX): array
    {
        $limited = false;
        $authors = $latest = $names = $counts = $renames = $seen = [];
        $commit = null;
        $total = 0;
        $since = max($since, $this->cutoff ?? 0);
        foreach ($this->walk($budget) as $row) {
            if ($row['commit_id'] !== $commit) {
                foreach ($renames as $source => $destination) {
                    $names[$source] = $destination;
                }
                $renames = $seen = [];
                $commit = $row['commit_id'];
                if ($row['timestamp'] >= $since) {
                    if ($total === $maxCommits) {
                        $limited = true;
                        break;
                    }
                    ++$total;
                }
            }
            $path = $row['path'];
            $name = $names[$path] ?? $path;
            if ($row['kind'] === 'D') {
                $names[$path] = false;
                continue;
            }
            if ($name !== false && $row['timestamp'] >= $since && !isset($seen[$name])) {
                $counts[$name] = ($counts[$name] ?? 0) + 1;
                $authors[$name][$row['author_key']] = true;
                $latest[$name] = max($latest[$name] ?? $row['timestamp'], $row['timestamp']);
                $seen[$name] = true;
            }
            if ($row['from_path'] !== null) {
                // An edit on the other side of a merge can precede
                // the rename in Git's walk. Reconcile only an open source
                // lifetime. A newer add or deletion already closed it.
                $source = $row['from_path'];
                if (!isset($names[$source]) && isset($counts[$source])) {
                    if ($name !== false) {
                        $counts[$name] = ($counts[$name] ?? 0) + $counts[$source];
                        $authors[$name] = ($authors[$name] ?? []) + $authors[$source];
                        $latest[$name] = max($latest[$name] ?? $latest[$source], $latest[$source]);
                    }
                    unset($counts[$source], $authors[$source], $latest[$source]);
                }
                $renames[$source] = $name;
            }
            if (in_array($row['kind'], ['A', 'C', 'R'], true)) {
                $names[$path] = false;
            }
        }
        return ['commits' => $total, 'counts' => $counts, 'authors' => array_map('count', $authors), 'latest' => $latest, 'limited' => $limited];
    }
}
