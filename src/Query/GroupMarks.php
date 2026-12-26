<?php

declare(strict_types=1);

namespace Knossos\Query;

use InvalidArgumentException;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use Knossos\Store\SqliteTransactions;
use PDO;

/**
 * One verdict on several components: the same mark and reason on each, all
 * of them or none. It is how an answer about a whole list is kept once the
 * person agreed with it.
 */
final readonly class GroupMarks
{
    /** The most components one verdict covers. */
    public const MOST = 50;

    private const KINDS = ['false_positive', 'intentional', 'intended_length'];

    /** @param PDO $pdo a migrated graph database */
    public function __construct(private PDO $pdo, private AnnotationService $annotations) {}

    /**
     * Marks each of `$components`, previewing unless executing. A name the
     * graph does not hold, or a mark whose other text this would replace,
     * refuses the group.
     *
     * @param list<string> $components
     */
    public function mark(string $projectId, array $components, string $kind, string $value, bool $execute): ResultEnvelope
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('also takes kind false_positive, intentional or intended_length: a note is about one component.');
        }
        $check = fn(): array => $this->checked($projectId, $components, $kind, $value);
        // Checked under the write lock, so what another session stores meanwhile cannot split the group.
        [$scan, $names, $warnings] = !$execute ? $check() : (new SqliteTransactions($this->pdo))->run(function () use ($check, $projectId, $kind, $value): array {
            $checked = $check();
            foreach ($checked[1] as $name) {
                $this->annotations->upsertAnnotation($projectId, $name, $kind, $value, execute: true);
            }

            return $checked;
        });
        $count = count($names) === 1 ? '1 component' : count($names) . ' components';

        return ResultFactory::operation(
            $projectId,
            $scan,
            sprintf($execute ? 'Marked %s %s: %s.' : 'Preview only, nothing written: would mark %s %s: %s; pass execute to write it.', $count, $kind, implode(', ', $names)),
            ['components' => $names, 'kind' => $kind, 'action' => 'upsert', 'executed' => $execute, 'value' => $value],
            [],
            $execute ? $warnings : [...$warnings, 'Set execute=true to apply the change.'],
        );
    }

    /**
     * The group's scan, the full names to mark, each once, and what to say
     * about them; throws on the first that cannot be marked.
     *
     * @param list<string> $components
     * @return array{?string, list<string>, list<string>}
     */
    private function checked(string $projectId, array $components, string $kind, string $value): array
    {
        $scan = null;
        $names = [];
        $warnings = [];
        $held = $this->pdo->prepare('SELECT 1 FROM nodes WHERE project_id = ? AND canonical_name = ? LIMIT 1');
        $dead = $this->pdo->prepare("SELECT 1 FROM annotations WHERE project_id = ? AND canonical_name = ? AND kind = 'confirmed_dead' AND author = 'user'");
        foreach ($components as $component) {
            $preview = $this->annotations->upsertAnnotation($projectId, $component, $kind, $value);
            $scan = $preview->snapshotId;
            $name = (string) $preview->data['component'];
            // The last warning only says how to execute, which the group says itself.
            $said = array_slice($preview->warnings, 0, -1);
            $held->execute([$projectId, $name]);
            if ($held->fetchColumn() === false) {
                throw new InvalidArgumentException(trim(sprintf('Nothing written: %s is not in the graph. %s', $component, strstr(implode(' ', $said), 'Did you mean') ?: '')));
            }
            $previous = trim((string) ($preview->data['previous']['value'] ?? ''));
            if ($previous !== '' && !str_contains($value, $previous)) {
                throw new InvalidArgumentException(sprintf('Nothing written: %s already has this mark with another reason; annotate it on its own.', $name));
            }
            if (isset($names[$name])) {
                continue;
            }
            $names[$name] = $name;
            array_push($warnings, ...$said);
            $dead->execute([$projectId, $name]);
            if ($kind !== 'intended_length' && $dead->fetchColumn() !== false) {
                $warnings[] = sprintf('%s stays listed: a person confirmed it dead, and that mark wins.', $name);
            }
        }

        return [$scan, array_values($names), $warnings];
    }
}
