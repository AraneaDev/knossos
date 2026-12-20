<?php

declare(strict_types=1);

namespace Knossos\Mcp;

use Closure;
use Knossos\Query\RequestBudget;
use Knossos\Query\StalenessProbe;
use Knossos\Query\StalenessSnapshot;
use Knossos\Result\ResultEnvelope;

/**
 * Prepares a query result for an agent rather than a human.
 *
 * Three jobs, all about the caller's context budget and next move: trim evidence
 * to a preview unless full verbosity was asked for, enforce the byte budget by
 * dropping list tails and *reporting* what was dropped, and attach staleness plus
 * suggested next steps so a caller can tell an incomplete answer from a complete
 * one. Silent truncation is the failure mode this exists to prevent.
 */
final readonly class ResultEnricher
{
    private const COMPACT_EVIDENCE = 3;
    private const PATH_WARNING = 'Some unresolved paths were omitted to fit max_chars. Retry with the input files in smaller batches to see each path.';
    /** Reserved key under which the evidence list joins the victim walk; NUL keeps it clear of real data keys. */
    private const EVIDENCE_KEY = "\0evidence";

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

    /** The encoded size of a candidate envelope, through the injected measurer when one was given. */
    private function measure(ResultEnvelope $candidate): int
    {
        return $this->measurer === null
            ? strlen(json_encode($candidate->jsonSerialize(), JsonRpc::WIRE_FLAGS))
            : ($this->measurer)($candidate);
    }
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
     * @param array<string, mixed> $arguments Normalized originating scope for follow-up calls.
     */
    public function enrich(ResultEnvelope $envelope, string $toolName, string $verbosity, ?int $maxChars = null, ?StalenessSnapshot $probed = null, array $arguments = [], ?RequestBudget $budget = null): ResultEnvelope
    {
        $total = $envelope->evidenceTotal();
        $base = $verbosity === 'compact' ? $this->compact($toolName === 'dependency_cycles' ? self::namedCycles($envelope) : $envelope) : $envelope;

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

        $dropped = [];
        $trimmedLists = [];
        $met = true;
        $data = $enriched->data;
        $evidence = $enriched->evidence;
        if ($maxChars !== null) {
            $checkedActions = false;
            while (true) {
                $expired = $budget?->remainingMs() === 0;
                if ($expired && $enriched->nextSteps === []) {
                    $met = false;
                    break;
                }
                self::resumeAfterTrim($data, array_keys($trimmedLists));
                $size = $this->measure($this->candidate($enriched, $data, $evidence, $verbosity, $total, $dropped, $maxChars));
                if ($size <= $maxChars) {
                    $met = true;
                    break;
                }
                if ($expired) {
                    [$enriched, $saved] = self::compactActions($enriched, $toolName, $size - $maxChars);
                    $met = $size - $saved <= $maxChars;
                    if (!$met && !empty($data['unresolved_files'])) {
                        $enriched = self::compactPaths($enriched, $data, $dropped);
                        $met = $this->measure($this->candidate($enriched, $data, $evidence, $verbosity, $total, $dropped, $maxChars)) <= $maxChars;
                    }
                    break;
                }
                if (isset($data['sarif'])) {
                    unset($data['sarif']);
                    $command = sprintf(
                        'knossos quality-gate %s %s --budgets=budgets.json%s --sarif --json',
                        escapeshellarg($enriched->projectId),
                        escapeshellarg($data['baseline_snapshot']),
                        empty($arguments['policies']) ? '' : ' --policies=policies.json',
                    );
                    $why = 'SARIF omitted to fit max_chars. Save the original budgets and any policies as JSON and run this command with authorized project access.';
                    $enriched = $enriched->with(nextSteps: [['shell' => $command, 'why' => $why]], meta: ['omitted_artifacts' => ['sarif']])->withWarnings([$why]);
                    continue;
                }
                $victim = self::findVictim($data, $evidence);
                // Discard redundant argument echoes before spending evidence rows.
                // Keep a replayable retry intact whenever the remaining lists can pay.
                if ((!$checkedActions || $victim === null) && $enriched->nextSteps !== []) {
                    $checkedActions = true;
                    [$enriched, $saved] = self::compactActions($enriched, $toolName, $victim === null ? $size - $maxChars : null, $maxChars);
                    if ($saved > 0) {
                        continue;
                    }
                }
                if ($victim === null) {
                    $met = false;
                    break;
                }
                // Drop in proportion to the overage rather than one element per
                // full re-encode. One element per pass made this O(n^2) in
                // dropped items against an O(n) payload, on every tool call —
                // and changed_files_impact routinely arrives at ~70,000
                // characters against a 30,000 budget.
                $label = self::victimLabel($victim);
                if (end($victim) === 'unresolved_files' && !isset($dropped[$label])) {
                    $enriched = $enriched->withWarnings([self::PATH_WARNING]);
                }
                $batch = self::batchSize($size, $maxChars, self::victimCount($data, $evidence, $victim));
                for ($i = 0; $i < $batch; ++$i) {
                    if (self::victimCount($data, $evidence, $victim) === 0) {
                        break;
                    }
                    self::popTail($data, $evidence, $victim);
                    $dropped[$label] = ($dropped[$label] ?? 0) + 1;
                }
                if (count($victim) === 1 && $victim[0] !== self::EVIDENCE_KEY) {
                    $trimmedLists[$victim[0]] = true;
                }
            }
        }

        $budgetUnmet = $maxChars !== null && !$met;
        $truncated = $enriched->truncated || $dropped !== [];
        $warnings = $enriched->warnings;
        if ($budgetUnmet) {
            $warnings = [...$warnings, 'The max_chars budget could not be fully met by trimming result lists.'];
        }
        $final = new ResultEnvelope(
            $enriched->projectId,
            $enriched->snapshotId,
            $dropped === [] ? $enriched->summary : ($enriched->searchSummary ?? $enriched->summary),
            $data,
            $evidence,
            $warnings,
            $truncated,
            $enriched->staleness,
            $enriched->nextSteps,
            answer: $enriched->answer,
            presentation: $enriched->presentation,
            bounds: $enriched->bounds,
        );

        $meta = ($enriched->meta ?? []) + [
            'result_bytes' => 0,
            'verbosity' => $verbosity,
            'evidence_total' => $total,
            'evidence_shown' => count($evidence),
        ];
        if ($dropped !== [] || $budgetUnmet) {
            $meta['max_chars'] = $maxChars;
        }
        if ($dropped !== []) {
            $meta['dropped_items'] = $dropped;
        }
        // Measured with the meta block attached, so the number a caller reads is
        // the size of what it actually received — it previously excluded itself.
        // Iterated because substituting the value changes the length it
        // describes; two passes settle it for any payload, and the loop is
        // bounded so a pathological oscillation cannot spin.
        for ($pass = 0; $pass < 4; ++$pass) {
            if ($budget?->remainingMs() === 0) {
                unset($meta['result_bytes']);
                break;
            }
            $measured = $this->measure($final->with(meta: $meta));
            if ($measured === $meta['result_bytes']) {
                break;
            }
            $meta['result_bytes'] = $measured;
        }

        return $final->with(meta: $meta);
    }

    /**
     * On expiry preview at most one short input path per list. These lists
     * repeat the request, so no search or recursive victim walk is needed.
     *
     * @param array<string, mixed> $data
     * @param array<string, int> $dropped
     */
    private static function compactPaths(ResultEnvelope $envelope, array &$data, array &$dropped): ResultEnvelope
    {
        foreach (['changed_files', 'unresolved_files'] as $key) {
            if (empty($data[$key])) {
                continue;
            }
            $shown = strlen(json_encode($data[$key][0], JsonRpc::WIRE_FLAGS)) <= 256 ? 1 : 0;
            $cut = count($data[$key]) - $shown;
            if ($cut > 0) {
                $dropped[$key] = ($dropped[$key] ?? 0) + $cut;
                $data[$key] = array_slice($data[$key], 0, $shown);
            }
        }
        if (isset($dropped['unresolved_files']) && !in_array(self::PATH_WARNING, $envelope->warnings, true)) {
            return $envelope->withWarnings([self::PATH_WARNING]);
        }
        return $envelope;
    }

    /**
     * Manual steps can refer to the request instead of repeating its inputs.
     * A query is indivisible. If the retry cannot fit, explain the one change
     * to make to the original request and remove the dispatchable tool name.
     * A null overage means we can still trim lists to cover the difference.
     *
     * @return array{ResultEnvelope, int} Updated envelope and bytes saved.
     */
    private static function compactActions(ResultEnvelope $envelope, string $toolName, ?int $overage, int $maxChars = PHP_INT_MAX): array
    {
        $steps = $envelope->nextSteps;
        $before = strlen(json_encode($steps, JsonRpc::WIRE_FLAGS));
        $retry = null;
        $keep = ['project_id' => true, 'refresh_if_stale' => true];
        foreach ($steps as $index => $step) {
            if (($step['tool'] ?? null) === $toolName) {
                $retry = $index;
            } elseif (!isset($step['tool']) && isset($step['args'])) {
                $steps[$index]['args'] = array_intersect_key($step['args'], $keep);
            }
        }
        $after = strlen(json_encode($steps, JsonRpc::WIRE_FLAGS));
        if ($retry !== null && ($after >= $maxChars || ($overage !== null && $before - $after < $overage))) {
            $steps[$retry] = [
                'kind' => 'guidance',
                'args' => array_intersect_key($steps[$retry]['args'], $keep),
                'why' => 'Use the original request because the full retry does not fit the response budget. ' . $steps[$retry]['why'],
            ];
            $after = strlen(json_encode($steps, JsonRpc::WIRE_FLAGS));
        }
        return $after < $before ? [$envelope->with(nextSteps: $steps), $before - $after] : [$envelope, 0];
    }

    /**
     * The envelope as it would be returned right now, sized to decide whether
     * more trimming is needed. `result_bytes` is padded rather than measured:
     * measuring it would require encoding the very thing being measured, and the
     * padding is wider than any value the finished envelope can report, so the
     * candidate is never smaller than what is finally returned.
     *
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $evidence
     * @param array<string, int> $dropped
     */
    private function candidate(ResultEnvelope $enriched, array $data, array $evidence, string $verbosity, int $total, array $dropped, int $maxChars): ResultEnvelope
    {
        $meta = ($enriched->meta ?? []) + [
            'result_bytes' => 99_999_999,
            'verbosity' => $verbosity,
            'evidence_total' => $total,
            'evidence_shown' => count($evidence),
        ];
        if ($dropped !== []) {
            $meta['max_chars'] = $maxChars;
            $meta['dropped_items'] = $dropped;
        }

        return new ResultEnvelope(
            $enriched->projectId,
            $enriched->snapshotId,
            $dropped === [] ? $enriched->summary : ($enriched->searchSummary ?? $enriched->summary),
            $data,
            $evidence,
            $enriched->warnings,
            $enriched->truncated || $dropped !== [],
            $enriched->staleness,
            $enriched->nextSteps,
            $meta,
            answer: $enriched->answer,
            presentation: $enriched->presentation,
            bounds: $enriched->bounds,
        );
    }

    /**
     * How many tail items to drop this pass: enough to cover the overage at the
     * collection's average item cost, capped at half the collection so a large
     * estimate cannot empty a list the next pass would have kept.
     *
     * The per-item cost is derived from the *whole* envelope rather than the
     * collection alone, so it can only overstate what one item is worth, which
     * makes the batch an under-estimate of the items actually needed. Dropping
     * can therefore never overshoot past the exact-fit check at the top of the
     * loop — it only reaches the fit in fewer passes.
     */
    private static function batchSize(int $size, int $maxChars, int $available): int
    {
        if ($available <= 1) {
            return 1;
        }
        $overage = $size - $maxChars;
        $perItem = max(1, intdiv($size, max(1, $available)));

        return max(1, min(intdiv($available, 2), (int) ceil($overage / $perItem)));
    }

    /**
     * The number of items currently in the collection at $path, so a batch never
     * over-drops.
     *
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $evidence
     * @param list<string> $path
     */
    private static function victimCount(array $data, array $evidence, array $path): int
    {
        $cursor = $path[0] === self::EVIDENCE_KEY ? $evidence : $data;
        foreach (array_slice($path, $path[0] === self::EVIDENCE_KEY ? 1 : 0) as $segment) {
            if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                return 0;
            }
            $cursor = $cursor[$segment];
        }

        return is_array($cursor) ? count($cursor) : 0;
    }

    /**
     * Select the next collection to trim one tail item from, or null if none
     * remains.
     *
     * Decoration is spent before findings. Legends and evidence only annotate
     * the payload, and a legend is routinely the longest thing in a result, so
     * selecting purely by length emptied the payload while every legend entry
     * survived — dependency_cycles reported "Found 16 dependency cycle
     * components" over `cycles: []`. Supporting material is therefore exhausted
     * first, and only then does the payload pay.
     *
     * Notes sit between the two. They annotate the payload too, but unlike a
     * legend or evidence they say what the graph cannot and a fresh session
     * cannot rebuild, and sharing the first tier with legends made
     * inspect_component answer `notes: []` while its legend survived.
     *
     * Within a tier the largest collection is chosen (alphabetical dotted path
     * on ties). The evidence list is folded into the walk under a reserved key
     * so it can be trimmed too, and the walk descends into maps and list
     * elements alike, so nested payloads such as review_diff's
     * change.direct_components are trimmable. A single-element list is a valid
     * victim, so a payload dominated by one one-item list can still be trimmed.
     *
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $evidence
     * @return list<string>|null
     */
    private static function findVictim(array $data, array $evidence): ?array
    {
        $root = $data;
        $root[self::EVIDENCE_KEY] = $evidence;
        $paged = self::pagedList($data);
        foreach (['supporting', 'notes', 'payload', 'paged'] as $tier) {
            $victim = self::largestIn($root, $tier, $paged);
            if ($victim !== null) {
                return $victim;
            }
        }

        return null;
    }

    /**
     * Keys of lists a reader takes as complete sequences, a flow path's nodes
     * and hops; see largestIn(). The members of a record in the paged list
     * (a cycle's) stay whole too: trimmed evenly with the others, a tight
     * budget left four names of a 61-member cycle and no way to read the
     * rest, where dropping whole cycles leaves a next_offset to resume at.
     */
    private const WHOLE_SEQUENCES = ['nodes', 'hops', 'answer', 'sections', 'sarif', 'truncation_reasons', 'candidate_truncation_reasons'];

    /** The key of a paged record's list that stays whole; see WHOLE_SEQUENCES. */
    private const WHOLE_PAGED_MEMBERS = 'members';

    /**
     * The largest trimmable collection in one tier, or null when that tier is
     * already exhausted.
     *
     * The list `$paged` names (see {@see self::pagedList()}) is a tier of its
     * own, trimmed after every other list.
     *
     * @param array<string, mixed> $root
     * @param 'supporting'|'notes'|'payload'|'paged' $tier
     * @return list<string>|null
     */
    private static function largestIn(array $root, string $tier, ?string $paged = null): ?array
    {
        $victim = null;
        $victimCount = 0;
        $walk = function (array $container, array $path, string $inTier) use (&$walk, &$victim, &$victimCount, $tier, $paged): void {
            foreach ($container as $key => $value) {
                // A sequence is read as complete (a flow path's nodes and hops):
                // cut, it says less than it claims, so neither
                // it nor anything in it is trimmed; the list holding it sheds whole
                // records instead.
                if (!is_array($value) || in_array((string) $key, self::WHOLE_SEQUENCES, true)
                    || ((string) $key === self::WHOLE_PAGED_MEMBERS && count($path) === 2 && $paged !== null && $path[0] === $paged)) {
                    continue;
                }
                $keyPath = [...$path, (string) $key];
                $valueTier = match (true) {
                    $inTier !== 'payload' => $inTier,
                    $path === [] && $paged === (string) $key => 'paged',
                    default => self::tierOf((string) $key),
                };
                // A legend is a map keyed by component name rather than a list, so
                // it is trimmable in its own right; other maps are not, because
                // popping a named field would change the result's shape. A
                // non-list array is necessarily non-empty, since [] is a list.
                $trimmable = array_is_list($value)
                    ? $value !== []
                    : self::isSupportingKey((string) $key);
                if ($trimmable && $valueTier === $tier) {
                    $count = count($value);
                    if ($count > $victimCount || ($count === $victimCount && $victim !== null && strcmp(implode('.', $keyPath), implode('.', $victim)) < 0)) {
                        $victim = $keyPath;
                        $victimCount = $count;
                    }
                }
                $walk($value, $keyPath, $valueTier);
            }
        };
        $walk($root, [], 'payload');

        return $victim;
    }

    /**
     * The top-level list an answer pages through, when it names one in
     * `pagination.list`: what the caller asked for page by page, so the other
     * lists give way to it, and what a cut resumes in.
     *
     * @param array<string, mixed> $data
     */
    private static function pagedList(array $data): ?string
    {
        $list = is_array($data['pagination'] ?? null) ? ($data['pagination']['list'] ?? null) : null;

        return is_string($list) ? $list : null;
    }

    /**
     * Whether a key names material that only annotates the payload: evidence,
     * legends, and the notes earlier sessions left on the components named.
     */
    private static function isSupportingKey(string $key): bool
    {
        return $key === self::EVIDENCE_KEY || $key === 'notes' || str_ends_with($key, '_legend');
    }

    /**
     * The trimming tier a key opens: evidence and legends first, then notes,
     * then everything else, the payload.
     *
     * @return 'supporting'|'notes'|'payload'
     */
    private static function tierOf(string $key): string
    {
        return match (true) {
            $key === 'notes' => 'notes',
            self::isSupportingKey($key) => 'supporting',
            default => 'payload',
        };
    }

    /**
     * Pop the tail item off the list at $path, which addresses either $data or
     * (when it starts with the reserved evidence key) $evidence.
     *
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $evidence
     * @param list<string> $path
     */
    private static function popTail(array &$data, array &$evidence, array $path): void
    {
        if ($path[0] === self::EVIDENCE_KEY) {
            $ref = &$evidence;
            $path = array_slice($path, 1);
            if ($path === []) {
                array_pop($evidence);
                return;
            }
        } else {
            $ref = &$data;
        }
        foreach (array_slice($path, 0, -1) as $segment) {
            $ref = &$ref[$segment];
        }
        array_pop($ref[$path[count($path) - 1]]);
    }

    /**
     * Points a page's cursor at the first item a trim left out. A paginated
     * answer carries `pagination.offset` beside its one list; once that list
     * is cut to fit `max_chars`, the cursor the query set would skip what was
     * cut. Only a top-level list of `$data` can be the paged one.
     *
     * @param array<string, mixed> $data
     * @param list<int|string> $trimmed the top-level lists the trim shortened
     */
    private static function resumeAfterTrim(array &$data, array $trimmed): void
    {
        $pagination = $data['pagination'] ?? null;
        if ($trimmed === [] || !is_array($pagination) || !is_int($pagination['offset'] ?? null)) {
            return;
        }
        $paged = self::pagedList($data);
        if ($paged !== null) {
            $trimmed = in_array($paged, $trimmed, true) ? [$paged] : [];
        }
        foreach ($trimmed as $key) {
            if (is_array($data[$key] ?? null) && array_is_list($data[$key])) {
                $data['pagination']['next_offset'] = $pagination['offset'] + count($data[$key]);
                return;
            }
        }
    }

    /**
     * Human-readable dotted label for a victim path, presenting the reserved
     * evidence key as "evidence" in meta.dropped_items.
     *
     * @param list<string> $path
     */
    private static function victimLabel(array $path): string
    {
        if ($path[0] === self::EVIDENCE_KEY) {
            $path[0] = 'evidence';
        }
        return implode('.', $path);
    }
    /**
     * dependency_cycles as compact shows it: each cycle without the
     * relationships that close it and without its member ids, which the
     * members, named once the legend is applied, already say. verbosity: full
     * keeps both.
     */
    private static function namedCycles(ResultEnvelope $envelope): ResultEnvelope
    {
        $cycles = $envelope->data['cycles'] ?? null;
        if (!is_array($cycles) || !array_is_list($cycles)) {
            return $envelope;
        }
        $data = $envelope->data;
        $data['cycles'] = array_map(static function (mixed $cycle): mixed {
            if (is_array($cycle)) {
                unset($cycle['relationships'], $cycle['member_ids']);
            }

            return $cycle;
        }, $cycles);

        return $envelope->withData($data);
    }

    /** Trim evidence to a preview, which is the default because full evidence rarely fits a context budget. */

    private function compact(ResultEnvelope $envelope): ResultEnvelope
    {
        $data = $envelope->data;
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
        return new ResultEnvelope(
            $envelope->projectId,
            $envelope->snapshotId,
            $envelope->searchSummary ?? $envelope->summary,
            $data,
            $evidence,
            $envelope->warnings,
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
