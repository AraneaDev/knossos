<?php

declare(strict_types=1);

namespace Knossos\Query\Verdict;

use Knossos\Runtime\Version;
use PDO;

/**
 * The findings each session began with, one row a session's start, the
 * newest {@see self::KEPT} of a project (as many as the pane remembers
 * sessions of).
 *
 * @phpstan-import-type Findings from VerdictComparison
 */
final readonly class SessionFindings
{
    public const KEPT = 50;

    /** @param PDO $pdo a migrated graph database */
    public function __construct(private PDO $pdo) {}

    /**
     * What the session that began at `$start` found, or null when nothing was
     * kept, it cannot be read, or another version of Knossos read it.
     *
     * @return array{scan_id: string, at: int, findings: Findings}|null
     */
    public function of(string $projectId, string $start): ?array
    {
        $statement = $this->pdo->prepare('SELECT scan_id, version, findings, created_at FROM session_findings WHERE project_id = ? AND start = ?');
        $statement->execute([$projectId, $start]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['version'] !== Version::CURRENT) {
            return null;
        }
        $json = @gzuncompress((string) $row['findings']);
        $findings = $json === false ? null : json_decode($json, true);
        if (!is_array($findings)) {
            return null;
        }

        /** @var Findings $findings */
        return ['scan_id' => (string) $row['scan_id'], 'at' => (int) $row['created_at'], 'findings' => $findings];
    }

    /**
     * Keep `$findings`, read from `$scanId`, as what the session that began at `$start` found, and drop the oldest past {@see self::KEPT}.
     *
     * @param Findings $findings
     */
    public function keep(string $projectId, string $start, string $scanId, array $findings, int $at): void
    {
        $insert = $this->pdo->prepare('INSERT INTO session_findings (project_id, start, scan_id, version, findings, created_at) VALUES (?, ?, ?, ?, ?, ?) '
            // The first to write a start is the one nearest to it; only findings another version kept give way.
            . 'ON CONFLICT (project_id, start) DO UPDATE SET scan_id = excluded.scan_id, version = excluded.version, findings = excluded.findings, created_at = excluded.created_at '
            . 'WHERE version <> excluded.version');
        foreach ([$projectId, $start, $scanId, Version::CURRENT] as $n => $value) {
            $insert->bindValue($n + 1, $value);
        }
        // Compressed bytes are no text: another reader of the file would refuse to decode them.
        $insert->bindValue(5, (string) gzcompress(json_encode($findings, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)), PDO::PARAM_LOB);
        $insert->bindValue(6, $at, PDO::PARAM_INT);
        $insert->execute();
        $this->pdo->prepare('DELETE FROM session_findings WHERE project_id = :project AND start NOT IN '
            . '(SELECT start FROM session_findings WHERE project_id = :project ORDER BY created_at DESC, start LIMIT ' . self::KEPT . ')')
            ->execute(['project' => $projectId]);
    }
}
