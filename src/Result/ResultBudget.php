<?php

declare(strict_types=1);

namespace Knossos\Result;

use Closure;
use Knossos\Cancellation\Deadline;

/** Fit an enriched result to the wire budget and account for omitted rows. */
final readonly class ResultBudget
{
    private const PATH_WARNING = 'Some unresolved paths were omitted to fit max_bytes. Retry with the input files in smaller batches to see each path.';
    /** Reserved key under which the evidence list joins the victim walk; NUL keeps it clear of real data keys. */
    private const EVIDENCE_KEY = "\0evidence";

    /** @param (Closure(ResultEnvelope): int)|null $measurer Optional test size oracle. */
    public function __construct(
        private string $profile,
        private int $evidenceTotal,
        private ?int $maxBytes,
        private ?Deadline $budget,
        private ?Closure $measurer = null,
    ) {}

    /** Check the section against the same wrapper that will be sent. */
    public function fits(ResultEnvelope $result): bool
    {
        return $this->maxBytes === null || $this->candidate($result, $result->data, $result->evidence, [])->meta['result_bytes'] <= $this->maxBytes;
    }

    /**
     * Trim lists and repeated arguments while preserving complete replayable calls.
     *
     * @param array<string, mixed> $arguments
     */
    public function fit(ResultEnvelope $enriched, string $toolName, array $arguments): ResultEnvelope
    {
        $maxBytes = $this->maxBytes;
        $dropped = [];
        $trimmedLists = [];
        $data = $enriched->data;
        $evidence = $enriched->evidence;
        $checkedActions = false;
        while (true) {
            self::resumeAfterTrim($data, array_keys($trimmedLists));
            self::pruneLegends($data, $evidence, $dropped);
            $candidate = $this->candidate($enriched, $data, $evidence, $dropped);
            $size = $candidate->meta['result_bytes'];
            if ($maxBytes === null || $size <= $maxBytes) {
                return $candidate;
            }
            if (isset($data['sarif'])) {
                unset($data['sarif']);
                $command = sprintf(
                    'knossos quality-gate %s %s --budgets=budgets.json%s --sarif --json',
                    escapeshellarg($enriched->projectId),
                    escapeshellarg($data['baseline_snapshot']),
                    empty($arguments['policies']) ? '' : ' --policies=policies.json',
                );
                $why = 'SARIF omitted to fit max_bytes. Save the original budgets and any policies as JSON and run this command with authorized project access.';
                $enriched = $enriched->with(nextSteps: [['shell' => $command, 'why' => $why], ...$enriched->nextSteps], meta: ['omitted_artifacts' => ['sarif']] + ($enriched->meta ?? []))->withWarnings([$why]);
                continue;
            }
            if ($this->budget?->remainingMs() === 0) {
                [$enriched] = self::compactActions($enriched, $toolName, $size - $maxBytes);
                return $this->expired($enriched, $data, $evidence, $dropped, $maxBytes);
            }
            $victim = self::findVictim($data, $evidence);
            if ($victim !== null && self::isOnlyRow($data, $victim) && self::spareOnlyRows($data, $enriched->bounds)) {
                continue;
            }
            // Discard redundant argument echoes before spending evidence rows.
            // Keep a replayable retry intact whenever the remaining lists can pay.
            if ((!$checkedActions || $victim === null) && $enriched->nextSteps !== []) {
                $checkedActions = true;
                [$enriched, $saved] = self::compactActions($enriched, $toolName, $victim === null ? $size - $maxBytes : null, $maxBytes);
                if ($saved > 0) {
                    continue;
                }
            }
            if ($victim === null) {
                return ResultWire::error($enriched, $maxBytes, $this->profile);
            }
            // Drop in proportion to the overage rather than one element per
            // full re-encode. One element per pass made this O(n^2) in
            // dropped items against an O(n) payload.
            $label = self::victimLabel($victim);
            if (end($victim) === 'unresolved_files' && !isset($dropped[$label])) {
                $enriched = $enriched->withWarnings([self::PATH_WARNING]);
            }
            $batch = self::batchSize($size, $maxBytes, self::victimCount($data, $evidence, $victim));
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

    /**
     * Keep each displayed name resolvable, including boundaries referenced by
     * a retained component. Never pop arbitrary entries from a keyed legend.
     *
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $evidence
     * @param array<string, int> $dropped
     */
    private static function pruneLegends(array &$data, array $evidence, array &$dropped): void
    {
        if (!isset($data['component_legend']) && !isset($data['boundary_legend'])) {
            return;
        }
        $refs = [];
        $collect = static function (mixed $value) use (&$refs): void {
            if (is_string($value)) {
                $refs[$value] = true;
            }
        };
        $rows = $data;
        unset($rows['component_legend'], $rows['boundary_legend']);
        array_walk_recursive($rows, $collect);
        array_walk_recursive($evidence, $collect);
        foreach (['component_legend', 'boundary_legend'] as $name) {
            if (!isset($data[$name])) {
                continue;
            }
            $kept = array_intersect_key($data[$name], $refs);
            $cut = count($data[$name]) - count($kept);
            if ($cut > 0) {
                $dropped[$name] = ($dropped[$name] ?? 0) + $cut;
            }
            $data[$name] = $kept;
            array_walk_recursive($kept, $collect);
        }
    }

    /**
     * Once the deadline passes, skip the recursive trimming loop. A single
     * pass over declared preview paths preserves the search verdict.
     *
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $evidence
     * @param array<string, int> $dropped
     */
    private function expired(ResultEnvelope $enriched, array $data, array $evidence, array $dropped, int $maxBytes): ResultEnvelope
    {
        if (!empty($data['unresolved_files'])) {
            $enriched = self::compactPaths($enriched, $data, $dropped);
        }
        $final = $this->candidate($enriched, $data, $evidence, $dropped);
        if ($final->meta['result_bytes'] <= $maxBytes) {
            return $final;
        }
        foreach (array_keys($enriched->presentation) as $name) {
            $count = self::dropPreview($data, $name);
            if ($count > 0) {
                $dropped[$name] = ($dropped[$name] ?? 0) + $count;
            }
        }
        if ($evidence !== []) {
            $dropped['evidence'] = ($dropped['evidence'] ?? 0) + count($evidence);
        }
        self::resumeAfterTrim($data, array_keys($dropped));
        self::pruneLegends($data, [], $dropped);
        $final = $this->candidate($enriched, $data, [], $dropped);
        return $final->meta['result_bytes'] <= $maxBytes ? $final : ResultWire::error($enriched, $maxBytes, $this->profile);
    }

    /**
     * Resolve a declared list without walking its rows. Its parent may already
     * have been omitted, and decision records are mandatory at every depth.
     *
     * @param array<string, mixed> $data
     */
    private static function dropPreview(array &$data, string $name): int
    {
        $path = explode('.', $name);
        $paged = self::pagedList($data);
        $rows = &$data;
        foreach ($path as $depth => $key) {
            if (!is_array($rows[$key] ?? null) || in_array($key, self::WHOLE_SEQUENCES, true)
                || ($depth === 2 && $key === self::WHOLE_PAGED_MEMBERS && $path[0] === $paged)) {
                return 0;
            }
            $rows = &$rows[$key];
        }
        if (!array_is_list($rows)) {
            return 0;
        }
        $count = count($rows);
        $rows = [];
        return $count;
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
            $shown = strlen(json_encode($data[$key][0], ResultWire::FLAGS)) <= 256 ? 1 : 0;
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
    private static function compactActions(ResultEnvelope $envelope, string $toolName, ?int $overage, int $maxBytes = PHP_INT_MAX): array
    {
        $steps = $envelope->nextSteps;
        $before = strlen(json_encode($steps, ResultWire::FLAGS));
        $retry = null;
        $keep = ['project_id' => true, 'refresh_if_stale' => true];
        foreach ($steps as $index => $step) {
            if (($step['tool'] ?? null) === $toolName) {
                $retry = $index;
            } elseif (!isset($step['tool']) && isset($step['args'])) {
                $steps[$index]['args'] = array_intersect_key($step['args'], $keep);
            }
        }
        $after = strlen(json_encode($steps, ResultWire::FLAGS));
        if ($retry !== null && ($after >= $maxBytes || ($overage !== null && $before - $after < $overage))) {
            $steps[$retry] = [
                'kind' => 'guidance',
                'args' => array_intersect_key($steps[$retry]['args'], $keep),
                'why' => 'Use the original request because the full retry does not fit the response budget. ' . $steps[$retry]['why'],
            ];
            $after = strlen(json_encode($steps, ResultWire::FLAGS));
        }
        return $after < $before ? [$envelope->with(nextSteps: $steps), $before - $after] : [$envelope, 0];
    }

    /**
     * Include metadata before testing a candidate, even after deadline expiry.
     *
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $evidence
     * @param array<string, int> $dropped
     */
    private function candidate(ResultEnvelope $enriched, array $data, array $evidence, array $dropped): ResultEnvelope
    {
        $meta = [
            'response_profile' => $this->profile,
            'evidence_total' => $this->evidenceTotal,
            'evidence_shown' => count($evidence),
        ] + ($enriched->meta ?? []);
        if ($dropped !== []) {
            $meta['max_bytes'] = $this->maxBytes;
            $meta['dropped_items'] = $dropped;
        }

        $summary = $dropped === [] ? $enriched->summary : ($enriched->searchSummary ?? $enriched->summary);
        if (isset($data['usages'], $data['bounds']['total_shown'])) {
            $data['bounds']['total_shown'] = count($data['usages']);
            $summary = UsagePresentation::summary($data['target']['canonical_name'] ?? $data['target'], $data['bounds']);
        }
        $candidate = new ResultEnvelope(
            $enriched->projectId,
            $enriched->snapshotId,
            $summary,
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
        if ($this->measurer === null) {
            return ResultWire::measured($candidate);
        }
        return $candidate->with(meta: ['result_bytes' => ($this->measurer)($candidate)] + $meta);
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
    private static function batchSize(int $size, int $maxBytes, int $available): int
    {
        if ($available <= 1) {
            return 1;
        }
        $overage = $size - $maxBytes;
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
     * Keep the leading citation until last. Spend extra citations and
     * annotations before detailed paths, then ranked rows. Preserve the
     * requested page ahead of other lists, and the first row of every section
     * with a verdict of its own ahead of that page's further rows: a section
     * that found something shows what.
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
        foreach (['supporting', 'notes', 'paths', 'payload', 'paged', 'only', 'decisive'] as $tier) {
            $victim = self::largestIn($root, $tier, $paged);
            if ($victim !== null) {
                return $victim;
            }
        }

        return null;
    }

    /**
     * Keys of lists a reader takes as complete sequences, a flow path's nodes
     * and hops. The members of a record in the paged list
     * (a cycle's) stay whole too: trimmed evenly with the others, a tight
     * budget left four names of a 61-member cycle and no way to read the
     * rest, where dropping whole cycles leaves a next_offset to resume at.
     */
    private const WHOLE_SEQUENCES = ['nodes', 'hops', 'answer', 'sections', 'checks', 'sarif', 'omitted_sections', 'component_legend', 'boundary_legend', 'bounds', 'profile_filter', 'history_reasons', 'reasons', 'truncation_reasons', 'candidate_truncation_reasons'];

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
     * @param 'supporting'|'notes'|'paths'|'payload'|'paged'|'only'|'decisive' $tier
     * @return list<string>|null
     */
    private static function largestIn(array $root, string $tier, ?string $paged = null): ?array
    {
        $victim = null;
        $victimCount = 0;
        $walk = function (array $container, array $path, string $inTier) use (&$walk, &$victim, &$victimCount, $root, $tier, $paged): void {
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
                    $key === self::EVIDENCE_KEY && count($value) === 1 => 'decisive',
                    $inTier !== 'payload' => $inTier,
                    $path === [] && self::isOnlyRow($root, [(string) $key]) => 'only',
                    $key === 'paths' => 'paths',
                    $path === [] && $paged === (string) $key => 'paged',
                    $key === 'notes' => 'notes',
                    $key === self::EVIDENCE_KEY => 'supporting',
                    default => 'payload',
                };
                $trimmable = $value !== [] && array_is_list($value);
                if ($trimmable && $valueTier === $tier) {
                    $count = count($value);
                    if ($count > $victimCount || ($count === $victimCount && $victim !== null && strcmp(implode('.', $keyPath), implode('.', $victim)) < 0)) {
                        $victim = $keyPath;
                        $victimCount = $count;
                    }
                }
                if ($keyPath !== ['rows']) {
                    // What a kept row holds is still spent before the row.
                    $walk($value, $keyPath, $valueTier === 'only' ? 'payload' : $valueTier);
                }
            }
        };
        $walk($root, [], 'payload');

        return $victim;
    }

    /**
     * Whether `$path` is the one row left of a section with a verdict of its own.
     *
     * @param array<string, mixed> $data
     * @param list<string> $path
     */
    private static function isOnlyRow(array $data, array $path): bool
    {
        return count($path) === 1 && isset($data['sections'][$path[0]]) && is_array($data[$path[0]] ?? null) && count($data[$path[0]]) === 1;
    }

    /**
     * Spend what says less than a section's only row, one kind at a time: the
     * bounds the envelope repeats, then which boundaries each named component
     * is in, whose ids and legend take more than the row. False when both are
     * spent.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $repeated
     */
    private static function spareOnlyRows(array &$data, array $repeated): bool
    {
        $before = $data;
        if (is_array($data['bounds'] ?? null)) {
            $data['bounds'] = array_filter($data['bounds'], static fn(mixed $value, string $name): bool => !array_key_exists($name, $repeated) || $repeated[$name] !== $value, ARRAY_FILTER_USE_BOTH);
        }
        if ($data === $before && is_array($data['component_legend'] ?? null)) {
            $data['component_legend'] = array_map(static fn(array $entry): array => array_diff_key($entry, ['boundaries' => true]), $data['component_legend']);
        }

        return $data !== $before;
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
     * is cut to fit `max_bytes`, the cursor the query set would skip what was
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
}
