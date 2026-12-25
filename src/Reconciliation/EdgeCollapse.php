<?php

declare(strict_types=1);

namespace Knossos\Reconciliation;

use Knossos\Scanner\Protocol\ConfidenceRank;
use Knossos\Scanner\Protocol\EdgeFact;
use Knossos\Scanner\Protocol\ErasedTypeEdge;
use Knossos\Store\StableId;

/**
 * Collapses the resolved edges of a scan into one edge per kind, source,
 * target and owner (and per `prefix` for `mounts`, per `access` for an edge that
 * reads or writes a property), the rule workers rely on when they report one
 * fact per site. The access is part of such an edge's stable id too.
 *
 * The surest occurrence wins: the higher confidence, then a non-speculative
 * occurrence over a speculative one, then the earliest evidence. Attributes are
 * the union of every occurrence, the winner's value standing on a conflicting
 * key; `speculative` is the winner's alone, since a confirmed site confirms the
 * edge. For an {@see ErasedTypeEdge} kind, when any occurrence carries
 * `type_only`, `type_only_variants` lists every value seen (a missing marker is
 * `false`), so one runtime import keeps the dependency real. `deferred` stays
 * only when every occurrence carries it
 * ({@see \Knossos\Scanner\Protocol\DeferredImportEdge}), so one module-level
 * import keeps the dependency a load-time one. The edge's
 * evidence is the winner's span (path, start line, end line), so the line
 * points at the site that earned the confidence, and its stable id hashes that
 * evidence.
 */
final class EdgeCollapse
{
    /** @var array<string, EdgeOccurrence|non-empty-list<EdgeOccurrence>> */
    private array $groups = [];

    /** @param array<string, string> $fileIds relative path => file id */
    public function __construct(
        private readonly string $projectId,
        private readonly array $fileIds,
    ) {}

    /** Record one resolved occurrence of an edge. */
    public function add(EdgeFact $edge, string $sourceId, string $targetId, string $owner): void
    {
        // A file component's edges point back into a file no worker scans, which has no file row.
        if (!isset($this->fileIds[$edge->evidence->relativePath]) && $owner !== NamedFiles::OWNER) {
            throw new ReconciliationException(sprintf(
                'Edge evidence file was not discovered: %s',
                $edge->evidence->relativePath,
            ));
        }
        $prefix = $edge->kind === 'mounts' ? json_encode($edge->attributes['prefix'] ?? null, JSON_THROW_ON_ERROR) : '';
        $key = implode("\0", [$edge->kind, $sourceId, $targetId, $owner, $prefix, self::access($edge)]);
        // Most groups contain a single site. Allocate a list only when a second site arrives.
        $site = new EdgeOccurrence($edge, $sourceId, $targetId, $owner);
        if (!isset($this->groups[$key])) {
            $this->groups[$key] = $site;
        } elseif ($this->groups[$key] instanceof EdgeOccurrence) {
            $this->groups[$key] = [$this->groups[$key], $site];
        } else {
            $this->groups[$key][] = $site;
        }
    }

    /**
     * One record per collapsed edge, keyed by its stable id.
     *
     * @return array<string, array<string, mixed>>
     */
    public function records(): array
    {
        $records = [];
        foreach ($this->groups as $occurrences) {
            $record = $this->collapse($occurrences instanceof EdgeOccurrence ? [$occurrences] : $occurrences);
            $records[$record['id']] = $record;
        }

        return $records;
    }

    /**
     * The one record a group of occurrences becomes.
     *
     * @param non-empty-list<EdgeOccurrence> $occurrences
     * @return array<string, mixed>
     */
    private function collapse(array $occurrences): array
    {
        $winner = $occurrences[0];
        foreach ($occurrences as $occurrence) {
            if (self::compareStrength($occurrence->edge, $winner->edge) > 0) {
                $winner = $occurrence;
            }
        }
        $edge = $winner->edge;
        $evidence = $edge->evidence;
        $evidenceKey = sprintf('%s:%d:%d:%s', $evidence->relativePath, $evidence->startLine, $evidence->endLine, $winner->owner);
        // A read and a write of one property on one line are two edges with the same span: the access
        // keeps their ids apart. Without one, the key, and so every other edge's id, is as it was.
        $access = self::access($edge);
        if ($access !== '') {
            $evidenceKey .= ':' . $access;
        }
        $id = StableId::edge($this->projectId, $edge->kind, $winner->source, $winner->target, $evidenceKey);

        return [
            'id' => $id,
            'kind' => $edge->kind,
            'source_id' => $winner->source,
            'target_id' => $winner->target,
            'file_id' => $this->fileIds[$evidence->relativePath] ?? null,
            'start_line' => $evidence->startLine,
            'end_line' => $evidence->endLine,
            'origin' => $edge->origin->value,
            'confidence' => $edge->confidence->value,
            'attributes' => self::attributes($edge, array_map(static fn(EdgeOccurrence $occurrence): EdgeFact => $occurrence->edge, $occurrences)),
            'owner_key' => $winner->owner,
        ];
    }

