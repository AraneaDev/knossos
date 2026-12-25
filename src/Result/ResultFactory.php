<?php

declare(strict_types=1);

namespace Knossos\Result;

/** Separate producer contracts before transport enrichment and projection. */
final class ResultFactory
{
    /**
     * Search producers must supply a verdict independent of any omitted rows.
     *
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $evidence
     * @param list<string> $warnings
     * @param array<string, mixed>|null $staleness
     * @param list<array<string, mixed>> $nextSteps
     * @param array<string, array{found: int, shown: int, more: bool}> $presentation
     * @param array<string, mixed> $bounds
     * @param array<string, list<mixed>> $ranked
     */
    public static function analysis(
        string $projectId,
        string $snapshotId,
        string $summary,
        array $data,
        Answer $answer,
        array $evidence = [],
        array $warnings = [],
        bool $truncated = false,
        ?array $staleness = null,
        array $nextSteps = [],
        array $presentation = [],
        array $bounds = [],
        ?string $searchSummary = null,
        array $ranked = [],
        ?string $historyGeneration = null,
    ): ResultEnvelope {
        return new ResultEnvelope(
            $projectId,
            $snapshotId,
            $summary,
            $data,
            $evidence,
            $warnings,
            $truncated,
            $staleness,
            $nextSteps,
            answer: $answer,
            presentation: $presentation,
            bounds: $bounds,
            searchSummary: $searchSummary,
            ranked: $ranked,
            historyGeneration: $historyGeneration,
        );
    }

    /**
     * Lifecycle reports, administrative replies and exports have no search coverage.
     *
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $evidence
     * @param list<string> $warnings
     */
    public static function operation(
        string $projectId,
        string $snapshotId,
        string $summary,
        array $data,
        array $evidence = [],
        array $warnings = [],
        bool $truncated = false,
    ): ResultEnvelope {
        return new ResultEnvelope($projectId, $snapshotId, $summary, $data, $evidence, $warnings, $truncated);
    }
}
