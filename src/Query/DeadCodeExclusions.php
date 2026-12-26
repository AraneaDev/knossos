<?php

declare(strict_types=1);

namespace Knossos\Query;

/**
 * The grounds that keep a provisionally unreferenced component out of the
 * dead-code report: a suppressed name, an annotation, an inherited or
 * contract member, an engine-invoked member of a used type, a package's
 * `__init__`, and the graph-local exclusions {@see ReportableComponent} knows.
 *
 * Split out of {@see DeadCodeAnalysis}, which asks it which counter a
 * candidate falls under and leaves the counting to itself.
 */
final class DeadCodeExclusions
{
    /**
     * The TypeScript/JavaScript constructor. PHP and Python both spell their
     * engine-dispatched members with a leading `__` instead, which
     * `isEngineInvokedMemberOfReferencedType` matches by prefix.
     */
    private const CONSTRUCTOR_MEMBER_NAME = 'constructor';

    /**
     * The `false_positive` or `intentional` annotation of the nearest
     * component that encloses `$canonical`, by its canonical name: a module
     * annotated as loaded by a path the graph cannot see
     * (`examples._client_input`) speaks for every member it holds
     * (`examples._client_input.open_client`). A `confirmed_dead` annotation
     * judges the one component it is on. The annotation carries the name it
     * was made on as `covered_by`.
     *
     * @param array<string, array{kind: string, value: ?string}> $annotations
     * @return ?array{kind: string, value: ?string, covered_by: string}
     */
    public static function enclosingAnnotation(string $canonical, array $annotations): ?array
    {
        if ($annotations === []) {
            return null;
        }
        $end = strlen($canonical);
        while ($end > 0) {
            $cut = null;
            foreach (['::', '.', '#', '\\', '/'] as $separator) {
                $at = strrpos(substr($canonical, 0, $end), $separator);
                if ($at !== false && $at > 0 && ($cut === null || $at > $cut)) {
                    $cut = $at;
                }
            }
            if ($cut === null) {
                return null;
            }
            $enclosing = substr($canonical, 0, $cut);
            $annotation = $annotations[$enclosing] ?? null;
            if ($annotation !== null && in_array($annotation['kind'], ['false_positive', 'intentional'], true)) {
                return $annotation + ['covered_by' => $enclosing];
            }
            $end = $cut;
        }

        return null;
    }

    /**
     * The exclusion counter a candidate falls under, or null when it stays
     * reportable on these grounds.
     *
     * The grounds the node itself shows come from
     * {@see ReportableComponent::graphLocalExclusion()}, which the quality
     * gate's count asks too, interleaved here with the ones that need the
     * database in the order the counters have always been charged. A
     * convention-discovered component never gets here: {@see DeadCodeAnalysis::isCandidate()}
     * turns it away first and it is counted there.
     *
     * @param array<string, mixed> $row
     * @param list<string> $roles
     * @param array<string, mixed>|null $annotation
     * @param array{inherited: bool, contracts?: list<string>, implemented: bool, implementations: list<string>, declaring_kind: ?string, declaring_type: ?string, external_ancestor: ?string, uncontracted_literal: bool} $context
     * @param list<string> $suppressions
     */
    public static function exclusionOf(array $row, array $roles, ?array $annotation, array $context, CandidateGraphFacts $facts, array $suppressions): ?string
    {
        if (self::isSuppressed((string) $row['canonical_name'], $suppressions)) {
            return 'suppressed';
        }
        if ($annotation !== null && $annotation['kind'] === 'false_positive') {
            return 'annotated_false_positives';
        }
        // True and meant (a parked route, a test-only helper): left out so
        // it does not bury the real findings, but counted apart.
        if ($annotation !== null && $annotation['kind'] === 'intentional') {
            return 'annotated_intentional';
        }
        // The scanner saw the supertype member this one fulfils, which may
        // live outside the graph, where the walk above cannot look.
        $local = ReportableComponent::graphLocalExclusion($row, $roles);
        // A method fulfilling a contract is reached through it, so it is out
        // of the report while the contract is reached. One whose every
        // contract is the project's own and reached by nothing (an interface
        // member nobody calls through) is reached by nothing either, and is
        // judged on its own callers, a test's included.
        if ($context['inherited'] || $local === 'inherited') {
            $contracts = $context['contracts'] ?? [];
            if ($contracts === [] || $context['external_ancestor'] !== null || self::anyReached($contracts, $facts)) {
                return 'inherited';
            }
        }
        // A contract an implementation carries. Gated on the declaring type
        // being referenced for the same reason constructors are: when
        // nothing uses the type, the type is the unit worth deleting and
        // both it and its members stay reportable. Unless the member is only
        // a declaration (an interface's, or an abstract one) and an
        // implementation of it is called: callers typed as the class reach
        // what the contract declares, and deleting it breaks the class. A
        // concrete method a called override replaces is still dead code.
        if ($context['implemented'] && $context['declaring_type'] !== null) {
            $declaringType = $context['declaring_type'];
            if ($facts->inDegree($declaringType) - $facts->inheritanceInDegree($declaringType) > 0) {
                return 'contracts';
            }
            foreach (self::isBodiless($row, $context) ? $context['implementations'] : [] as $implementation) {
                if ($facts->inDegree($implementation) - $facts->inheritanceInDegree($implementation) > 0) {
                    return 'contracts';
                }
            }
        }
        // Marked by its scanner as called by a runtime or a foreign host
        // (`Drop::drop`, a `#[no_mangle]` export): no source names it,
        // however live it is. Counted with the engine-invoked members.
        if ($local === 'constructors' || self::isEngineInvokedMemberOfReferencedType($row, $facts)) {
            return 'constructors';
        }
        // A script's body is run by something outside the graph, so nothing
        // in the codebase references it and "unreferenced" carries no
        // information about whether it is wanted. An ordinary module that
        // nothing imports stays reportable — an orphaned one is precisely
        // what this analysis exists to surface.
        // A file in a folder of scripts is run by its path, which no scanner marks.
        if ($local === 'entry_scripts' || self::isPackageInitWithModules($row, $facts) || ($row['kind'] === 'module' && RunByHand::has((string) ($row['relative_path'] ?? '')))) {
            return 'entry_scripts';
        }
        // A `.d.ts` declares what some other file implements. Its symbols
        // have an in-degree of zero by construction — call sites resolve to
        // the implementation — so reporting them is noise, and acting on
        // the report would break the build.
        if ($local === 'type_declarations') {
            return 'type_declarations';
        }
        // Compiled only for the tests through a test-support feature: what
        // calls it, if anything does, is a test.
        if ($local === 'test_support') {
            return 'test_support';
        }

        return null;
    }

