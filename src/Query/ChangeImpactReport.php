<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Result\Answer;

/** Describe the evidence and limits shared by change and test impact results. */
final class ChangeImpactReport
{
    /**
     * Include unresolved inputs alongside any limits on the traversal.
     * @param list<string> $reasons
     * @param list<string> $unresolved
     */
    public static function answer(array $reasons, array $unresolved, bool $hasEvidence): Answer
    {
        if ($unresolved !== []) {
            $reasons[] = 'unresolved_files';
        }
        return QueryCoverage::search($reasons, $hasEvidence);
    }

    /**
     * Carry the search recovery details forward with the final answer's remaining reasons.
     *
     * @param array<string, mixed> $search
     * @return array<string, mixed>
     */
    public static function recovery(array $search, Answer $answer): array
    {
        return isset($search['recovery']) ? ['recovery' => [...$search['recovery'], 'remaining_reasons' => $answer->reasons]] : [];
    }

    /** Describe the observed impact or the cause of an unsupported answer. */
    public static function summary(Answer $answer, int $files, int $direct, int $found): string
    {
        if ($answer->state === 'inconclusive') {
            return QueryCoverage::cause($answer);
        }
        return sprintf('Mapped %d changed file%s to %d direct and %s%d impacted component%s.', $files, $files === 1 ? '' : 's', $direct, $answer->state === 'partial' ? 'at least ' : '', $found, $found === 1 ? '' : 's');
    }

    /**
     * Keep traversal limits and counts separate from legacy cut reasons.
     * @param array<string, mixed> $bounds
     * @return array<string, mixed>
     */
    public static function bounds(array $bounds): array
    {
        unset($bounds['truncation_reasons']);
        return $bounds;
    }
}
