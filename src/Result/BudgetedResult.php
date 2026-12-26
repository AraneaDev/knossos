<?php

declare(strict_types=1);

namespace Knossos\Result;

use Closure;
use Knossos\Cancellation\Deadline;

/** Fit one final wire result, including all qualifications and any continuation metadata. */
final class BudgetedResult
{
    /**
     * Apply the caller's effective byte ceiling after ranking and enrichment.
     *
     * @param array<string, mixed> $arguments
     * @param (Closure(ResultEnvelope): int)|null $measurer
     */
    public static function fit(ResultEnvelope $result, int $bytes, string $profile, ?Deadline $budget = null, string $tool = '', array $arguments = [], ?Closure $measurer = null): ResultEnvelope
    {
        $encoder = new ResultBudget($profile, $result->evidenceTotal(), $bytes, $budget, $measurer);
        if (isset($result->data['brief_sections'])) {
            $result = self::brief($result, $encoder, $bytes);
        }
        if (isset($result->data['context']['sections'], $result->data['budget']['allocations'])) {
            $result = self::context($result, $encoder, $bytes, $budget);
        }

        return $encoder->fit($result, $tool, $arguments);
    }

    /**
     * Reserve page actions before choosing final offsets. A tighter cap can
     * fit a primary result cursor even when auxiliary citations cannot fit.
     * Past the first, no cursor may cost a section with its own verdict its
     * last row.
     * @param Closure(ResultEnvelope): ResultEnvelope $fit
     */
    public static function reserve(ResultEnvelope $original, ResultEnvelope $preview, ResultEnvelope $first, Closure $fit, int $bytes, ?Deadline $budget = null, ?string $target = null): ?ResultEnvelope
    {
        $reserved = [];
        $candidate = $first;
        $attempted = [];
        $maximum = intdiv($bytes, 160);
        if ($bytes <= 2000 && isset($preview->data['bounds']) && $preview->bounds === array_diff_key($preview->data['bounds'], ['truncation_reasons' => true])) {
            $preview = $preview->withData(array_diff_key($preview->data, ['bounds' => true]));
        }
        do {
            if ($budget?->spent()) {
                return null;
            }
            $before = count($reserved);
            $counts = $candidate->presentation;
            $priority = static fn(string $name): int => match (true) {
                $name === 'evidence' => 2,
                isset($original->ranked[$name]) => 0,
                preg_match('/\.\d+\./', $name) === 1 => 3,
                default => 1,
            };
            uksort($counts, static fn(string $a, string $b): int => $priority($a) <=> $priority($b));
            foreach ($counts as $name => $count) {
                if (count($reserved) >= $maximum) {
                    break;
                }
                if ($count['more'] && !isset($attempted[$name]) && count(PageRows::list($original, $name)) > $count['shown']) {
                    $attempted[$name] = true;
                    $reserved[$name] = PageScope::action($target ?? $original->projectId, $name, str_repeat('0', 64));
                }
            }
            if (count($reserved) === $before) {
                return $before === 0 ? null : $candidate;
            }
            do {
                $next = self::reachable($preview, $reserved, $fit, $budget);
                if ($next->answer?->reasons !== ['response_budget'] && (count($reserved) === 1 || (($first->evidence === [] || $next->evidence !== []) && self::keepsRows($first, $next)))) {
                    $candidate = $next;
                    break;
                }
                $maximum = intdiv(count($reserved), 2);
                if ($maximum <= $before) {
                    return $before === 0 ? null : $candidate;
                }
                $reserved = array_slice($reserved, 0, $maximum, true);
            } while (true);
        } while (true);
    }

    /** Whether each section `$first` shows a row of still shows one in `$next`. */
    private static function keepsRows(ResultEnvelope $first, ResultEnvelope $next): bool
    {
        foreach (array_keys(is_array($first->data['sections'] ?? null) ? $first->data['sections'] : []) as $section) {
            if (!empty($first->data[$section]) && empty($next->data[$section])) {
                return false;
            }
        }

        return true;
    }

