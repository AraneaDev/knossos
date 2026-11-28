<?php

declare(strict_types=1);

namespace KnossosPhpScanner\TestFacts;

use KnossosPhpScanner\Signature;
use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * One test double as the collector learns about it: what made it, what it
 * stands in for, and the members the test configures on it, merged by name
 * across every chain that reaches it.
 */
final class DoubleRecord
{
    /** @var array<string, array{name: string, line: int, api: string, params?: list<array<string, mixed>>, called_with: list<array{api: string, line: int, count: int, spread: bool, literals?: list<?array{type: string, value: string}>}>, returns: list<array<string, mixed>>}> by lower-case name */
    private array $members = [];

    /** @var array<int, true> the lines that call the double or hand it on */
    private array $sites = [];

    /**
     * @var array<string, list<array{?Expr, int, bool}>> by member, each way the test makes it answer: the value
     * it returns (null when the source does not state one), where that is set, and whether it is one plain value for any call
     */
    private array $answers = [];

    /** Whether the framework lets the double stub protected members. */
    public bool $allowsProtected = false;

    /**
     * @var list<string>|null the further classes and interfaces the double is made to implement, fully qualified
     * (Mockery's `mock(A::class, B::class)`); null when an argument may name one the syntax does not show
     */
    public ?array $alsoImplements = [];

    /** Whether the test stubs the double through Mockery: `shouldReceive()`, `allows()`, `expects()`. */
    public bool $stubbed = false;

    /** The canonical name of the test the double is made in; null for one made outside any test. */
    public ?string $testCase = null;

    /**
     * @param Node $node the expression that makes the double, which places it
     * @param string|null $target the class it replaces, fully qualified; null when the code does not name one
     * @param string $subject what the double's display name adds to its pattern
     */
    public function __construct(
        public readonly Node $node,
        public readonly string $framework,
        public readonly string $pattern,
        public readonly ?string $target,
        public readonly bool $automock,
        public readonly string $subject = '',
    ) {}

    /**
     * Record a member the test names, once: a later mention, in any case as
     * PHP matches method names, keeps the first spelling, line and api. A
     * name that is not a PHP method name names no member, and says so with
     * false.
     */
    public function member(string $name, int $line, string $api): bool
    {
        if (preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $name) !== 1) {
            return false;
        }
        $this->members[strtolower($name)] ??= ['name' => $name, 'line' => $line, 'api' => $api, 'called_with' => [], 'returns' => []];

