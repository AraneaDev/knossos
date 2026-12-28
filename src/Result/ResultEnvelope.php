<?php

declare(strict_types=1);

namespace Knossos\Result;

use InvalidArgumentException;
use JsonSerializable;
use LogicException;

/**
 * The uniform shape every query returns.
 *
 * Carries the answer alongside what qualifies it: evidence, warnings, staleness,
 * whether it was truncated, and suggested next steps. One shape for every tool
 * means a caller can handle qualification generically instead of learning it per
 * tool — and a query cannot quietly omit that its answer is partial.
 */
final readonly class ResultEnvelope implements JsonSerializable
{
    /**
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $evidence
     * @param list<string> $warnings
     * @param array<string, mixed>|null $staleness
     * @param list<array<string, mixed>> $nextSteps
     * @param array<string, mixed>|null $meta
     * @param array<string, array{found: int, shown: int, more: bool}> $presentation
     * @param array<string, mixed> $bounds
     * @param array<string, list<mixed>> $ranked Complete materialized rows before display slicing. Never serialized.
     */
    public function __construct(
        public string $projectId,
        public string $snapshotId,
        public string $summary,
        public array $data,
        public array $evidence = [],
        public array $warnings = [],
        public bool $truncated = false,
        public ?array $staleness = null,
        public array $nextSteps = [],
        public ?array $meta = null,
        public ?Answer $answer = null,
        public array $presentation = [],
        public array $bounds = [],
        /** Search facts alone when a renderer replaces the producer's preview. */
        public ?string $searchSummary = null,
        public array $ranked = [],
        /** The published local generation that contributed to this ranking. Never serialized. */
        public ?string $historyGeneration = null,
    ) {
        foreach ($presentation as $counts) {
            $expected = Presentation::list($counts['found'], $counts['shown']);
            if ($counts['more'] !== $expected['more']) {
                throw new InvalidArgumentException('Presentation must identify known omitted rows.');
            }
        }
    }

    /** All observed citations, including those omitted by a producer or transport preview. */
    public function evidenceTotal(): int
    {
        return $this->presentation['evidence']['found'] ?? $this->meta['evidence_total'] ?? count($this->evidence);
    }

    /**
     * A copy carrying staleness, next steps, metadata or visible counts.
     *
     * @param array<string, mixed>|null $staleness
     * @param array<string, array{found: int, shown: int, more: bool}>|null $presentation
     * @param list<array<string, mixed>>|null $nextSteps
     * @param array<string, mixed>|null $meta
     */
    public function with(?array $staleness = null, ?array $nextSteps = null, ?array $meta = null, ?array $presentation = null): self
    {
        return new self(
            $this->projectId,
            $this->snapshotId,
            $this->summary,
            $this->data,
            $this->evidence,
            $this->warnings,
            $this->truncated,
            $staleness ?? $this->staleness,
            $nextSteps ?? $this->nextSteps,
            $meta ?? $this->meta,
            $this->answer,
            $presentation ?? $this->presentation,
            $this->bounds,
            $this->searchSummary,
            $this->ranked,
            $this->historyGeneration,
        );
    }

    /**
     * A copy carrying other data and, for projected rows, the same
     * projection applied to their complete ranking; `$bounds` replaces the
     * bounds the answer reports.
     *
     * @param array<string, mixed> $data
     * @param array<string, list<mixed>>|null $ranked
     * @param array<string, mixed>|null $bounds
     */
    public function withData(array $data, ?array $ranked = null, ?array $bounds = null): self
    {
        return new self(
            $this->projectId,
            $this->snapshotId,
            $this->summary,
            $data,
            $this->evidence,
            $this->warnings,
            $this->truncated,
            $this->staleness,
            $this->nextSteps,
            $this->meta,
            $this->answer,
            $this->presentation,
            $bounds ?? $this->bounds,
            $this->searchSummary,
            $ranked ?? $this->ranked,
            $this->historyGeneration,
        );
    }

    /** A copy for an answer whose rows already carry the places the evidence list names. */
    public function withoutEvidence(): self
    {
        return new self(
            $this->projectId,
            $this->snapshotId,
            $this->summary,
            $this->data,
            [],
            $this->warnings,
            $this->truncated,
            $this->staleness,
            $this->nextSteps,
            array_diff_key($this->meta ?? [], ['evidence_total' => true]) ?: null,
            $this->answer,
            array_diff_key($this->presentation, ['evidence' => true]),
            $this->bounds,
            $this->searchSummary,
            array_diff_key($this->ranked, ['evidence' => true]),
            $this->historyGeneration,
        );
    }

    /**
     * A copy with warnings appended, never replaced, so earlier qualifications survive.
     *
     * @param list<string> $warnings
     */
    public function withWarnings(array $warnings): self
    {
        return new self(
            $this->projectId,
            $this->snapshotId,
            $this->summary,
            $this->data,
            $this->evidence,
            [...$this->warnings, ...$warnings],
            $this->truncated,
            $this->staleness,
            $this->nextSteps,
            $this->meta,
            $this->answer,
            $this->presentation,
            $this->bounds,
            $this->searchSummary,
            $this->ranked,
            $this->historyGeneration,
        );
    }

    /**
     * Project an analytical result with the renderer’s freshness and typed actions.
     * Administrative and lifecycle envelopes keep their original response shape.
     *
     * @param array<string, mixed> $freshness
     * @param list<array<string, mixed>> $actions
     * @return array<string, mixed>
     */
    public function v2(array $freshness, array $actions): array
    {
        if ($this->answer === null || $this->answer->state === 'not_evaluated') {
            throw new LogicException('An analytical result requires a search verdict.');
        }
        foreach ($actions as $index => $action) {
            if (($action['args'] ?? null) === []) {
                $actions[$index]['args'] = (object) [];
            }
        }
        $out = [
            'schema_version' => 2,
            'project_id' => $this->projectId,
            'snapshot_id' => $this->snapshotId,
            'summary' => AnalyticalProjection::prefix($freshness['state']) . $this->summary,
            'answer' => $this->answer->jsonSerialize(),
            'freshness' => $freshness,
            'presentation' => $this->presentation ?: (object) [],
            'data' => AnalyticalProjection::data($this->data) ?: (object) [],
            'evidence' => array_map(static fn(array $item) => $item ?: (object) [], $this->evidence),
            'actions' => $actions,
        ];
        if ($this->bounds !== []) {
            $out['bounds'] = $this->bounds;
        }
        if ($this->warnings !== []) {
            $out['warnings'] = $this->warnings;
        }
        if ($this->meta !== null) {
            $out['meta'] = $this->meta ?: (object) [];
        }
        return $out;
    }

    /**
     * The wire shape, omitting empty optional fields to keep results small.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        if ($this->answer !== null) {
            $freshness = $this->staleness ?? ['state' => 'not_applicable'];
            if ($freshness['state'] === 'missing') {
                $freshness['state'] = 'not_applicable';
            }
            if (isset($freshness['added_files_truncated'])) {
                $freshness['added_files_lower_bound'] = $freshness['added_files_truncated'];
                unset($freshness['added_files_truncated']);
            }
            $actions = array_map(static fn(array $step): array => isset($step['shell'])
                ? ['kind' => 'cli', 'command' => $step['shell'], 'why' => $step['why']]
                : $step + ['kind' => 'query'], $this->nextSteps);
            $out = $this->v2($freshness, $actions);
            $out['presentation'] = AnalyticalProjection::presentation($this, $this->meta['dropped_items'] ?? [], $this->evidenceTotal());
            return $out;
        }
        $out = [
            'project_id' => $this->projectId,
            'snapshot_id' => $this->snapshotId,
            'summary' => $this->summary,
            'data' => $this->data,
            'evidence' => $this->evidence,
            'warnings' => $this->warnings,
            'truncated' => $this->truncated,
        ];
        if ($this->staleness !== null) {
            $out['staleness'] = $this->staleness;
        }
        if ($this->nextSteps !== []) {
            $out['next_steps'] = $this->nextSteps;
        }
        if ($this->meta !== null) {
            $out['meta'] = $this->meta;
        }
        return $out;
    }
}
