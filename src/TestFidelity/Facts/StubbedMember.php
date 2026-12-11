<?php

declare(strict_types=1);

namespace Knossos\TestFidelity\Facts;

/**
 * One member of a test double that the test configures, with the values it pins.
 */
final readonly class StubbedMember
{
    /** How the test named the member: the TypeScript worker's forms, then PHPUnit's, Mockery's and Prophecy's, then Python's, then Rust's. */
    private const APIS = ['spyOn', 'mockFactoryKey', 'objectLiteralKey', 'instance-member', 'method', 'shouldReceive', 'configured', 'partial', 'addMethods', 'prophecy', 'shouldHaveReceived', 'patch', 'patch.object', 'patch.multiple', 'patch.dict', 'spy', 'setattr', 'attribute', 'assigned', 'expect', 'context', 'when', 'mock', 'mock_fn', 'given', 'impl', 'unknown'];

    /**
     * @param list<mixed>|null $params the member's signature parameters as the wire states them
     * @param list<PinnedValue> $returns
     * @param list<CallMatcher> $calledWith the argument-list assertions on the member, empty when the wire states none
     * @param 'raises'|'wraps'|null $replacement what replaces the member: one that only raises (a tripwire), one that calls the original (a spy), or null for anything else
     * @param string|null $seam another private member the test calls on the receiver it patches, which makes the patch a seam of the unit under test
     */
    public function __construct(
        public string $name,
        public int $line,
        public string $api,
        public ?array $params,
        public array $returns,
        public array $calledWith = [],
        public ?string $replacement = null,
        public ?string $seam = null,
    ) {}

    /**
     * Read one member from a decoded attribute block; null when it is malformed.
     */
    public static function fromArray(mixed $raw): ?self
    {
        if (!is_array($raw)) {
            return null;
        }
        foreach (['name', 'line', 'api', 'returns'] as $required) {
            if (!array_key_exists($required, $raw)) {
                return null;
            }
        }
        $name = $raw['name'] ?? null;
        $line = $raw['line'] ?? null;
        $api = $raw['api'] ?? null;
        $params = $raw['params'] ?? null;
        $rawReturns = $raw['returns'];
        if (!is_string($name) || $name === '' || !is_int($line) || $line < 1 || !is_string($api) || !in_array($api, self::APIS, true)) {
            return null;
        }
        if (($params !== null && (!is_array($params) || !array_is_list($params))) || !is_array($rawReturns) || !array_is_list($rawReturns)) {
            return null;
        }
        $returns = [];
        foreach ($rawReturns as $rawReturn) {
            $pinned = PinnedValue::fromArray($rawReturn);
            if ($pinned === null) {
                return null;
            }
            $returns[] = $pinned;
        }

        $replacement = $raw['replacement'] ?? null;
        $seam = $raw['seam'] ?? null;

        return new self(
            $name,
            $line,
            $api,
            $params,
            $returns,
            self::calledWith($raw['called_with'] ?? null),
            in_array($replacement, ['raises', 'wraps'], true) ? $replacement : null,
            is_string($seam) && $seam !== '' ? $seam : null,
        );
    }

    /**
     * The names of the members a double's decoded attribute block says it
     * stubs, each once, in the order written; a malformed entry is skipped.
     *
     * @return list<string>
     */
    public static function namesIn(mixed $attributes): array
    {
        $names = [];
        foreach (is_array($attributes) && is_array($attributes['members'] ?? null) ? $attributes['members'] : [] as $member) {
            if (is_array($member) && is_string($member['name'] ?? null) && $member['name'] !== '') {
                $names[$member['name']] = true;
            }
        }

        return array_map('strval', array_keys($names));
    }

    /**
     * Read the matchers, dropping any that is malformed so one bad entry never costs the double.
     *
     * @return list<CallMatcher>
     */
    private static function calledWith(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return [];
        }
        $matchers = [];
        foreach ($raw as $rawMatcher) {
            $matcher = CallMatcher::fromArray($rawMatcher);
            if ($matcher !== null) {
                $matchers[] = $matcher;
            }
        }

        return $matchers;
    }
}
