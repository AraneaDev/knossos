<?php

declare(strict_types=1);

namespace Knossos\Query;

use InvalidArgumentException;
use Knossos\Git\CouplingIndex;
use Knossos\Git\HistoryIndex;
use Knossos\Result\ResultEnvelope;
use Knossos\Scanner\Protocol\ConfidenceRank;
use Knossos\Store\SharedNodeKinds;
use PDO;
use RuntimeException;

/** One resolved file's co-edits, with placement constraints kept independent of Git. */
final readonly class ContextRelevance
{
    /**
     * @param array<string,array<string,mixed>> $pairs keyed by literal path, in coupling order
     * @param array<string,true> $excluded boundary ids that cannot depend on the seed
     */
    private function __construct(public array $pairs = [], public ?string $generation = null, public array $excluded = []) {}

    /**
     * Only a file mapped to an owned graph declaration is a seed. Without
     * access to policy configuration never use history to promote placement.
     * @param list<array<string,mixed>> $direct
     */
    public static function forTask(PDO $pdo, ?HistoryIndex $index, string $project, string $root, array $direct, RequestBudget $budget): self
    {
        $paths = array_unique(array_column($direct, 'relative_path'));
        if ($index === null || count($paths) !== 1 || $budget->stopReason() !== null) {
            return new self();
        }
        try {
            $policies = $index->placementPolicies($root);
            $excluded = $policies === [] ? [] : self::excluded($pdo, $project, $policies, array_column($direct, 'id'));
        } catch (RuntimeException|InvalidArgumentException) {
            return new self();
        }
        $history = self::read($index, $project, $root, $paths[0], $budget);
        return new self($history->pairs, $history->generation, $excluded);
    }

    /** Read one checked publication. Historical evidence has no effect on a graph verdict. */
    public static function read(?HistoryIndex $index, string $project, string $root, string $seed, RequestBudget $budget): self
    {
        if ($index === null || $budget->stopReason() !== null) {
            return new self();
        }
        $view = $index->status($project, $root, $budget, [$seed]);
        if ($view->state !== 'current') {
            return new self();
        }
        try {
            $days = $index->configuredDays($root);
        } catch (RuntimeException|InvalidArgumentException) {
            return new self();
        }
        $history = (new CouplingIndex())->related($view, $seed, $days, $budget);
        $pairs = [];
        foreach ($history['related'] as $row) {
            $pairs[$row['path']] = $row + [
                'seed_path' => $seed, 'covered_days' => $history['covered_days'], 'history_reasons' => $history['reasons'],
            ] + ($history['exclusions'] ?? []);
        }
        return new self($pairs, $pairs === [] ? null : $history['generation']);
    }

    /**
     * A placement implies a potential dependency on the seed. Conservatively
     * omit a boundary when a declared kind would be forbidden for any seed
     * component. This does not create an edge or report a violation.
     * @param list<array<string,mixed>> $policies
     * @param list<string> $nodes
     * @return array<string,true>
     */
    private static function excluded(PDO $pdo, string $project, array $policies, array $nodes): array
    {
        $rules = (new ArchitecturePolicyQueryService($pdo))->compilePolicies($project, ArchitecturePolicyQueryService::validatePolicies($policies));
        $statement = $pdo->prepare('SELECT node_id, boundary_id FROM boundary_memberships WHERE project_id = ? AND node_id IN (SELECT value FROM json_each(?)) ORDER BY node_id, boundary_id');
        $statement->execute([$project, json_encode($nodes, JSON_THROW_ON_ERROR)]);
        $memberships = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$node, $boundary]) {
            $memberships[$node][] = $boundary;
        }
        foreach ($rules as $rule) {
            $memberships[$rule['from_id']] = [$rule['from_id']];
        }
        $verdicts = new PolicyVerdicts($rules, $memberships, [], static fn(): array => []);
        $excluded = [];
        foreach ($rules as $rule) {
            $source = $rule['from_id'];
            foreach ($nodes as $node) {
                if ($verdicts->of($rule['edge_kinds'][0], $source, $node) !== []) {
                    $excluded[$source] = true;
                    break;
                }
            }
        }
        return $excluded;
    }

    /**
     * An inferred or overlapping boundary must not reintroduce a prohibited
     * member. Check full memberships even when the scoring sample was capped.
     * @param list<array<string,mixed>> $boundaries
     * @param array<string,list<array<string,mixed>>> $members
     * @param array<string,list<string>> $byNode
     * @return array{list<array<string,mixed>>,array<string,list<array<string,mixed>>>,array<string,list<string>>}
     */
    public function eligible(PDO $pdo, string $project, array $boundaries, array $members, array $byNode): array
    {
        $statement = $pdo->prepare('SELECT DISTINCT node_id FROM boundary_memberships WHERE project_id = ? AND node_id IN (SELECT value FROM json_each(?)) AND boundary_id IN (SELECT value FROM json_each(?))');
        $statement->execute([$project, json_encode(array_keys($byNode), JSON_THROW_ON_ERROR), json_encode(array_keys($this->excluded), JSON_THROW_ON_ERROR)]);
        $blocked = array_fill_keys($statement->fetchAll(PDO::FETCH_COLUMN), true);
        $excluded = $this->excluded;
        foreach ($members as $id => $rows) {
            $members[$id] = array_values(array_filter($rows, static fn(array $row): bool => !isset($blocked[$row['id']])));
            if ($members[$id] === []) {
                $excluded[$id] = true;
            }
        }
        $eligible = array_values(array_filter($boundaries, static fn(array $row): bool => !isset($excluded[$row['id']])));
        return [$eligible, $members, array_diff_key($byNode, $blocked)];
    }

    /**
     * Read declared files only for the members or observed impact rows being ranked.
     *
     * @param list<string> $nodeIds
     * @return array<string, string>
     */
    public static function paths(PDO $pdo, array $nodeIds): array
    {
        if ($nodeIds === []) {
            return [];
        }
        $statement = $pdo->prepare(
            'SELECT n.id, f.relative_path FROM nodes n INDEXED BY sqlite_autoindex_nodes_1 JOIN files f ON f.id = n.file_id ' .
            'WHERE n.id IN (SELECT value FROM json_each(?)) AND ' . SharedNodeKinds::ownedByFileSql('n.kind'),
        );
        $statement->execute([json_encode($nodeIds, JSON_THROW_ON_ERROR)]);

        return array_map(strval(...), $statement->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * Reorder the observed union only after the impact walks finish. Neither
     * historical suggestions nor their scores can change which nodes expand.
     */
    public function impact(PDO $pdo, ResultEnvelope $change): ResultEnvelope
    {
        $ranked = $change->ranked;
        $rows = $ranked['impacted_components'] ?? [];
        if ($rows === []) {
            return $change;
        }
        $paths = self::paths($pdo, array_column(array_column($rows, 'node'), 'id'));
        foreach ($rows as &$row) {
            $row['path'] = $paths[$row['node']['id']] ?? null;
            $row['reason_code'] = 'structural';
            $row += $this->pairs[$row['path']] ?? [];
        }
        unset($row);
        usort($rows, static fn(array $a, array $b): int => ($a['distance'] <=> $b['distance'])
            ?: (ConfidenceRank::rank($b['path_confidence']) <=> ConfidenceRank::rank($a['path_confidence']))
            ?: TestRelevance::pair($a, $b)
            ?: strcmp($a['node']['canonical_name'], $b['node']['canonical_name'])
            ?: strcmp($a['node']['id'], $b['node']['id']));
        $ranked['impacted_components'] = $rows;
        $data = $change->data;
        $data['impacted_components'] = array_slice($rows, 0, count($data['impacted_components']));
        return $change->withData($data, $ranked);
    }

    /**
     * History can only distinguish structural ties with a matching member.
     * The provider never receives historical signals or excluded candidates.
     * @param list<array<string,mixed>> $candidates
     * @param array<string,string> $paths
     */
    public function annotate(array &$candidates, array $paths): void
    {
        foreach ($candidates as &$candidate) {
            $best = null;
            foreach ($candidate['related_members'] as $member) {
                $path = $paths[$member['id']] ?? null;
                if (isset($this->pairs[$path]) && ($best === null || TestRelevance::pair($this->pairs[$path], $best) < 0)) {
                    $best = $this->pairs[$path];
                }
            }
            if ($best !== null) {
                $candidate += ['coupling_score' => $best['score']] + $best;
            }
        }
    }

    /**
     * Structural and semantic scores remain authoritative. Within equal
     * scores prefer stronger evidence before comparing co-edits.
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    public static function compare(array $a, array $b): int
    {
        return ($b['score'] <=> $a['score'])
            ?: (ConfidenceRank::rank($b['confidence']) <=> ConfidenceRank::rank($a['confidence']))
            ?: ($a['boundary']['source'] <=> $b['boundary']['source'])
            ?: TestRelevance::pair($a, $b)
            ?: ($a['boundary']['name'] <=> $b['boundary']['name'])
            ?: ($a['boundary']['id'] <=> $b['boundary']['id']);
    }
}
