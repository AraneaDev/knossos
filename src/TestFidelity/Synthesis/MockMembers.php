<?php

declare(strict_types=1);

namespace Knossos\TestFidelity\Synthesis;

use Knossos\Scanner\Protocol\NodeFact;
use Knossos\TestFidelity\Facts\FieldLists;
use Knossos\TestFidelity\TestFidelityGraph;

/**
 * What a mock of one class, interface or trait must answer (Decision 5):
 * its public instance methods, declared or inherited along `extends`,
 * `implements` and `uses_trait`, nearest first, and an interface's
 * properties; what is left out because it cannot be rendered faithfully
 * (`omitted`, with why); and whether the list is the whole of it
 * (`complete`).
 *
 * Left out without a word: constructors, Python dunders, static members (a
 * Rust associated function of a struct), and private or protected ones, a
 * Python `__x` included. A Python `_x` is kept with a note (preflight F27).
 * A Rust `visibility` is absent for public and set for anything narrower
 * (preflight F6): `private` leaves the member out, while a restricted one
 * (`pub(crate)`) is kept with a note, since the crate's own tests, where a
 * `mock!` of a struct lives, call it. A Rust trait's associated function
 * stays, since an `impl` must give it.
 *
 * The list is not complete when a member is omitted, when an ancestor or a
 * supertrait is outside the scan (but an auto trait, `Send`, `Sync`,
 * `Unpin` or `Sized`, which every mock is or needs no impl of, or a std
 * trait whose methods the template spells itself, `Display`), when a type of the lineage has an open or
 * no complete name list, when Python methods may be rewritten, or when a
 * PHP `__call` answers any name.
 */
