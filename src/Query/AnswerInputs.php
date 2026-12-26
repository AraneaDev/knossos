<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use Knossos\Configuration\ProjectConfigurationLoader;
use Knossos\Runtime\Version;
use PDO;

/**
 * What a whole-project answer depends on beside the question, as one digest:
 * while it is the same, computing the answer again gives the same answer.
 *
 * That is the active scan, the project's root, its marks and notes, how many
 * snapshots it retains, the files read from its root when a question is
 * asked, the Git history the caller ranks with, and the Knossos version.
 */
final readonly class AnswerInputs
{
    /** Files in the project's root that are read when a question is asked, not when the project is scanned. */
    private const FILES = ['knossos.json', 'knossos.jsonc', ProjectConfigurationLoader::BUDGETS_FILE];

    /**
     * @param PDO $pdo a migrated graph database
     * @param Closure(string, string): ?string|null $history names the history an answer ranks with, given the
     *   project and its root; null, or a null name, when it ranks without
     */
    public function __construct(private PDO $pdo, private ?Closure $history = null, private string $version = Version::CURRENT) {}

    /** The digest now; null when the project has no active scan or an input cannot be read. */
    public function stamp(string $projectId): ?string
    {
        $project = $this->pdo->prepare('SELECT active_scan_id, root_realpath, (SELECT COUNT(*) FROM scan_snapshots s WHERE s.project_id = p.id) AS snapshots FROM projects p WHERE p.id = ?');
        $project->execute([$projectId]);
        $row = $project->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['active_scan_id'] === null) {
            return null;
        }
        $root = (string) $row['root_realpath'];
        $files = [];
        foreach (self::FILES as $name) {
            $path = $root . '/' . $name;
            $files[$name] = is_file($path) ? @hash_file('sha256', $path) : null;
            if ($files[$name] === false) {
                return null;
            }
        }
        $notes = $this->pdo->prepare('SELECT canonical_name, kind, value, author, updated_at, basis_json FROM annotations WHERE project_id = ? ORDER BY canonical_name, kind, author');
        $notes->execute([$projectId]);
        $history = $this->history === null ? null : ($this->history)($projectId, $root);

        return hash('sha256', serialize([$this->version, array_values($row), $files, $notes->fetchAll(PDO::FETCH_NUM), $history]));
    }
}
