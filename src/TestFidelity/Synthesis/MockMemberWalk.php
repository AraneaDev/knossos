<?php

declare(strict_types=1);

namespace Knossos\TestFidelity\Synthesis;

use Knossos\Scanner\Protocol\NodeFact;
use Knossos\TestFidelity\TestFidelityGraph;

/**
 * The walk MockMembers::of makes over a mocked type's lineage, nearest
 * first: each declarer's method and property children in source order,
 * the first of a name kept, a Rust trait's and a trait impl's associated
 * items given once, and what is left out gathered with its reason.
 */
final class MockMemberWalk
{
    /** @var list<MockMember> the members kept, in walk order */
    private array $members = [];

    /** @var list<array{name: string, reason: string}> the members left out, with why */
    private array $omitted = [];

    /** @var list<string> the kept members' notes */
    private array $notes = [];

    /** @var array<string, NodeFact> each name met, by its key, with the type that declared it first */
    private array $seen = [];

    /** @var array<string, true> the trait impls whose associated items were given */
    private array $impls = [];

    /** @var array<string, ?string> a Rust struct's mocked method names, with the impl that declares each */
    private array $mocked = [];

    /**
     * @param bool $struct the target is a Rust struct, whose trait impls each declare their own names
     * @param array<string, array<string, mixed>> $entries the struct's trait impls the template gives, by trait
     * @param list<array{name: string, reason: string}> $implOmitted the struct's trait impls left out, with why
     * @param array<string, array{type: ?string, required: bool, line: int, visibility?: string}> $fields the target interface's fields, for its properties
     */
    public function __construct(
        private readonly TestFidelityGraph $graph,
        private readonly NodeFact $target,
        private readonly string $language,
        private readonly bool $struct,
        private readonly array $entries,
        private readonly array $implOmitted,
        private readonly array $fields,
    ) {}

    /**
     * Walks every declarer of `$lineage`, then gives the associated items of
     * each impl that has no method.
     *
     * @param list<NodeFact> $lineage
     */
    public function walk(array $lineage): void
    {
        foreach ($lineage as $declarer) {
            $this->declarer($declarer);
        }
        // An impl without a method gives its associated items all the same.
        foreach ($this->entries as $trait => $entry) {
            if (!isset($this->impls[$trait])) {
                $this->members = [...$this->members, ...self::implAssociated($entry['types'] ?? [], $entry['consts'] ?? [], $this->target, (string) $trait)];
            }
        }
    }

    /**
     * The members kept, in walk order.
     *
     * @return list<MockMember>
     */
    public function members(): array
    {
        return $this->members;
    }

    /**
     * The members left out, with why.
     *
     * @return list<array{name: string, reason: string}>
     */
    public function omitted(): array
    {
        return $this->omitted;
    }

    /**
     * The kept members' notes, in walk order.
     *
     * @return list<string>
     */
    public function notes(): array
    {
        return $this->notes;
    }

    /**
     * Each name met, by its key, with the type that declared it first.
     *
     * @return array<string, NodeFact>
     */
    public function seen(): array
    {
        return $this->seen;
    }

    /** One declarer of the lineage: a Rust trait's associated items, then its method and property children in source order. */
    private function declarer(NodeFact $declarer): void
    {
        if ($this->language === 'rust' && $declarer->kind === 'interface') {
            $this->members = [...$this->members, ...self::associated($declarer)];
        }
        $children = $this->graph->children($declarer);
        usort($children, static fn(NodeFact $a, NodeFact $b): int => [$a->evidence->startLine, $a->displayName] <=> [$b->evidence->startLine, $b->displayName]);
        foreach ($children as $node) {
            if (in_array($node->kind, ['method', 'property'], true)) {
                $this->child($declarer, $node);
            }
        }
    }

    /** One method or property child: the first of its name is weighed as a member, a later one only noted when mockall cannot take it. */
    private function child(NodeFact $declarer, NodeFact $node): void
    {
        $key = $this->key($node);
        if (isset($this->seen[$key])) {
            // A supertrait's method is not an override: mockall gives one expect_name() per mock (G6-14).
            if ($this->language === 'rust' && !$this->struct && $this->seen[$key] !== $declarer) {
                $this->omitted[] = ['name' => $declarer->displayName . '::' . $node->displayName, 'reason' => sprintf('%s declares %s too: mockall cannot mock one method name from two traits', $this->seen[$key]->displayName, $node->displayName)];
            }

            return;
        }
        $this->seen[$key] = $declarer;
        // A method of a generic impl goes with its impl, which is omitted: no block may render it (G6-08g).
        if ($this->struct && is_string($node->attributes['impl_trait'] ?? null) && in_array(['name' => 'impl ' . $node->attributes['impl_trait'], 'reason' => MockMembers::GENERIC_IMPL], $this->implOmitted, true)) {
            return;
        }
        $member = $this->onceByName(MockMemberRules::member($this->graph, $this->target, $declarer, $node, $this->language, $this->fields));
        if ($member instanceof MockMember && $member->implTrait !== null && !isset($this->impls[$member->implTrait])) {
            $this->implItems($member->implTrait, $declarer, $node);
        }
        $this->record($node, $member);
    }

