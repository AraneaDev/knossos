<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Git\HistoryIndex;
use Knossos\Scanner\Protocol\ConfidenceRank;
use Knossos\Store\ProjectRepository;
use Knossos\Store\SharedNodeKinds;
use PDO;

/** Expand call sites only for usage listings. Filtering and totals use the same observations. */
final readonly class UsageRanking
{
    /** Null for an ordinary edge. A tuple describes a single call in a collapsed group. */
    private const SITES = " LEFT JOIN json_each(e.attributes_json, '$._call_sites') site ON true ";
    public const CONFIDENCE = "COALESCE(json_extract(site.value, '$[2]'), e.confidence)";

    private string $unlocated;
    private string $siteFilter;

    public function __construct(private PDO $pdo, private ?HistoryIndex $history, private ?RequestBudget $budget, string $minimum)
    {
        $rank = ConfidenceRank::rank($minimum);
        $first = ConfidenceRank::of("json_extract(e.attributes_json, '$._call_sites[0][2]')");
        $this->unlocated = "(json_type(e.attributes_json, '$._call_sites[0][3]') = 'null' AND $first >= $rank)";
        // Only the leading null tuple needs a sibling check. If any located
        // observation passes the same filter, it takes precedence for counting.
        $other = ConfidenceRank::of("json_extract(other.value, '$[2]')");
        $this->siteFilter = " AND (site.key IS NULL OR site.key <> 0 OR json_extract(site.value, '$[3]') IS NOT NULL " .
            "OR NOT EXISTS (SELECT 1 FROM json_each(e.attributes_json, '$._call_sites') other WHERE other.key > 0 AND $other >= $rank))";
    }

    /**
     * Strict redaction removes site lists, including those outside the visible page.
     * @param list<string> $kinds
     */
    public function missingSiteIdentity(string $project, array $kinds): bool
    {
        return array_intersect(['calls', 'constructs'], $kinds) !== [] && (new ProjectRepository($this->pdo))->isStrictBundle($project);
    }

    /**
     * Resolve only the declared file. Shared external symbols can be filed
     * under their first caller and cannot serve as seeds.
     */
    public function seed(string $project, string $root, string $target): ?ContextRelevance
    {
        if ($this->history === null) {
            return null;
        }
        $query = $this->pdo->prepare('SELECT f.relative_path FROM nodes n JOIN files f ON f.id = n.file_id WHERE n.project_id = ? AND n.id = ? AND ' . SharedNodeKinds::ownedByFileSql('n.kind'));
        $query->execute([$project, $target]);
        $path = $query->fetchColumn();
        return is_string($path) ? ContextRelevance::read($this->history, $project, $root, $path, $this->budget ?? RequestBudget::start(1000, static fn(): int => hrtime(true))) : null;
    }

    /**
     * Strength and direct dispatch precede the co-edit rank, then stable
     * path, span and edge identity. A unique path map cannot multiply sites.
     * @param list<string> $parameters
     * @param array<string,string> $supertypes
     * @return list<array<string,mixed>>
     */
    public function rows(?ContextRelevance $context, string $target, string $test, string $where, array $parameters, array $supertypes, int $limit): array
    {
        $path = EdgeEvidencePath::sql();
        $rank = ConfidenceRank::of(self::CONFIDENCE);
        $statement = $this->pdo->prepare(
            'WITH history AS MATERIALIZED (SELECT key AS position, value AS path FROM json_each(?)) ' .
            'SELECT e.id AS edge_id, e.kind, ' . self::CONFIDENCE . ' AS confidence, e.origin, ' .
            "CASE WHEN site.value IS NULL THEN e.attributes_json ELSE COALESCE(json_extract(site.value, '$[4]'), '{}') END AS attributes_json, " .
            "COALESCE(json_extract(site.value, '$[0]'), e.start_line) AS start_line, COALESCE(json_extract(site.value, '$[1]'), e.end_line) AS end_line, " .
            "$this->unlocated AS unlocated, " .
            "json_extract(site.value, '$[3]') AS call_end, e.target_id, $path AS relative_path, " .
            's.id AS source_id, s.kind AS source_kind, s.canonical_name AS source_canonical, s.display_name AS source_display, ' .
            $test . ' AS in_test FROM edges e JOIN nodes s ON s.id = e.source_id LEFT JOIN files f ON f.id = e.file_id ' .
            "LEFT JOIN history h ON h.path = $path " . self::SITES . $where . $this->siteFilter .
            " ORDER BY min($rank, CASE WHEN e.target_id = ? THEN 3 ELSE 2 END) DESC, e.target_id = ? DESC, " .
            'h.position IS NULL, h.position, relative_path, start_line, call_end, e.id LIMIT ?',
        );
        $paths = array_column($context->pairs ?? [], 'path');
        $statement->execute([json_encode($paths, JSON_THROW_ON_ERROR), ReportableComponent::TEST_ROLE, ...$parameters, $target, $target, $limit + 1]);
        $observed = [];
        foreach ($statement as $row) {
            $super = $supertypes[$row['target_id']] ?? null;
            if ($super !== null) {
                $row['via_supertype'] = $super;
                if ($row['confidence'] === 'certain') {
                    $row['confidence'] = 'probable';
                }
            }
            $row['reason_code'] = $super === null ? 'direct_reference' : 'via_supertype';
            if ($row['unlocated'] && $row['call_end'] === null) {
                $attributes = json_decode($row['attributes_json'], true, flags: JSON_THROW_ON_ERROR);
                $row['reason_code'] = ($attributes['inferred_from'] ?? null) === 'builder' ? 'inferred_call' : 'unlocated_call';
            }
            $row['occurrence_id'] = $row['edge_id'] . ($row['call_end'] === null ? '' : ':' . $row['call_end']);
            $observed[] = $row + ($context->pairs[$row['relative_path']] ?? []);
        }
        return $observed;
    }

    /**
     * Count beyond the observed overflow only when necessary.
     * @param list<string> $parameters
     * @return array{int,int,bool}
     */
    public function totals(string $test, string $where, array $parameters): array
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*), COALESCE(SUM(CASE WHEN ' . $test . ' THEN 0 ELSE 1 END), 0), MAX(' . $this->unlocated . ') ' .
            'FROM edges e JOIN nodes s ON s.id = e.source_id ' . self::SITES . $where . $this->siteFilter,
        );
        $statement->execute([ReportableComponent::TEST_ROLE, ...$parameters]);
        [$matched, $outside, $unlocated] = $statement->fetch(PDO::FETCH_NUM);
        return [(int) $matched, (int) $outside, (bool) $unlocated];
    }
}
