<?php

declare(strict_types=1);

namespace Knossos\Query\Verdict;

use InvalidArgumentException;
use Knossos\Git\GitProcessRunnerInterface;
use Knossos\Query\PaneProject;
use Knossos\Query\QueryServices;
use Knossos\Query\UntestedQueryService;
use PDO;
use PDOException;

/**
 * What a session made worse and better: the findings of the graph now
 * against those kept when it began.
 *
 * The first call for a start keeps the findings and says nothing changed;
 * `began` is when that was, so a session older than the record says from
 * when it counts. The pane asks once as a session begins and again after a
 * turn that changed code, never while it draws.
 *
 * @phpstan-import-type Line from VerdictComparison
 */
final readonly class SessionVerdictService
{
    /** The most lines of each kind an answer lists; the totals count them all. */
    public const LISTED = 200;

    private const MARKS = ['intentional', 'false_positive', 'intended_length', 'confirmed_dead'];

    /** @param PDO $pdo a migrated graph database */
    public function __construct(private PDO $pdo, private ?QueryServices $services = null, private ?GitProcessRunnerInterface $runner = null) {}

    /**
     * The verdict on the session that began at `$start`.
     *
     * @param string $start the snapshot the session began at
     * @param string|null $rev the commit it began at, to know which functions changed; null leaves `untested` null
     * @return array<string, mixed>
     */
    public function verdict(string $path, string $start, ?string $rev = null): array
    {
        if (preg_match('/^[A-Za-z0-9_:.-]{1,128}$/D', $start) !== 1) {
            throw new InvalidArgumentException('Invalid --since.');
        }

        return PaneProject::answer($this->pdo, $path, self::envelope($start), fn(array $project, array $envelope): array => $this->read($project, $start, $rev) + $envelope);
    }

    /**
     * The findings kept for the start against those now, or, the first time, the ones now kept as its start.
     *
     * @param array{id: string, root: string, snapshot_id: string} $project
     * @return array<string, mixed>
     */
    private function read(array $project, string $start, ?string $rev): array
    {
        $id = (string) $project['id'];
        $root = (string) $project['root'];
        $services = $this->services ?? QueryServices::wire($this->pdo);
        $kept = new SessionFindings($this->pdo);
        $before = $kept->of($id, $start);
        $own = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();
        try {
            // Every list from one snapshot, whatever a scan publishes meanwhile.
            $scan = (string) $this->pdo->query('SELECT active_scan_id FROM projects WHERE id = ' . $this->pdo->quote($id))->fetchColumn();
            $base = ['status' => 'ok', 'project_root' => $root, 'project_id' => $id, 'snapshot_id' => $scan];
            if ($before !== null && $before['scan_id'] === $scan) {
                return $base + ['began' => $before['at']];
            }
            $now = (new FindingCollector($this->pdo, $services))->collect($id, $root);
            if ($before !== null) {
                return $base + ['began' => $before['at']] + $this->compared($id, $root, $before['findings'], $now, $rev);
            }
        } finally {
            if ($own) {
                $this->pdo->commit();
            }
        }
        $at = time();
        try {
            $kept->keep($id, $start, $scan, $now, $at);
        } catch (PDOException $busy) {
            return ['status' => 'error', 'reason' => $busy->getMessage()] + $base;
        }

        return $base + ['began' => $at];
    }

    /**
     * What changed between the two, the untested functions included.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $now
     * @return array<string, mixed>
     */
    private function compared(string $id, string $root, array $before, array $now, ?string $rev): array
    {
        $said = VerdictComparison::of($before, $now, $this->there($id), $this->marked($id));
        foreach ($said['reach'] as $i => $line) {
            $said['reach'][$i]['files'] = $this->dependentsOf($id, $line['name']);
        }
        $said['untested'] = $rev === null ? null : (new UntestedChanges($this->pdo, new UntestedQueryService($this->pdo), $this->runner))->since($id, $root, $rev);
        $totals = array_map(static fn(?array $lines): int => count($lines ?? []), $said);

        return array_map(static fn(?array $lines): ?array => $lines === null ? null : array_slice($lines, 0, self::LISTED), $said)
            + ['totals' => $totals, 'partial' => array_values(array_unique([...$before['partial'], ...$now['partial']]))];
    }

    /**
     * Every name the graph holds.
     *
     * @return array<string, true>
     */
    private function there(string $id): array
    {
        $statement = $this->pdo->prepare("SELECT canonical_name FROM nodes WHERE project_id = ? AND kind NOT LIKE 'external%'");
        $statement->execute([$id]);
        $there = [];
        while (($name = $statement->fetchColumn()) !== false) {
            $there[(string) $name] = true;
        }

        return $there;
    }

    /**
     * The components a person or a model marked as meant or as no finding.
     *
     * @return array<string, true>
     */
    private function marked(string $id): array
    {
        $statement = $this->pdo->prepare('SELECT DISTINCT canonical_name FROM annotations WHERE project_id = ? AND kind IN (' . implode(', ', array_fill(0, count(self::MARKS), '?')) . ')');
        $statement->execute([$id, ...self::MARKS]);

        return array_fill_keys(array_map(strval(...), $statement->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /**
     * The files that use a component, so the pane can tell whose change it was.
     *
     * @return list<string>
     */
    private function dependentsOf(string $id, string $name): array
    {
        $statement = $this->pdo->prepare('SELECT DISTINCT f.relative_path FROM nodes n JOIN edges e ON e.project_id = n.project_id AND e.target_id = n.id '
            . 'JOIN files f ON f.id = e.file_id WHERE n.project_id = ? AND n.canonical_name = ? AND e.file_id <> n.file_id ORDER BY f.relative_path LIMIT ' . self::LISTED);
        $statement->execute([$id, $name]);

        return array_map(strval(...), $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * The answer's shape before anything is known.
     *
     * @return array<string, mixed>
     */
    private static function envelope(string $start): array
    {
        return ['project_root' => null, 'project_id' => null, 'snapshot_id' => null, 'since' => $start, 'began' => null,
            'worse' => [], 'better' => [], 'reach' => [], 'untested' => null,
            'totals' => ['worse' => 0, 'better' => 0, 'reach' => 0, 'untested' => 0], 'partial' => []];
    }
}
