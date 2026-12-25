<?php

declare(strict_types=1);

namespace Knossos\Result;

/** Immutable identity and original search verdicts shared by every offset in a ranked list. */
final readonly class PageScope
{
    /** A cursor reads only the named section. Search recovery remains a separate action.
     * @return array<string, mixed>
     */
    public static function action(string $project, string $section, string $cursor): array
    {
        return ['kind' => 'query', 'tool' => 'continue_result', 'section' => $section, 'args' => ['project_id' => $project, 'cursor' => $cursor]];
    }

    /** Use the authorized canonical root and the active scan that produced the rows. */
    public function __construct(
        public string $root,
        public string $projectId,
        public string $snapshotId,
        public string $queryDigest,
        public string $section,
        public Answer $answer,
        public ?string $historyGeneration = null,
        public ?string $operation = null,
        public ?Answer $sectionAnswer = null,
        public ?string $archiveGeneration = null,
    ) {}

    /**
     * Hash effective search arguments after defaults and normalization, excluding
     * transport and presentation options. Map ordering has no semantic effect.
     *
     * @param array<array-key, mixed> $arguments
     */
    public static function digest(string $operation, array $arguments): string
    {
        return hash('sha256', json_encode([$operation, self::ordered($arguments)], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * Recursively sort associative keys, retaining the order of lists.
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private static function ordered(array $values): array
    {
        if (!array_is_list($values)) {
            ksort($values, SORT_STRING);
        }
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = self::ordered($value);
            }
        }
        return $values;
    }

    /** Persist only scope fields, machine-readable verdicts and the digest, never query arguments. */
    public function encode(): ?string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $this->queryDigest)
            || !preg_match('/^[a-z][a-z0-9_.]{0,255}$/D', $this->section)
            || ($this->operation !== null && !preg_match('/^[a-z][a-z0-9_]{0,127}$/D', $this->operation))
            || $this->root === '' || $this->projectId === '' || $this->snapshotId === '') {
            return null;
        }
        foreach ([$this->answer, $this->sectionAnswer] as $answer) {
            foreach ($answer->reasons ?? [] as $reason) {
                if (!preg_match('/^[a-z][a-z0-9_.:-]{0,127}$/D', $reason)) {
                    return null;
                }
            }
        }
        return json_encode($this, JSON_THROW_ON_ERROR);
    }

    /** Restore only known fields and verdicts from local storage. */
    public static function decode(string $json): self
    {
        $scope = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        $scope['answer'] = self::verdict($scope['answer']);
        if (isset($scope['sectionAnswer'])) {
            $scope['sectionAnswer'] = self::verdict($scope['sectionAnswer']);
        }
        return new self(...$scope);
    }

    /**
     * Reconstitute verdicts through the same constructors used by producers.
     * @param array{state: string, reasons: list<string>} $record
     */
    public static function verdict(array $record): Answer
    {
        return match ($record['state']) {
            'complete' => Answer::complete(),
            'partial' => Answer::partial(...$record['reasons']),
            'inconclusive' => Answer::inconclusive(...$record['reasons']),
            'not_evaluated' => Answer::notEvaluated(...$record['reasons']),
            default => throw new \UnexpectedValueException('Unknown stored verdict.'),
        };
    }
}
