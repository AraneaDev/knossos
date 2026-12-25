<?php

declare(strict_types=1);

namespace Knossos\Query;

/** The sentence that leads the health answer. */
final class HealthSummary
{
    /**
     * Summarize hub and hotspot rankings independently from candidate coverage.
     * A cut cycle search may hide the cycle bonus in hotspot scores. Test-only
     * candidates sort last, so report their count and the confidence split
     * from the full candidate list even when the displayed page contains none.
     * @param list<string> $truncationReasons
     * @param list<string> $candidateTruncationReasons
     */
    public static function text(int $hubs, int $hotspots, int $candidatesTotal, int $candidatesOnPage, int $testOnlyCandidates, int $probableCandidates, array $truncationReasons, array $candidateTruncationReasons): string
    {
        $summary = sprintf(
            'Ranked %d hubs, %d static hotspots, and %d dead-code candidates: %d with no inbound reference, %d reached only by tests.',
            $hubs,
            $hotspots,
            $candidatesTotal,
            $candidatesTotal - $testOnlyCandidates,
            $testOnlyCandidates,
        );
        if ($candidatesTotal === 0 && in_array('time_limit', $candidateTruncationReasons, true)) {
            $summary = sprintf('Ranked %d hubs and %d static hotspots.', $hubs, $hotspots);
        }
        if ($candidatesTotal > 0) {
            $possible = $candidatesTotal - $probableCandidates;
            $summary .= sprintf(' By confidence: %d probable, %d possible.', $probableCandidates, $possible);
            if ($possible > 0) {
                $summary .= ' A possible one may be reached in a way no scan sees, such as a framework, a callback or a call on an untyped receiver.';
            }
        }
        if ($candidatesOnPage !== $candidatesTotal) {
            $summary .= sprintf(' This page lists %d of them.', $candidatesOnPage);
        }
        if ($truncationReasons !== []) {
            $summary .= sprintf(' The ranking was truncated (%s), so hubs and hotspots beyond that bound are not reported.', implode(', ', $truncationReasons));
        }
        if (in_array('time_limit', $candidateTruncationReasons, true)) {
            $summary .= ' The candidate search ran out of time, so the candidate list is partial.';
        }
        if (in_array('result_limit', $candidateTruncationReasons, true)) {
            $summary .= ' More candidates follow this page; candidate_offset pages past it.';
        }

        return $summary;
    }
}
