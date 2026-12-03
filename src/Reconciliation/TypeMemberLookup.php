<?php

declare(strict_types=1);

namespace Knossos\Reconciliation;

use Knossos\Scanner\Protocol\ScanContribution;

/**
 * Finds the declaration a type or member reference names when the reference
 * does not match it exactly, for one reconcile.
 *
 * A type named under another kind than it was declared with, a member a trait,
 * parent or interface declares rather than the type named, and a Rust trait
 * impl method named as an inherent one all miss an exact lookup. Each is found
 * here against the node map and every file's inheritance edges.
 *
 * Built by {@see EdgeTargetResolver} once per node map; the Rust trait impl
 * aliases are built on the first Rust method that needs them and kept on this
 * instance.
 */
final class TypeMemberLookup
{
    /**
     * Kinds a scanner may name interchangeably when a type appears in a type
     * position (a parameter, a property, a return, a static access target).
     *
     * A scanner reads one file at a time: seeing `Payable $x`, it cannot know
     * whether `Payable` is declared as a class, an interface, a trait, or an
     * enum elsewhere, so the PHP worker emits every such reference as `class`.
     * Resolution is by exact reference string, so without this list the lookup
     * misses the real declaration and a phantom `external_class` twin is
     * fabricated beside it — leaving every interface and enum in a PHP graph
     * with an in-degree of zero however heavily it is used.
     *
     * Order is fixed so a resolution never depends on scan order.
     */
    private const TYPE_KINDS = ['class', 'interface', 'trait', 'enum'];

    /**
     * Kinds that name a member of a type, written `<type>::<member>`, and so
     * may be satisfied by a trait the type uses or a type it inherits from
     * rather than by the type itself.
     */
    private const MEMBER_KINDS = ['method', 'property'];

    /**
     * Edge kinds that put another type's members in scope on the source type,
     * in PHP's own resolution order: a trait method shadows an inherited one.
     */
    private const INHERITANCE_KINDS = ['uses_trait', 'extends', 'implements'];

    /**
     * Guard against a cyclic inheritance graph. PHP cannot express one, but a
     * partial or malformed contribution can, and resolution must terminate.
     */
    private const MAX_INHERITANCE_DEPTH = 20;

    /** @var ?array<string, ?string> `rust:method:Type::m` => the one trait impl method `Type::<impl Trait>::m`, null when several; built on first use */
    private ?array $traitImplMembers = null;

    /**
     * @param array<string, string> $nodeMap reference to node id
     * @param array<string, list<string>> $inheritanceSources type reference to the type references it inherits from
     */
    public function __construct(
        private readonly array $nodeMap,
        private readonly array $inheritanceSources,
    ) {}

    /** Whether an edge of this kind makes its target's members the source's to inherit. */
    public static function isInheritanceKind(string $kind): bool
    {
        return in_array($kind, self::INHERITANCE_KINDS, true);
    }

    /**
     * Index the `uses_trait`, `extends`, and `implements` edges of this scan as
     * type reference => the type references whose members it inherits, so a
     * member lookup can walk the composition.
     *
     * Each kind is collected separately and merged in INHERITANCE_KINDS order,
     * so the breadth-first search visits a type's traits before its parents —
     * PHP's own precedence — however the scanner happened to order its edges.
     *
     * @param list<ScanContribution> $contributions
     * @return array<string, list<string>>
     */
    public static function inheritanceSources(array $contributions): array
    {
        $byKind = array_fill_keys(self::INHERITANCE_KINDS, []);
        foreach ($contributions as $contribution) {
            foreach ($contribution->edges as $edge) {
                if (isset($byKind[$edge->kind])) {
                    $byKind[$edge->kind][$edge->sourceReference][] = $edge->targetReference;
                }
            }
        }

        $sources = [];
        foreach (self::INHERITANCE_KINDS as $kind) {
            foreach ($byKind[$kind] as $source => $targets) {
                $sources[$source] = [...($sources[$source] ?? []), ...$targets];
            }
        }

        return $sources;
    }

    /**
     * The trait impl method a Rust `Type::m` reference names when the type has
     * no inherent `m`.
     *
     * The Rust worker declares a trait impl's method under its impl,
     * `Session::<impl Driver>::receive`, so it stays apart from an inherent
     * `Session::receive` and from another trait's method of the same name.
     * A call names it as Rust code does, `Session::receive(..)` or
     * `session.receive()`, which an inherent method answers first (the exact
     * match above). Otherwise the one trait impl declaring `m` for the type
     * does; when several do, the call names none of them for certain, and the
     * search goes on to the trait itself.
     */
    public function traitImplMemberTarget(string $reference): ?string
    {
        if (!str_starts_with($reference, 'rust:method:')) {
            return null;
        }
        if ($this->traitImplMembers === null) {
            $this->traitImplMembers = [];
            foreach ($this->nodeMap as $known => $id) {
                $alias = self::traitImplAlias($known);
                if ($alias !== null) {
                    $this->traitImplMembers[$alias] = array_key_exists($alias, $this->traitImplMembers) ? null : $id;
                }
            }
        }

        return $this->traitImplMembers[$reference] ?? null;
    }