    /** The name a child is told apart by: a PHP name in lower case, a Rust struct's with its impl's trait, since each impl declares its own names. */
    private function key(NodeFact $node): string
    {
        // A Rust struct's trait impls each declare their own names.
        return match ($this->language) {
            'php' => strtolower($node->displayName),
            'rust' => (is_string($node->attributes['impl_trait'] ?? null) ? $node->attributes['impl_trait'] : '') . '#' . $node->displayName,
            default => $node->displayName,
        };
    }

    /** A Rust struct's member, refused when another impl already gave a method its name; anything else as it is. */
    private function onceByName(MockMember|string|null $member): MockMember|string|null
    {
        if ($member instanceof MockMember && $this->language === 'rust' && $this->target->kind !== 'interface') {
            // mockall makes one expect_name() per struct, whichever impl declares the name.
            $short = (string) preg_replace('/^.*::/', '', $member->name);
            if (isset($this->mocked[$short]) && $this->mocked[$short] !== $member->implTrait) {
                return 'mockall cannot mock one method name from two impls';
            }
            $this->mocked[$short] = $member->implTrait;
        }

        return $member;
    }

    /** An impl's associated items, which come once, before its first method: from its `trait_impls` entry, or from the method's own attributes. */
    private function implItems(string $implTrait, NodeFact $declarer, NodeFact $node): void
    {
        $this->impls[$implTrait] = true;
        $this->members = [...$this->members, ...(isset($this->entries[$implTrait])
            ? self::implAssociated($this->entries[$implTrait]['types'] ?? [], $this->entries[$implTrait]['consts'] ?? [], $declarer, $implTrait)
            : self::implAssociated($node->attributes['impl_types'] ?? [], $node->attributes['impl_consts'] ?? [], $declarer, $implTrait))];
    }

    /** Keeps a member with its note, or notes a child left out with its reason; a child of no use is dropped. */
    private function record(NodeFact $node, MockMember|string|null $member): void
    {
        if (is_string($member)) {
            $this->omitted[] = ['name' => $node->displayName, 'reason' => $member];
        } elseif ($member !== null) {
            $this->members[] = $member;
            if ($member->note !== null) {
                $this->notes[] = $member->note;
            }
        }
    }

    /**
     * A Rust trait's associated types and consts, which every impl must
     * give: as members a template renders with a placeholder.
     *
     * @return list<MockMember>
     */
    private static function associated(NodeFact $trait): array
    {
        $members = [];
        foreach (is_array($trait->attributes['associated_types'] ?? null) ? $trait->attributes['associated_types'] : [] as $written) {
            if (is_string($written)) {
                $members[] = new MockMember(TypeText::parameterName($written), 'type', $trait, $trait, type: $written);
            }
        }
        foreach (is_array($trait->attributes['associated_consts'] ?? null) ? $trait->attributes['associated_consts'] : [] as $const) {
            if (is_array($const) && is_string($const['name'] ?? null) && is_string($const['type'] ?? null)) {
                $members[] = new MockMember($const['name'], 'const', $trait, $trait, type: $const['type']);
            }
        }

        return $members;
    }

    /**
     * A trait impl's own associated types and consts, as it writes them:
     * its `trait_impls` entry's `types` and `consts`, or a method's
     * `impl_types` and `impl_consts` from a worker that sends no entry.
     *
     * @param mixed $types
     * @param mixed $consts
     * @return list<MockMember>
     */
    private static function implAssociated(mixed $types, mixed $consts, NodeFact $declarer, string $implTrait): array
    {
        $members = [];
        foreach (is_array($types) ? $types : [] as $type) {
            if (is_array($type) && is_string($type['name'] ?? null) && is_string($type['type'] ?? null)) {
                $members[] = new MockMember($type['name'], 'type', $declarer, $declarer, type: $type['type'], implTrait: $implTrait);
            }
        }
        foreach (is_array($consts) ? $consts : [] as $const) {
            if (is_array($const) && is_string($const['name'] ?? null) && is_string($const['type'] ?? null)) {
                $value = is_string($const['value'] ?? null) ? ['value' => $const['value']] : [];
                $members[] = new MockMember($const['name'], 'const', $declarer, $declarer, $value, type: $const['type'], implTrait: $implTrait);
            }
        }

        return $members;
    }
}
