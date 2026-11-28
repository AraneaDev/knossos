<?php

declare(strict_types=1);

namespace Knossos\TestFidelity\Facts;

/**
 * One assertion on the arguments a double's member was called with, such as `toHaveBeenCalledWith(a, b, c)`.
 */
final readonly class CallMatcher
{
    /**
     * @param int $count how many arguments the matcher lists
     * @param bool $spread whether one of them is a spread, so the real count is open
     * @param list<string> $keywords the keyword names among the arguments (Python), empty when the wire states none
     * @param bool $negated whether the matcher is read through `.not`, so it holds that no call lists those arguments
     * @param list<?array{type: string, value: string}> $literals each listed argument's literal, a `string` or `int` with its value as text, or null for one that is none; empty when the wire states none (G3-19)
     * @param list<array{position: int, parameter: string, argument: string, declared: string}> $refusedArguments the listed literals the member's declared parameter types refuse, as the TypeScript worker's checker reads them: the parameter's 1-based position and name, the literal's text and the type; empty when the wire states none (GS-15 (7))
     */
    public function __construct(
        public string $api,
        public int $line,
        public int $count,
        public bool $spread,
        public array $keywords = [],
        public bool $negated = false,
        public array $literals = [],
        public array $refusedArguments = [],
    ) {}

    /**
     * Read one matcher from a decoded attribute block; null when it is malformed: a keyword list that is not a list of names, or longer than the count, cannot be bound.
     */
    public static function fromArray(mixed $raw): ?self
    {
        if (!is_array($raw)) {
            return null;
        }
        $api = $raw['api'] ?? null;
        $line = $raw['line'] ?? null;
        $count = $raw['count'] ?? null;
        $spread = $raw['spread'] ?? null;
        $negated = $raw['negated'] ?? false;
        if (!is_string($api) || $api === '' || !is_int($line) || $line < 1 || !is_int($count) || $count < 0 || !is_bool($spread) || !is_bool($negated)) {
            return null;
        }

        $keywords = array_key_exists('keywords', $raw) ? $raw['keywords'] : [];
        if (!is_array($keywords) || !array_is_list($keywords) || array_filter($keywords, static fn(mixed $name): bool => !is_string($name) || $name === '') !== [] || count($keywords) > $count) {
            return null;
        }

        return new self($api, $line, $count, $spread, $keywords, $negated, self::literals($raw['literals'] ?? null, $count), self::refused($raw['refused_arguments'] ?? null, $count));
    }

    /**
     * The refused arguments a matcher lists, at most one per argument, in
     * order of position; empty when absent or malformed, so a bad list costs
     * the refusals, never the matcher.
     *
     * @return list<array{position: int, parameter: string, argument: string, declared: string}>
     */
    private static function refused(mixed $raw, int $count): array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > $count) {
            return [];
        }
        $refused = [];
        $after = 0;
        foreach ($raw as $entry) {
            $position = is_array($entry) ? $entry['position'] ?? null : null;
            $texts = is_array($entry) ? [$entry['parameter'] ?? null, $entry['argument'] ?? null, $entry['declared'] ?? null] : [];
            if (!is_int($position) || $position <= $after || $position > $count || count(array_filter($texts, static fn(mixed $text): bool => is_string($text) && $text !== '')) !== 3) {
                return [];
            }
            /** @var array{string, string, string} $texts */
            [$parameter, $argument, $declared] = $texts;
            $refused[] = ['position' => $position, 'parameter' => $parameter, 'argument' => $argument, 'declared' => $declared];
            $after = $position;
        }

        return $refused;
    }

    /**
     * The literals a matcher lists, one per argument; empty when absent or
     * malformed, so a bad list costs the literals, never the matcher.
     *
     * @return list<?array{type: string, value: string}>
     */
    private static function literals(mixed $raw, int $count): array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) !== $count) {
            return [];
        }
        $literals = [];
        foreach ($raw as $entry) {
            if ($entry === null) {
                $literals[] = null;
                continue;
            }
            $type = is_array($entry) ? $entry['type'] ?? null : null;
            $value = is_array($entry) ? $entry['value'] ?? null : null;
            if (!in_array($type, ['string', 'int'], true) || !is_string($value)) {
                return [];
            }
            $literals[] = ['type' => $type, 'value' => $value];
        }

        return $literals;
    }
}