    /**
     * The union of every occurrence's attributes, the winner's value standing on a conflict.
     *
     * @param non-empty-list<EdgeFact> $edges
     * @return array<string, mixed>
     */
    private static function attributes(EdgeFact $winner, array $edges): array
    {
        $attributes = $winner->attributes;
        $typed = false;
        $variants = [];
        foreach ($edges as $edge) {
            $attributes += $edge->attributes;
            $typed = $typed || array_key_exists('type_only', $edge->attributes);
            $variants[] = ($edge->attributes['type_only'] ?? false) === true;
            foreach (is_array($edge->attributes['type_only_variants'] ?? null) ? $edge->attributes['type_only_variants'] : [] as $variant) {
                $variants[] = $variant === true;
            }
        }
        // Each says what an edge is only while every occurrence says so.
        foreach ($edges as $edge) {
            foreach (['deferred', 'name_string'] as $mark) {
                if (($edge->attributes[$mark] ?? false) !== true) {
                    unset($attributes[$mark]);
                }
            }
        }
        if (array_key_exists('speculative', $winner->attributes)) {
            $attributes['speculative'] = $winner->attributes['speculative'];
        } else {
            unset($attributes['speculative']);
        }
        if (count($edges) > 1 && $typed && in_array($winner->kind, ErasedTypeEdge::KINDS, true)) {
            $variants = array_values(array_unique($variants));
            sort($variants);
            $attributes['type_only_variants'] = $variants;
        }

        unset($attributes['_call_end'], $attributes['_call_sites'], $attributes['_call_inferred']);
        if (in_array($winner->kind, ['calls', 'constructs'], true) && (count($edges) > 1 || isset($winner->attributes['_call_inferred']))) {
            $sites = self::callSites($winner, $edges);
            if ($sites !== []) {
                $attributes['_call_sites'] = $sites;
            }
        }

        return $attributes;
    }

    /**
     * Preserve byte-addressable call sites without multiplying graph edges.
     * A leading null offset holds the strongest unlocated observation.
     * It can establish the relationship when no located site passes the
     * filter, but cannot establish an additional distinct invocation.
     * @param list<EdgeFact> $edges
     * @return list<array{int,int,string,int|null,4?:array<mixed>}>
     */
    private static function callSites(EdgeFact $winner, array $edges): array
    {
        $sites = [];
        $unlocated = null;
        foreach ($edges as $edge) {
            $end = $edge->attributes['_call_end'] ?? null;
            if ($edge->evidence->relativePath !== $winner->evidence->relativePath) {
                continue;
            }
            if (!is_int($end) || $end < 0) {
                if ($unlocated === null || self::compareStrength($edge, $unlocated) > 0) {
                    $unlocated = $edge;
                }
                continue;
            }
            if (!isset($sites[$end]) || self::compareStrength($edge, $sites[$end]) > 0) {
                $sites[$end] = $edge;
            }
        }
        if ($sites === [] && !isset($unlocated->attributes['_call_inferred'])) {
            return [];
        }
        if ($unlocated !== null) {
            $sites[-1] = $unlocated;
        }
        if (count($sites) === 1 && $unlocated === null) {
            return [];
        }
        ksort($sites, SORT_NUMERIC);
        $rows = [];
        foreach ($sites as $end => $site) {
            $attributes = $site->attributes;
            if (($attributes['_call_inferred'] ?? false) === true) {
                $attributes['inferred_from'] = 'builder';
            }
            unset($attributes['_call_end'], $attributes['_call_sites'], $attributes['_call_inferred']);
            $rows[] = [$site->evidence->startLine, $site->evidence->endLine, $site->confidence->value, $end === -1 ? null : $end, ...($attributes === [] ? [] : [$attributes])];
        }
        return $rows;
    }

    /** Positive when `$a` is the surer occurrence: confidence, then not speculative, then earlier evidence. */
    private static function compareStrength(EdgeFact $a, EdgeFact $b): int
    {
        return [ConfidenceRank::NAMES[$a->confidence->value], !self::speculative($a)]
            <=> [ConfidenceRank::NAMES[$b->confidence->value], !self::speculative($b)]
            ?: self::compareEvidence($b, $a);
    }

    /** Orders two occurrences by their evidence: path, start line, end line. */
    private static function compareEvidence(EdgeFact $a, EdgeFact $b): int
    {
        return strcmp($a->evidence->relativePath, $b->evidence->relativePath)
            ?: [$a->evidence->startLine, $a->evidence->endLine] <=> [$b->evidence->startLine, $b->evidence->endLine];
    }

    /** How the edge accesses a property (`read`, `write`, `read_write`), empty for any other edge. */
    private static function access(EdgeFact $edge): string
    {
        return is_string($edge->attributes['access'] ?? null) ? $edge->attributes['access'] : '';
    }

    /** Whether a worker marked the occurrence speculative. */
    private static function speculative(EdgeFact $edge): bool
    {
        return ($edge->attributes['speculative'] ?? false) === true;
    }
}