    /**
     * Whether any of `$members` has an inbound edge other than inheritance.
     *
     * @param list<string> $members
     */
    private static function anyReached(array $members, CandidateGraphFacts $facts): bool
    {
        $facts->degrees($members);
        foreach ($members as $member) {
            if ($facts->inDegree($member) - $facts->inheritanceInDegree($member) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a method is a declaration with no body of its own: a member of
     * an interface, or one its scanner marked abstract.
     *
     * @param array<string, mixed> $row
     * @param array{inherited: bool, contracts?: list<string>, implemented: bool, implementations: list<string>, declaring_kind: ?string, declaring_type: ?string, external_ancestor: ?string, uncontracted_literal: bool} $context
     */
    private static function isBodiless(array $row, array $context): bool
    {
        if (($context['declaring_kind'] ?? null) === 'interface') {
            return true;
        }
        $attributes = is_string($row['attributes_json'] ?? null) ? json_decode($row['attributes_json'], true) : null;

        return is_array($attributes) && ($attributes['abstract'] ?? false) === true;
    }

    /**
     * True when the candidate is a member the language runtime invokes, rather
     * than one a call site names, whose declaring type IS referenced somewhere.
     *
     * `new Foo(...)` is recorded as a `constructs` edge to the class `Foo`, not
     * to `Foo::__construct`, so a constructor's in-degree is 0 for every class
     * in the graph — including heavily used ones. Reporting those as
     * unreferenced code drowned the real signal: on a scan of a 109-file
     * TypeScript project, five of the thirteen surviving candidates were
     * constructors of classes the same graph showed being instantiated.
     *
     * Constructors are only the most common case. `__destruct` runs when the
     * last reference drops, `__toString` on a string cast, `__invoke` on a
     * call, and Python's protocol methods (`__repr__`, `__enter__`, `__eq__`)
     * likewise — none is ever written at a call site, so every one of them is
     * structurally unreferenced. Both languages reserve the `__` prefix for
     * exactly this dispatch, which is why the prefix is the test.
     *
     * The declaring type having ANY inbound reference is enough. Such a member
     * on a type that is itself unreferenced stays a candidate — that type (and
     * with it the member) really may be dead, and it is reported through the
     * type, which is the more useful unit to delete.
     *
     * @param array<string, mixed> $node
     */
    private static function isEngineInvokedMemberOfReferencedType(array $node, CandidateGraphFacts $facts): bool
    {
        if ($node['kind'] !== 'method') {
            return false;
        }
        $displayName = (string) $node['display_name'];
        if ($displayName !== self::CONSTRUCTOR_MEMBER_NAME && !str_starts_with($displayName, '__')) {
            return false;
        }
        $owner = self::owningTypeName((string) $node['canonical_name']);
        $ownerId = $owner === null ? null : $facts->idOf($owner);

        return $ownerId !== null && $facts->inDegree($ownerId) > 0;
    }

    /**
     * A Python package's `__init__` module whose package holds other modules.
     *
     * The import system runs it whenever any module in the package is
     * imported, and nothing names it; if none of those modules is used either,
     * they carry the report.
     *
     * @param array<string, mixed> $node
     */
    private static function isPackageInitWithModules(array $node, CandidateGraphFacts $facts): bool
    {
        if ($node['kind'] !== 'module' || !is_string($node['attributes_json'] ?? null)) {
            return false;
        }
        $attributes = json_decode($node['attributes_json'], true);
        if (!is_array($attributes) || ($attributes['package_init'] ?? false) !== true) {
            return false;
        }
        return $facts->hasCanonicalPrefix($node['canonical_name'] . '.');
    }

    /**
     * The canonical name of the type a member belongs to, or null when the name
     * is not a member name at all.
     *
     * The LAST `::` separates them: a canonical name may carry one earlier (a
     * closure declared inside a method, for instance), and splitting on the
     * first would name a type that does not exist.
     */
    private static function owningTypeName(string $canonicalName): ?string
    {
        $separator = strrpos($canonicalName, '::');

        return $separator === false || $separator === 0 ? null : substr($canonicalName, 0, $separator);
    }

    /**
     * Whether the project's `dead_code_suppressions` leave this component out of dead-code reporting.
     *
     * @param list<string> $suppressions
     */
    private static function isSuppressed(string $canonicalName, array $suppressions): bool
    {
        foreach ($suppressions as $pattern) {
            if (str_ends_with($pattern, '*')) {
                if (str_starts_with($canonicalName, substr($pattern, 0, -1))) {
                    return true;
                }
            } elseif ($pattern === $canonicalName) {
                return true;
            }
        }
        return false;
    }
}