    /**
     * `rust:method:Type::m` for a trait impl method's reference
     * `rust:method:Type::<impl Trait>::m`, or null for any other reference. A
     * block with no project type to attach to (`<impl Trait for Type>`) is a
     * node of its own, whose members are named through it.
     */
    private static function traitImplAlias(string $reference): ?string
    {
        if (!str_starts_with($reference, 'rust:method:') || !str_contains($reference, '::<impl ')) {
            return null;
        }
        $separator = strrpos($reference, '::');
        if ($separator === false) {
            return null;
        }
        $owner = substr($reference, 0, $separator);
        $impl = strrpos($owner, '::<impl ');
        if ($impl === false || !str_ends_with($owner, '>') || str_contains(substr($owner, $impl), ' for ')) {
            return null;
        }

        return substr($owner, 0, $impl) . substr($reference, $separator);
    }

    /**
     * Resolve a type reference whose kind segment disagrees with the kind the
     * declaration was emitted under, by retrying the lookup against the other
     * {@see self::TYPE_KINDS}. The language segment is never varied: a PHP
     * `Error` and a TypeScript `Error` are different symbols.
     *
     * Returns null when the reference is not in a type position, or names
     * nothing declared in this graph — both of which stay external.
     */
    public function aliasedTypeTarget(string $reference): ?string
    {
        $parts = explode(':', $reference, 3);
        if (count($parts) !== 3) {
            return null;
        }
        [$language, $kind, $canonical] = $parts;
        if (!in_array($kind, self::TYPE_KINDS, true)) {
            return null;
        }

        foreach (self::TYPE_KINDS as $alias) {
            if ($alias === $kind) {
                continue;
            }
            $candidate = $this->nodeMap[$language . ':' . $alias . ':' . $canonical] ?? null;
            if ($candidate !== null) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Resolve a member reference the named type does not itself declare to the
     * trait, parent class, or interface that does.
     *
     * A scanner reads one file at a time: seeing `$this->log()` inside
     * `App\Invoice` it can only emit `php:method:App\Invoice::log`, even when
     * `log` is declared by a trait `App\Invoice` uses or by the class it
     * extends. Resolution is by exact reference string, so without this the
     * lookup misses the declaration and a phantom `external_method` twin is
     * fabricated beside it — leaving every trait method, every inherited
     * helper, and every interface method with an in-degree of zero however
     * heavily it is called.
     *
     * The search follows nested `use` statements and the full inheritance
     * chain, since both compose, and is depth-bounded so a cyclic contribution
     * cannot hang the reconcile. Returns null when the reference is not a
     * member, names no known type, or names a member nothing in scope declares
     * — all of which stay external.
     */
    public function inheritedMemberTarget(string $reference): ?string
    {
        if ($this->inheritanceSources === []) {
            return null;
        }
        $parts = explode(':', $reference, 3);
        if (count($parts) !== 3) {
            return null;
        }
        [$language, $kind, $canonical] = $parts;
        if (!in_array($kind, self::MEMBER_KINDS, true)) {
            return null;
        }
        $separator = strrpos($canonical, '::');
        if ($separator === false) {
            return null;
        }
        $type = substr($canonical, 0, $separator);
        $member = substr($canonical, $separator + 2);
        if ($type === '' || $member === '') {
            return null;
        }

        return $this->throughComposition(
            $language,
            $type,
            fn(string $declaringType): ?string => $this->nodeMap[$language . ':' . $kind . ':' . $declaringType . '::' . $member] ?? null,
        );
    }

    /**
     * Walk a type's traits, parents, and interfaces, returning the first
     * declaring type for which `$probe` yields a result.
     *
     * Breadth-first from the type's own composition outwards, so the nearest
     * declaration wins, and depth-bounded so a cyclic contribution cannot hang
     * the reconcile. `$probe` receives each candidate declaring type's
     * canonical name and returns null when it declares nothing of interest.
     *
     * @param callable(string): ?string $probe
     */
    public function throughComposition(string $language, string $type, callable $probe): ?string
    {
        // A reference carries the member's kind, not the declaring type's, so
        // every type kind that could contribute members is tried.
        $frontier = [];
        foreach (self::TYPE_KINDS as $typeKind) {
            foreach ($this->inheritanceSources[$language . ':' . $typeKind . ':' . $type] ?? [] as $source) {
                $frontier[] = $source;
            }
        }
        $seen = [];
        for ($depth = 0; $depth < self::MAX_INHERITANCE_DEPTH && $frontier !== []; $depth++) {
            $next = [];
            foreach ($frontier as $sourceReference) {
                if (isset($seen[$sourceReference])) {
                    continue;
                }
                $seen[$sourceReference] = true;
                $sourceParts = explode(':', $sourceReference, 3);
                if (count($sourceParts) !== 3 || $sourceParts[0] !== $language) {
                    continue;
                }
                $candidate = $probe($sourceParts[2]);
                if ($candidate !== null) {
                    return $candidate;
                }
                foreach ($this->inheritanceSources[$sourceReference] ?? [] as $nested) {
                    $next[] = $nested;
                }
            }
            $frontier = $next;
        }

        return null;
    }
}
