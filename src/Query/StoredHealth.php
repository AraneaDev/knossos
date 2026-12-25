<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Result\ResultEnvelope;
use ReflectionMethod;

/**
 * The health answer from what the last scan prepared, and computed when that
 * is not the question asked or no longer the answer to it.
 *
 * Only the question with every option at its default is kept, one row per
 * project. The two timeouts are not part of the question: a complete answer
 * is the same under any, so the served one reports the caller's.
 */
final readonly class StoredHealth
{
    private const OPERATION = 'health';
    private const OPTIONS = 'default';

    /** Beside the answer: the stamp a patient computation came out incomplete for. */
    private const INCOMPLETE = 'incomplete';

    /** As long as an answer nobody waits for may take: the longest either search accepts. */
    private const PATIENT_MS = 60_000;

    /** The argument and the bound each timeout goes by. */
    private const TIMEOUTS = ['timeoutMs' => 'timeout_ms', 'candidateTimeoutMs' => 'candidate_timeout_ms'];

    /** @param ArchitectureHealthQuery $query computes what is not kept */
    public function __construct(private ArchitectureHealthQuery $query, private AnswerInputs $inputs, private StoredAnswers $answers) {}

    /**
     * {@see ArchitectureHealthQuery::architectureHealth()}, with its parameters by position or by name.
     */
    public function answer(string $projectId, mixed ...$arguments): ResultEnvelope
    {
        $timeouts = self::timeoutsOfDefaultQuestion($arguments);
        if ($timeouts === null) {
            return $this->query->architectureHealth($projectId, ...$arguments);
        }
        $stamp = $this->inputs->stamp($projectId);
        $stored = $this->stored($projectId, $stamp);
        if ($stored !== null) {
            return self::under($stored, $timeouts);
        }
        $computed = $this->query->architectureHealth($projectId, ...$arguments);
        $this->keep($projectId, $stamp, $computed);

        return $computed;
    }

    /**
     * Whether {@see warm()} has nothing to add until an input changes: the
     * answer is kept, or the last attempt found it cannot be whole.
     */
    public function settled(string $projectId): bool
    {
        $stamp = $this->inputs->stamp($projectId);

        return $this->stored($projectId, $stamp) !== null || ($stamp !== null && $this->answers->get($projectId, self::OPERATION, self::INCOMPLETE, $stamp) === true);
    }

    /** Computes the default answer and keeps it; false when it is incomplete, which is remembered, or an input changed meanwhile. */
    public function warm(string $projectId): bool
    {
        $stamp = $this->inputs->stamp($projectId);
        if ($stamp === null) {
            return false;
        }
        $answer = $this->query->architectureHealth($projectId, timeoutMs: self::PATIENT_MS, candidateTimeoutMs: self::PATIENT_MS);
        if ($answer->answer?->state !== 'complete') {
            $this->answers->put($projectId, self::OPERATION, self::INCOMPLETE, $stamp, true);
        }

        return $this->keep($projectId, $stamp, $answer);
    }

    /** What the kept answer depends on, as it is now ({@see AnswerInputs::stamp()}). */
    public function stamp(string $projectId): ?string
    {
        return $this->inputs->stamp($projectId);
    }

    /** The kept answer for `$stamp`, when there is one. */
    private function stored(string $projectId, ?string $stamp): ?ResultEnvelope
    {
        $answer = $stamp === null ? null : $this->answers->get($projectId, self::OPERATION, self::OPTIONS, $stamp);

        return $answer instanceof ResultEnvelope ? $answer : null;
    }

    /** Keeps `$answer` when it is whole and nothing changed since `$stamp`; whether it did. */
    private function keep(string $projectId, ?string $stamp, ResultEnvelope $answer): bool
    {
        if ($stamp === null || $answer->answer?->state !== 'complete' || $this->inputs->stamp($projectId) !== $stamp) {
            return false;
        }
        $this->answers->put($projectId, self::OPERATION, self::OPTIONS, $stamp, $answer);

        return true;
    }

    /**
     * The timeouts of a call that leaves everything else at its default, by
     * the bound that reports each; null for any other question.
     *
     * @param array<int|string, mixed> $arguments after the project
     * @return array<string, int>|null
     */
    private static function timeoutsOfDefaultQuestion(array $arguments): ?array
    {
        $timeouts = [];
        foreach (array_slice((new ReflectionMethod(ArchitectureHealthQuery::class, 'architectureHealth'))->getParameters(), 1) as $position => $parameter) {
            $name = $parameter->getName();
            $default = $parameter->getDefaultValue();
            $given = $arguments[$name] ?? $arguments[$position] ?? $default;
            if (isset(self::TIMEOUTS[$name])) {
                $timeouts[self::TIMEOUTS[$name]] = (int) $given;
            } elseif ($given !== $default) {
                return null;
            }
        }

        return $timeouts;
    }

    /**
     * `$answer` as the caller's timeouts would have it.
     *
     * @param array<string, int> $timeouts
     */
    private static function under(ResultEnvelope $answer, array $timeouts): ResultEnvelope
    {
        $data = $answer->data;
        $data['bounds'] = array_replace($data['bounds'], $timeouts);

        return new ResultEnvelope(...array_replace(get_object_vars($answer), ['data' => $data, 'bounds' => array_replace($answer->bounds, $timeouts)]));
    }
}
