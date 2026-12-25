<?php

declare(strict_types=1);

namespace Knossos\Result;

use InvalidArgumentException;
use JsonSerializable;

/** Coverage of the declared search, independent of freshness and display limits. */
final readonly class Answer implements JsonSerializable
{
    /** @param list<string> $reasons */
    private function __construct(public string $state, public array $reasons)
    {
        foreach ($reasons as $reason) {
            if (trim($reason) === '') {
                throw new InvalidArgumentException('An answer reason must be non-empty.');
            }
        }
    }

    /** All requested work finished. */
    public static function complete(): self
    {
        return new self('complete', []);
    }

    /** Useful evidence survived an unfinished search. */
    public static function partial(string $reason, string ...$others): self
    {
        return new self('partial', array_values(array_unique([$reason, ...$others])));
    }

    /** The available evidence cannot support an answer. */
    public static function inconclusive(string $reason, string ...$others): self
    {
        return new self('inconclusive', array_values(array_unique([$reason, ...$others])));
    }

    /** Local to an optional section. An explicitly requested blocked check is inconclusive. */
    public static function notEvaluated(string $reason): self
    {
        return new self('not_evaluated', [$reason]);
    }

    /**
     * Combine requested sections into one verdict.
     * @param array<array-key, self> $sections Pass only requested sections. Optional
     *     unconfigured checks keep their reasons in the section itself.
     */
    public static function aggregate(array $sections): self
    {
        $supported = false;
        $reasons = [];
        foreach ($sections as $section) {
            if ($section->state === 'not_evaluated') {
                continue;
            }
            $supported = $supported || $section->state !== 'inconclusive';
            array_push($reasons, ...$section->reasons);
        }
        if ($reasons === []) {
            return $supported ? self::complete() : self::inconclusive('no_evaluated_sections');
        }
        return $supported ? self::partial(...$reasons) : self::inconclusive(...$reasons);
    }

    /**
     * The public coverage state and its ordered reasons.
     * @return array{state: string, reasons: list<string>}
     */
    public function jsonSerialize(): array
    {
        return ['state' => $this->state, 'reasons' => $this->reasons];
    }
}
