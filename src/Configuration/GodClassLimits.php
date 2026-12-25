<?php

declare(strict_types=1);

namespace Knossos\Configuration;

/**
 * When a class carries too much: how many of the three limits it has to reach.
 *
 * No single value says it. The second longest class of this repository is a
 * catalogue of tool definitions, and its most used one has 190 lines; either
 * would head a list ranked by one number.
 *
 * @phpstan-type Measures array{lines: int, methods: int, fan_out: int}
 */
final readonly class GodClassLimits
{
    /** Lines, methods, classes used, and how many of those three make a candidate. */
    public const DEFAULTS = ['lines' => 500, 'methods' => 20, 'fan_out' => 15, 'reached' => 2];

    /** Each limit is reached at its value, not past it. */
    public function __construct(
        public int $lines = self::DEFAULTS['lines'],
        public int $methods = self::DEFAULTS['methods'],
        public int $fanOut = self::DEFAULTS['fan_out'],
        public int $reached = self::DEFAULTS['reached'],
    ) {}

    /**
     * The limits a class reaches, by name.
     *
     * @param Measures $measures
     * @return list<string>
     */
    public function reachedBy(array $measures): array
    {
        return array_keys(array_filter($this->values(), static fn(int $limit, string $name): bool => $measures[$name] >= $limit, ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Whether a class reaches enough limits to be a candidate.
     *
     * @param Measures $measures
     */
    public function judges(array $measures): bool
    {
        return count($this->reachedBy($measures)) >= $this->reached;
    }

    /**
     * Each value as a share of its limit, added up, to order candidates that reach equally many.
     *
     * @param Measures $measures
     */
    public function excess(array $measures): float
    {
        return (float) array_sum(array_map(static fn(int $limit, string $name): float => $measures[$name] / $limit, $this->values(), array_keys($this->values())));
    }

    /**
     * The three limits under the names their measures have.
     *
     * @return array{lines: int, methods: int, fan_out: int}
     */
    private function values(): array
    {
        return ['lines' => $this->lines, 'methods' => $this->methods, 'fan_out' => $this->fanOut];
    }
}