        return true;
    }

    /**
     * Record a value the test pins a member to return; `$plain` when it is
     * the member's one answer to any call, not one of several in turn nor
     * one for some arguments only.
     */
    public function pin(string $name, string $api, Expr $value, int $line, bool $plain = true): void
    {
        if (!isset($this->members[strtolower($name)])) {
            return;
        }
        $type = PinnedType::of($value);
        $this->answers[strtolower($name)][] = [$value, $value->getStartFilePos(), $plain];
        $ancestors = PinnedType::ancestors($type);
        $constant = PinnedType::fetched($value);
        $this->members[strtolower($name)]['returns'][] = ['api' => $api, 'line' => $line, 'once' => false, 'assignable' => 'unknown', 'typed' => $type !== PinnedType::UNKNOWN, 'type' => $type, ...($ancestors === [] ? [] : ['type_ancestors' => $ancestors]), ...($constant === null ? [] : ['constant' => $constant])];
    }

    /** Record a value the test makes a member return without stating it, such as a callback's result. */
    public function unknownPin(string $name, string $api, int $line, int $position): void
    {
        if (isset($this->members[strtolower($name)])) {
            $this->answer($name, $position);
            $this->members[strtolower($name)]['returns'][] = ['api' => $api, 'line' => $line, 'once' => false, 'assignable' => 'unknown', 'typed' => false, 'type' => PinnedType::UNKNOWN];
        }
    }

    /**
     * Record that a member returns the double itself (`willReturnSelf()`): an
     * instance of the class it replaces, when the code names one.
     */
    public function selfPin(string $name, string $api, int $line, int $position): void
    {
        if (!isset($this->members[strtolower($name)])) {
            return;
        }
        $this->answer($name, $position);
        if ($this->target !== null) {
            $this->members[strtolower($name)]['returns'][] = ['api' => $api, 'line' => $line, 'once' => false, 'assignable' => 'unknown', 'typed' => true, 'type' => 'class:' . $this->target];
        }
    }

    /**
     * Record the parameters of the function a member is replaced with
     * (`willReturnCallback(function (string $to) {...})`), once; a callback
     * that is not written in place, or whose signature is cut short, has none.
     */
    public function replacement(string $name, ?Expr $callback): void
    {
        if (!isset($this->members[strtolower($name)]) || isset($this->members[strtolower($name)]['params']) || !($callback instanceof Expr\Closure || $callback instanceof Expr\ArrowFunction)) {
            return;
        }
        $signature = Signature::of($callback);
        if (!isset($signature['truncated'])) {
            $this->members[strtolower($name)]['params'] = $signature['params'];
        }
    }

    /** Record that the test shapes what a member returns in a way the source does not state as one value: a map, a throw. */
    public function answer(string $name, int $position): void
    {
        if (isset($this->members[strtolower($name)])) {
            $this->answers[strtolower($name)][] = [null, $position, false];
        }
    }

    /**
     * Each way the test makes a member answer: its value, where it is set, and whether it is one plain value.
     *
     * @return list<array{?Expr, int, bool}>
     */
    public function answersOf(string $name): array
    {
        return $this->answers[strtolower($name)] ?? [];
    }

    /** Whether the double is a Mockery spy the test never stubs, so every call on it returns null. */
    public function isUnconfiguredSpy(): bool
    {
        return in_array($this->pattern, ['Mockery::spy', 'laravel.spy'], true) && !$this->stubbed;
    }

    /**
     * Record an assertion on the arguments a member is called with, and the
     * literal each argument is, when any is one.
     *
     * @param list<?array{type: string, value: string}> $literals
     */
    public function matcher(string $name, string $api, int $line, int $count, bool $spread, array $literals = []): void
    {
        if (isset($this->members[strtolower($name)])) {
            $listed = array_filter($literals, static fn(?array $literal): bool => $literal !== null) === [] ? [] : ['literals' => $literals];
            $this->members[strtolower($name)]['called_with'][] = ['api' => $api, 'line' => $line, 'count' => $count, 'spread' => $spread, ...$listed];
        }
    }

    /** Record a line that calls the double or hands it to other code. */
    public function reach(int $line): void
    {
        $this->sites[$line] = true;
    }

    /**
     * The double's `test_double` attributes, in the wire shape.
     *
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        $members = [];
        foreach ($this->members as $member) {
            if ($member['called_with'] === []) {
                unset($member['called_with']);
            }
            $members[] = $member;
        }

        return [
            'framework' => $this->framework,
            'pattern' => $this->pattern,
            'target' => $this->target === null ? ['kind' => 'unknown'] : ['kind' => 'class', 'export' => $this->target],
            'automock' => $this->automock,
            'invocations' => count($this->sites),
            ...($this->allowsProtected ? ['allows_protected' => true] : []),
            ...($this->alsoImplements === null ? ['also_implements_open' => true] : ($this->alsoImplements === [] ? [] : ['also_implements' => $this->alsoImplements])),
            ...($this->testCase === null ? [] : ['test_case' => $this->testCase]),
            'members' => $members,
        ];
    }

    /** The name a reader sees: the pattern, then the class or facade it stands in for. */
    public function displayName(): string
    {
        $subject = $this->target ?? $this->subject;

        return $subject === '' ? $this->pattern : $this->pattern . ' ' . $subject;
    }
}