final readonly class MockMembers
{
    /**
     * @param list<MockMember> $members
     * @param list<array{name: string, reason: string}> $omitted
     * @param list<string> $notes
     * @param list<array{trait: string, unsafe: bool}> $impls a Rust struct's trait impls the template gives, in source order, method-less ones included
     */
    private function __construct(
        public NodeFact $target,
        public string $language,
        public array $members,
        public array $omitted,
        public bool $complete,
        public array $notes,
        public TestFidelityGraph $graph,
        public array $impls = [],
    ) {}

    /** The auto and marker traits a mock has, or needs no impl of, by name. */
    private const MARKER_TRAITS = ['Send', 'Sync', 'Unpin', 'Sized', 'UnwindSafe', 'RefUnwindSafe'];

    /** A Rust supertrait outside the scan whose one method the template writes out (`Display::fmt`), by the parent reference's pattern. */
    private const SPELLED_SUPERTRAIT = '/(?:^|:)Display$/';

    /**
     * The std supertraits of a Rust trait target the template spells itself:
     * `Display` when the target names it as a supertrait; empty otherwise.
     *
     * @return list<string>
     */
    public function spelledSupertraits(): array
    {
        if ($this->language !== 'rust' || $this->target->kind !== 'interface') {
            return [];
        }
        $found = [];
        $this->graph->lineageThrough($this->target, static function (string $parent) use (&$found): bool {
            if (preg_match(self::SPELLED_SUPERTRAIT, $parent) === 1) {
                $found['Display'] = true;
            }

            return true;
        });

        return array_keys($found);
    }

    /** Why a generic impl is omitted, with every method it writes; MockMemberWalk leaves out each such method by it. */
    public const GENERIC_IMPL = 'a generic impl (impl<T>): its parameters are not recorded';

    /**
     * The members of `$target` over `$graph`, which holds its lineage.
     *
     * @param bool $cut the lineage was cut at a bound, so it may hold more
     * @param list<array<string, mixed>> $impls a Rust struct's `trait_impls` entries, every impl the scan saw for it
     */
    public static function of(TestFidelityGraph $graph, NodeFact $target, string $language, bool $cut = false, array $impls = []): self
    {
        $implList = $impls;
        $struct = $language === 'rust' && $target->kind !== 'interface';
        [$blocks, $entries, $implNotes, $implOmitted, $external] = $struct ? self::implBlocks($graph, $target, $implList) : [[], [], [], [], false];
        $fields = $target->kind === 'interface' && $language === 'typescript' ? (FieldLists::of($graph, $target)?->fields() ?? []) : [];
        // A Rust struct inherits nothing: its trait impls are its own children, each naming its trait.
        $lineage = $language === 'rust' && $target->kind !== 'interface' ? [$target] : $graph->lineage($target);
        $walk = new MockMemberWalk($graph, $target, $language, $struct, $entries, $implOmitted, $fields);
        $walk->walk($lineage);
        $members = $walk->members();
        $omitted = [...$walk->omitted(), ...$implOmitted];
        // An impl a method of which was left out is not given at all: a block missing it would not compile.
        $blocks = array_values(array_filter($blocks, static function (array $block) use ($entries, $members): bool {
            $given = array_map(static fn(MockMember $member): string => (string) preg_replace('/^.*::/', '', $member->name), array_filter($members, static fn(MockMember $member): bool => $member->kind === 'method' && $member->implTrait === $block['trait']));
            $listed = $entries[$block['trait']]['methods'] ?? [];

            return array_diff(is_array($listed) ? $listed : [], $given) === [];
        }));
        foreach (self::unseenNames($graph, $target, $language, $walk->seen(), $fields) as $name) {
            $omitted[] = ['name' => $name, 'reason' => 'no signature recorded: an accessor, a docblock @method, or a member the scan gives no node'];
        }
        // A struct's impls, when the worker lists them, say what is outside the scan, impl by impl.
        $open = $struct && $implList !== [] ? ($cut ? self::openness($graph, $target, $language, true) : []) : self::openness($graph, $target, $language, $cut);
        $notes = [...$walk->notes(), ...$open, ...$implNotes];
        if ($members === [] && $blocks === []) {
            $notes[] = sprintf('%s has no member a mock can stand in for.', $target->displayName);
        }

        return new self($target, $language, $members, $omitted, $open === [] && $omitted === [] && !$external, $notes, $graph, $blocks);
    }

    /**
     * The target's own type parameters as written (`T`, `K extends string`), from its `type_params`.
     *
     * @return list<string>
     */
    public function typeParams(): array
    {
        return self::typeParamsOf($this->target);
    }

    /**
     * A node's `type_params` as written.
     *
     * @return list<string>
     */
    public static function typeParamsOf(NodeFact $node): array
    {
        $params = $node->attributes['type_params'] ?? [];

        return is_array($params) ? array_values(array_filter($params, is_string(...))) : [];
    }

    /** The template's second comment line: how many members, what was left out, and whether it is all. */
    public function summary(): string
    {
        $count = count($this->members);
        $omitted = count($this->omitted);

        return sprintf('%d member%s%s; %s', $count, $count === 1 ? '' : 's', $omitted === 0 ? '' : sprintf(', %d omitted', $omitted), $this->complete ? 'complete' : 'incomplete: see omitted and notes');
    }

    /**
     * The blocks a struct's mock gives, one per trait impl the worker saw,
     * and what is said of the others: an auto or marker trait (`Send`,
     * `Sync`) needs none, `Copy` cannot be mocked, an `impl<T>` cannot be
     * written without its parameters, and a trait outside the scan may have
     * default methods the impl does not write, so the list is not whole.
     *
     * @param list<array<string, mixed>> $implList
     * @return array{list<array{trait: string, unsafe: bool}>, array<string, array<string, mixed>>, list<string>, list<array{name: string, reason: string}>, bool}
     */
    private static function implBlocks(TestFidelityGraph $graph, NodeFact $target, array $implList): array
    {
        $inScan = [];
        foreach ($graph->lineageThrough($target, static fn(): bool => true)[0] as $type) {
            if ($type->kind === 'interface') {
                $inScan[$type->displayName] = true;
            }
        }
        $blocks = $entries = $notes = $omitted = [];
        $external = false;
        foreach ($implList as $entry) {
            $trait = is_string($entry['trait'] ?? null) ? $entry['trait'] : null;
            if ($trait === null || isset($entries[$trait])) {
                continue;
            }
            $name = (string) preg_replace('/^.*::/', '', (string) preg_replace('/<.*$/s', '', $trait));
            if (in_array($name, self::MARKER_TRAITS, true)) {
                continue;
            }
            if ($name === 'Copy') {
                $notes[] = sprintf('%s implements Copy: a mock cannot be Copy, so that impl is left out.', $target->displayName);
                continue;
            }
            if (($entry['generics'] ?? false) === true) {
                $omitted[] = ['name' => 'impl ' . $trait, 'reason' => self::GENERIC_IMPL];
                continue;
            }
            if (!isset($inScan[$name])) {
                $external = true;
                $notes[] = sprintf('%s implements %s, a trait outside the scan: its methods the impl does not write (defaults) are not listed.', $target->displayName, $trait);
            }
            $entries[$trait] = $entry;
            $blocks[] = ['trait' => $trait, 'unsafe' => ($entry['unsafe'] ?? false) === true];
        }

        return [$blocks, $entries, $notes, $omitted, $external];
    }

    /**
     * The names a lineage's `member_names` lists that no child node, field
     * or left-out member answers: an accessor, a PHP `@method`, a member the
     * type checker reads without a node. A Python list also names data
     * attributes, which a mock built from the class has, so it is not read.
     *
     * @param array<string, NodeFact> $seen
     * @param array<string, mixed> $fields
     * @return list<string>
     */
    private static function unseenNames(TestFidelityGraph $graph, NodeFact $target, string $language, array $seen, array $fields): array
    {
        if (!in_array($language, ['typescript', 'php'], true)) {
            return [];
        }
        $names = [];
        foreach ($graph->lineage($target) as $type) {
            $own = FieldLists::of($graph, $type)?->fields() ?? [];
            foreach (is_array($type->attributes['member_names'] ?? null) ? $type->attributes['member_names'] : [] as $name) {
                $key = $language === 'php' ? strtolower((string) $name) : (string) $name;
                if (is_string($name) && !isset($seen[$key]) && !isset($fields[$name]) && !isset($own[$name]) && !self::isBuiltIn($name, $language, $type)) {
                    $names[$name] = true;
                }
            }
        }
        $names = array_map(strval(...), array_keys($names));
        sort($names, SORT_STRING);

        return $names;
    }

    /** Whether a listed name is one a mock needs nothing for: a constructor, an enum's built-ins, an ECMAScript `#private` name no double reaches. */
    private static function isBuiltIn(string $name, string $language, NodeFact $type): bool
    {
        return $language === 'php' ? strcasecmp($name, '__construct') === 0 || $type->kind === 'enum' : $name === 'constructor' || str_starts_with($name, '#');
    }

    /**
     * Why the member list may not be the whole of it; empty when it is.
     *
     * @return list<string>
     */
    private static function openness(TestFidelityGraph $graph, NodeFact $target, string $language, bool $cut): array
    {
        $why = [];
        if ($cut) {
            $why[] = sprintf('%s inherits from more types than one read takes; members past them are not listed.', $target->displayName);
        }
        // A Rust auto trait needs no impl: every mock is Send, Sync, Unpin and Sized as its fields are.
        $unseen = $language === 'rust'
            ? $graph->lineageThrough($target, static fn(string $parent): bool => preg_match('/(?:^|:)(?:Send|Sync|Unpin|Sized)$/', $parent) !== 1 && ($target->kind !== 'interface' || preg_match(self::SPELLED_SUPERTRAIT, $parent) !== 1))[1]
            : $graph->hasUnseenAncestor($target);
        if ($unseen) {
            $why[] = $language === 'rust'
                ? ($target->kind === 'interface'
                    ? sprintf('%s has a supertrait outside the scan: mock! needs its impl too, and its methods are not listed.', $target->displayName)
                    : sprintf('%s implements a trait outside the scan: its methods the impl does not write (defaults) are not listed.', $target->displayName))
                : sprintf('%s inherits from a type outside the scan, whose members are not listed.', $target->displayName);
        }
        if ($language !== 'rust') {
            foreach ($graph->lineage($target) as $type) {
                $names = $type->attributes['member_names'] ?? null;
                if (!is_array($names) || ($type->attributes['member_names_open'] ?? false) !== false) {
                    $why[] = sprintf('%s has no closed member list (a name may come from elsewhere).', $type->displayName);
                }
            }
        }
        if ($language === 'python' && $graph->hasRewritableLineage($target)) {
            $why[] = sprintf('%s or a base may rewrite its methods (a metaclass, a class decorator or __init_subclass__).', $target->displayName);
        }
        if ($language === 'php' && $graph->member($target, '__call') !== null) {
            $why[] = sprintf('%s answers any method name through __call.', $target->displayName);
        }

        return $why;
    }
}