    /**
     * A nested cursor can itself displace the parent it addresses. Remove
     * those reservations and spend their bytes on rows from the same preview.
     * Each retry removes at least one cursor and never reintroduces it here.
     * @param array<string, array<string, mixed>> $reserved
     * @param Closure(ResultEnvelope): ResultEnvelope $fit
     */
    private static function reachable(ResultEnvelope $preview, array &$reserved, Closure $fit, ?Deadline $budget): ResultEnvelope
    {
        do {
            $count = count($reserved);
            $result = $fit($preview->with(nextSteps: [...$preview->nextSteps, ...array_values($reserved)]));
            if ($result->answer?->reasons === ['response_budget'] || $budget?->spent()) {
                return $result;
            }
            $reserved = array_filter($reserved, static fn(array $action): bool => $result->presentation[$action['section']]['more'] ?? false);
        } while (count($reserved) < $count);
        return $result;
    }

    /** Keep the heading and closing pointer together. Admit whole sections in priority order. */
    private static function brief(ResultEnvelope $result, ResultBudget $encoder, int $bytes): ResultEnvelope
    {
        $brief = $result->data['brief_sections'];
        $sections = $brief['sections'];
        $chosen = [];
        $render = static function (array $chosen) use ($brief, $sections, $result, $bytes): ResultEnvelope {
            $markdown = $brief['head'] . implode('', $chosen) . $brief['closing'];
            return new ResultEnvelope(
                $result->projectId,
                $result->snapshotId,
                sprintf('Generated a %d-byte agent brief.', strlen($markdown)),
                ['markdown' => $markdown, 'omitted_sections' => array_keys(array_diff_key($sections, $chosen)), 'max_bytes' => $bytes],
                warnings: $result->warnings,
                staleness: $result->staleness,
                nextSteps: $result->nextSteps,
                meta: $result->meta,
            );
        };
        foreach ($sections as $name => $section) {
            $candidate = $chosen + [$name => $section];
            if ($encoder->fits($render($candidate))) {
                $chosen = $candidate;
            }
        }
        return $render($chosen);
    }

    /**
     * Treat a nested analytical result as one unit. Try sections within their
     * preferred shares first, then offer the spare space in task order.
     */
    private static function context(ResultEnvelope $result, ResultBudget $encoder, int $bytes, ?Deadline $budget): ResultEnvelope
    {
        $data = $result->data;
        $available = [];
        foreach (['change_impact', 'locations', 'dossiers', 'summary'] as $name) {
            $section = $data['context']['sections'][$name];
            if (!isset($section['content'])) {
                continue;
            }
            $length = strlen(json_encode($section['content'], ResultWire::FLAGS));
            $available[$name] = $section + ['bytes' => $length];
            $data['context']['sections'][$name] = ['status' => 'truncated', 'reason' => 'total_budget', 'original_bytes' => $length];
        }
        $data['budget']['max_bytes'] = $bytes;
        $data['budget']['dossiers_included'] = 0;
        foreach ([true, false] as $preferred) {
            foreach ($available as $name => $section) {
                if ($preferred && $section['bytes'] > $data['budget']['allocations'][$name]) {
                    continue;
                }
                if ($budget?->remainingMs() === 0) {
                    break;
                }
                $candidate = $data;
                $candidate['context']['sections'][$name] = $section;
                if ($name === 'dossiers') {
                    $candidate['budget']['dossiers_included'] = count($section['content']['items']);
                }
                if ($encoder->fits($result->withData($candidate))) {
                    $data = $candidate;
                    unset($available[$name]);
                }
            }
        }
        return new ResultEnvelope(
            $result->projectId,
            $result->snapshotId,
            $result->summary,
            $data,
            $result->evidence,
            $result->warnings,
            $result->truncated || $available !== [],
            $result->staleness,
            $result->nextSteps,
            $result->meta,
            $result->answer,
            $result->presentation,
            $result->bounds,
        );
    }
}
