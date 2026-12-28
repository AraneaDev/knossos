<?php

declare(strict_types=1);

namespace Knossos\Mcp;

use Closure;
use Knossos\Query\RequestBudget;
use Knossos\Query\StalenessProbe;
use Knossos\Query\StalenessSnapshot;
use Knossos\Query\TestRelevance;
use Knossos\Result\BudgetedResult;
use Knossos\Result\ResultBudget;
use Knossos\Result\ResultEnvelope;

/**
 * Prepares a query result for an agent rather than a human.
 *
 * Three jobs, all about the caller's context budget and next move: trim evidence
 * to a preview in minimal and standard profiles, enforce the byte budget by
 * dropping list tails and *reporting* what was dropped, and attach staleness plus
 * suggested next steps so a caller can tell an incomplete answer from a complete
 * one. Silent truncation is the failure mode this exists to prevent.
 */
final readonly class ResultEnricher
{
    private const COMPACT_EVIDENCE = 3;
    /**
     * @param (Closure(ResultEnvelope): int)|null $measurer Encoded-size measurer.
     *        Injected only so a test can count sizing passes; production always
     *        passes null and uses the default, and the class stays final.
     */
    public function __construct(
        private StalenessProbe $probe,
        private NextStepPlanner $planner = new NextStepPlanner(),
        private ?Closure $measurer = null,
    ) {}

    /**
     * Trim, budget, and annotate a result for an agent rather than a human.
     *
     * $probed is a staleness verdict the caller already has for this project,
     * reused rather than re-derived. It is accepted only for an answer that
     * came out of the very scan the verdict was measured against, and the
     * caller withholds it whenever a rescan of its own has run in between,
     * because the answer has changed by then.
     *
     * Another scan can finish between probe and dispatch. Reuse requires
     * the same project and snapshot to avoid attributing drift to a newer graph.
     *
     * @param array<string, mixed>|null $effective Effective search arguments, including defaults, for the page digest.
     * @param array<string, mixed> $arguments Normalized originating scope for follow-up calls.
     */
    public function enrich(ResultEnvelope $envelope, string $toolName, string $profile, ?int $maxBytes = null, ?StalenessSnapshot $probed = null, array $arguments = [], ?RequestBudget $budget = null, ?array $effective = null): ResultEnvelope
    {
        $compact = LeanRows::wanted($toolName, $profile);
        if ($toolName === 'test_impact' && isset($envelope->ranked['test_files'])) {
            $envelope = TestRelevance::preview($envelope, $compact);
        }
        if ($compact) {
            $envelope = LeanRows::withoutRepeatedEvidence($envelope, $toolName);
        }
        $total = $envelope->evidenceTotal();
        $base = $compact ? $this->compact(
            $toolName === 'dependency_cycles' ? self::namedCycles($envelope) : $envelope,
            $profile === 'minimal' && $toolName === 'test_impact',
        ) : $envelope;
        $base = $compact ? LeanRows::apply($base, $toolName) : $base;

        if ($profile === 'minimal' && $toolName === 'inspect_component' && is_array($base->data['component'] ?? null)) {
            $data = $base->data;
            unset($data['component']['attributes']);
            $base = $base->withData($data);
        }

        $snapshot = $probed !== null
            && $probed->projectId === $envelope->projectId
            && $probed->activeScanId === $envelope->snapshotId
            ? $probed
            : ($budget?->spent()
                ? new StalenessSnapshot($envelope->projectId, ['state' => 'unverified', 'guidance' => 'The request deadline expired.'], $envelope->snapshotId)
                : $this->probe->snapshot($envelope->projectId, $budget));
        $staleness = $envelope->answer === null ? $snapshot->staleness : $snapshot->forScan($envelope->snapshotId);
        $steps = $this->planner->plan($toolName, $envelope->with(staleness: $staleness), $arguments);
        $enriched = $base->with(staleness: $staleness, nextSteps: $steps);

        if ($maxBytes !== null) {
            $enriched = $enriched->with(meta: ['evidence_total' => $total] + ($enriched->meta ?? []));
            $fit = fn(ResultEnvelope $input): ResultEnvelope => BudgetedResult::fit($input, $maxBytes, $profile, $budget, $toolName, $arguments, $this->measurer);
            $result = $fit($enriched);
            if ($envelope->answer === null || $envelope->snapshotId === '' || $budget?->spent() || $this->measurer !== null) {
                return $result;
            }
            $scope = $effective ?? $arguments;
            return $this->probe->continuations()->retain($toolName, $scope, $envelope, $enriched, $result, $fit, $maxBytes, $budget);
        }
        $format = new ResultBudget($profile, $total, $maxBytes, $budget, $this->measurer);
        return $format->fit($enriched, $toolName, $arguments);
    }

    /**
     * dependency_cycles in a preview: each cycle without the
     * relationships that close it and without its member ids, which the
     * members, identified by canonical name, already say. The full profile
     * keeps both.
     */
    private static function namedCycles(ResultEnvelope $envelope): ResultEnvelope
    {
        $cycles = $envelope->data['cycles'] ?? null;
        if (!is_array($cycles) || !array_is_list($cycles)) {
            return $envelope;
        }
        $data = $envelope->data;
        // A name can be shared by components in different cycles.
        $occurrences = [];
        foreach ($cycles as $cycle) {
            foreach ($cycle['members'] ?? [] as $member) {
                if (isset($member['canonical_name'])) {
                    $name = $member['canonical_name'];
                    $occurrences[$name] = ($occurrences[$name] ?? 0) + 1;
                }
            }
        }
        $data['cycles'] = array_map(static function (mixed $cycle) use ($occurrences): mixed {
            if (is_array($cycle)) {
                unset($cycle['relationships'], $cycle['member_ids']);
                // Unique canonical names stand alone. Collisions still need
                // the compressor's disambiguated keys and identity records.
                foreach ($cycle['members'] ?? [] as $index => $member) {
                    $name = $member['canonical_name'] ?? '';
                    if ($name !== '' && $occurrences[$name] === 1) {
                        $cycle['members'][$index] = $name;
                    }
                }
            }

            return $cycle;
        }, $cycles);

        return $envelope->withData($data);
    }

    /** Trim evidence to a preview, which is the default because full evidence rarely fits a context budget. */

    private function compact(ResultEnvelope $envelope, bool $minimalTests): ResultEnvelope
    {
        $data = $envelope->data;
        if (isset($data['context']['sections'])) {
            return $envelope;
        }
        unset($data['sarif']);
        [$data, $legend] = BoundaryLegend::compress($data);
        if ($legend !== []) {
            $data['boundary_legend'] = $legend;
        }
        [$data, $components, $idToName] = ComponentLegend::compressWithIndex($data);
        if (isset($envelope->data['sarif'])) {
            $data['sarif'] = $envelope->data['sarif'];
        }
        if ($components !== []) {
            $data['component_legend'] = $components;
        }
        if (isset($data['usages']) && is_array($data['usages']) && array_is_list($data['usages'])) {
            $data['usages'] = array_map(self::slimUsage(...), $data['usages']);
        }
        $evidence = array_slice($envelope->evidence, 0, self::COMPACT_EVIDENCE);
        if ($idToName !== []) {
            $evidence = self::rewriteEvidenceIds($evidence, $idToName);
        }
        $warnings = $envelope->warnings;
        $summary = $envelope->searchSummary ?? $envelope->summary;
        if ($minimalTests && isset($envelope->bounds['test_files_found'])) {
            unset($data['bounds']); // The envelope already carries these limits.
            if (($warnings[0] ?? null) === TestRelevance::LIMITATION) {
                $warnings[0] = 'Static lower bound. Fixtures, globs and data-driven tests can be missed.';
            }
            if ($envelope->answer?->state !== 'inconclusive') {
                $summary = sprintf('Observed %d test files and %d wiring-only tests.', $envelope->bounds['test_files_found'], $envelope->bounds['test_files_via_wiring_found']);
            }
        }
        return new ResultEnvelope(
            $envelope->projectId,
            $envelope->snapshotId,
            $summary,
            $data,
            $evidence,
            $warnings,
            $envelope->truncated,
            $envelope->staleness,
            $envelope->nextSteps,
            $envelope->meta,
            answer: $envelope->answer,
            presentation: $envelope->presentation,
            bounds: $envelope->bounds,
        );
    }

    /**
     * A usage row as a compact answer needs it: where, what kind, how sure,
     * and whether it is test code. The edge id, the origin and an empty
     * attribute list are bookkeeping a reader of the list rarely uses, and on
     * a symbol used a hundred times they are most of the answer. `full`
     * keeps them, and the evidence entries keep each edge id.
     *
     * @param mixed $usage
     * @return mixed
     */
    private static function slimUsage(mixed $usage): mixed
    {
        if (!is_array($usage)) {
            return $usage;
        }
        unset($usage['edge_id'], $usage['origin']);
        if (($usage['attributes'] ?? null) === []) {
            unset($usage['attributes']);
        }

        return $usage;
    }

    /**
     * A node hoisted into component_legend leaves no id in $data, so an
     * evidence entry's `*_id` reference (impact_analysis's dependant_id,
     * find_component's component_id) gets the node's legend key added beside
     * it under a de-`_id`'d key (dependant_id -> dependant). The id itself
     * stays: a name alone cannot address a component whose name another
     * component shares, and replacing the id with the name lost exactly that.
     * Keys whose value is not a hoisted node (boundary_id, edge_id) are left
     * as they are.
     *
     * @param list<array<string, mixed>> $evidence
     * @param array<string, string> $idToName
     * @return list<array<string, mixed>>
     */
    private static function rewriteEvidenceIds(array $evidence, array $idToName): array
    {
        return array_map(static function (array $entry) use ($idToName): array {
            $rewritten = [];
            foreach ($entry as $key => $value) {
                $rewritten[$key] = $value;
                if (is_string($key) && str_ends_with($key, '_id') && is_string($value) && isset($idToName[$value])) {
                    $rewritten[substr($key, 0, -3)] = $idToName[$value];
                }
            }
            return $rewritten;
        }, $evidence);
    }
}
