<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Result\Answer;

/**
 * One section of a change review, with what it adds to the whole answer.
 *
 * A section that could not be evaluated says why in its data and adds no
 * evidence, warnings or truncation.
 */
final readonly class ReviewSection
{
    /**
     * @param array<string, mixed> $data the section as the review reports it, `status` first
     * @param list<array<string, mixed>> $evidence
     * @param array<string, list<mixed>> $ranked
     * @param list<string> $warnings
     * @param array<string, array{found: int, shown: int, more: bool}> $presentation
     */
    public function __construct(
        public Answer $answer,
        public array $data,
        public array $evidence = [],
        public array $warnings = [],
        public bool $truncated = false,
        public array $presentation = [],
        public array $ranked = [],
    ) {}

    /** A section left out, with the reason. */
    public static function notEvaluated(string $reason, string $code = 'not_configured', bool $requested = false): self
    {
        return new self($requested ? Answer::inconclusive($code) : Answer::notEvaluated($code), ['status' => 'not_evaluated', 'reason' => $reason]);
    }
}
