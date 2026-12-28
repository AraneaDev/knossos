<?php

declare(strict_types=1);

namespace Knossos\Reconciliation;

use Knossos\Scanner\Protocol\ScanContribution;

/**
 * Turns an edge's target reference into the node it reaches, for one reconcile.
 *
 * A scanner reads one file at a time, so many of the targets it names are
 * deferred: a member of whatever a factory returns, a member a trait or parent
 * declares, a function PHP may find in the namespace or globally, every class
 * under a runtime-built namespace prefix. Each is settled here against every
 * file's declarations, return types and inheritance edges, which only the
 * reconciler holds together.
 *
 * Built once per reconcile from the node map and the contributions. The
 * reference indexes and the case-insensitive matching keys are built on the
 * first edge that needs them, so a reconcile that never asks pays nothing.
 * Type and member lookup, returned-member references and launch targets are
 * settled by the {@see TypeMemberLookup}, {@see ReturnedMemberReferences} and
 * {@see LaunchTargets} this instance holds, each keeping its own indexes.
 */
final class EdgeTargetResolver
{
    /** Built on the first prefix or directory edge. */
    private ?NodeReferenceIndex $references = null;

    /** Built on the first edge that matches nothing exactly, or the first prefix edge of such a language. */
    private ?CaseInsensitiveReferences $caseless = null;

    /** Built on the first prefix edge of a language that reads names without regard to case. */
    private ?NodeReferenceIndex $caselessReferences = null;

    /** The same lookups over the case-insensitive matching keys, built with {@see $caseless}'s first retry. */
    private ?self $caselessTargets = null;

    /** Type and member lookups past an exact match: kind aliases, inherited members, Rust trait impls. */
    private readonly TypeMemberLookup $members;

    /** Members named through what a call returns or a property holds. */
    private readonly ReturnedMemberReferences $returned;

    /** Files a launched process runs and Artisan commands a call names. */
    private readonly LaunchTargets $launches;

    /**
     * @param array<string, string> $nodeMap reference to node id
     * @param array<string, string> $returnTypes reference to the type reference it returns or holds
     * @param array<string, list<string>> $inheritanceSources type reference to the type references it inherits from
     * @param list<ScanContribution> $contributions
     */
    private function __construct(
        private readonly array $nodeMap,
        private readonly array $returnTypes,
        private readonly array $inheritanceSources,
        private readonly array $contributions,
    ) {
        $this->members = new TypeMemberLookup($nodeMap, $inheritanceSources);
        $this->returned = new ReturnedMemberReferences($nodeMap, $returnTypes, $this->members);
        $this->launches = new LaunchTargets($nodeMap, $contributions, $this->members);
    }

    /**
     * The resolver for one reconcile's node map and contributions.
     *
     * @param array<string, string> $nodeMap reference to node id
     * @param list<ScanContribution> $contributions
     */
    public static function forContributions(array $nodeMap, array $contributions): self
    {
        return new self($nodeMap, ReturnedMemberReferences::returnTypes($contributions), TypeMemberLookup::inheritanceSources($contributions), $contributions);
    }

    /**
     * Every node a target that names a set of modules or classes reaches, or
     * null when the target names one symbol and {@see resolve()} applies.
     *
     * @return ?list<string>
     */
    public function expandedTargets(string $targetReference): ?array
    {
        if (str_contains($targetReference, ':module_context:')) {
            // One edge per module the loaded directory holds, found
            // here because only the graph, not a worker's request,
            // knows every module.
            $this->references ??= new NodeReferenceIndex($this->nodeMap);

            return self::contextTargets($targetReference, $this->references);
        }
        if (!str_contains($targetReference, ':class_prefix:')) {
            return null;
        }
        // A class name built from a namespace prefix at runtime:
        // one edge per class directly in that namespace.
        // A language that reads names without regard to case
        // looks the namespace up on the matching keys.
        if (CaseInsensitiveReferences::foldsLanguage($targetReference)) {
            $this->caselessReferences ??= new NodeReferenceIndex($this->caseless()->nodeMap());

            return self::classPrefixTargets(strtolower($targetReference), $this->caselessReferences);
        }
        $this->references ??= new NodeReferenceIndex($this->nodeMap);

        return self::classPrefixTargets($targetReference, $this->references);
    }

    /**
     * The reference an edge target resolves to once its deferred form is
     * read, and the node that reference reaches, if any. A target that
     * matches nothing exactly is matched again without regard to case, for a
     * language that reads its names so; an exact match always wins. A launch
     * path `$joined` to a helper's directory binds only as one file ({@see LaunchTargets}).
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function resolve(string $targetReference, bool $returned, bool $suffix = false, bool $joined = false): array
    {
        [$reference, $targetId] = $this->target($targetReference, $returned, $suffix, $joined);
        if ($targetId === null && CaseInsensitiveReferences::applies($targetReference)) {
            $caseless = $this->caseless();
            // Only target() is used on this instance, so it needs no contributions.
            $this->caselessTargets ??= new self(
                $caseless->nodeMap(),
                $caseless->returnTypes(),
                $caseless->inheritanceSources(),
                [],
            );
            $targetId = $this->caselessTargets->target(CaseInsensitiveReferences::fold($targetReference), $returned, $suffix, $joined)[1];
        }

        return [$reference, $targetId];
    }

    /** Whether the class of a `php:method:Type::name` reference, or a supertype or trait of it, declares a property `$name`. */
    public function declaresProperty(string $methodReference): bool
    {
        [$class, $name] = array_pad(explode('::', $methodReference, 2), 2, '');

        return $this->resolve(str_replace(':method:', ':property:', $class) . '::$' . $name, false)[1] !== null;
    }

    /**
     * The spelling an external node for a reference is named by: the one the
     * case-insensitive keys chose, once any edge has needed them, else the
     * reference as written.
     */
    public function spelling(string $reference): string
    {
        return $this->caseless?->spelling($reference) ?? $reference;
    }

    /** The case-insensitive matching keys, built on first use. */
    private function caseless(): CaseInsensitiveReferences
    {
        return $this->caseless ??= new CaseInsensitiveReferences($this->nodeMap, $this->returnTypes, $this->inheritanceSources, $this->contributions);
    }

    /**
     * The reference an edge target resolves to once its deferred form is
     * read, and the node that reference reaches, if any.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function target(string $targetReference, bool $returned, bool $suffix = false, bool $joined = false): array
    {
        $reference = match (true) {
            $returned => $this->returned->returnedMemberReference($targetReference),
            str_contains($targetReference, ':namespaced_function:') => self::namespacedFunctionReference($targetReference, $this->nodeMap),
            default => $targetReference,
        };

        return [$reference, $reference === null ? null : (self::implementationTarget($reference, $this->nodeMap)
            ?? $this->nodeMap[$reference]
            ?? $this->members->traitImplMemberTarget($reference)
            ?? $this->members->aliasedTypeTarget($reference)
            ?? $this->members->inheritedMemberTarget($reference)
            ?? $this->localScopeTarget($reference)
            ?? $this->launches->artisanCommandTarget($reference)
            ?? $this->launches->launchedFileTarget($reference, $suffix, $joined))];
    }

    /**
     * The Eloquent local scope a PHP call by its short name reaches.
     *
     * `Order::open()` is forwarded by the model's magic `__callStatic` to
     * `scopeOpen`, so no declaration carries the name the call spells. The
     * scope is looked up on the type and, like any member, on what it inherits.
     */
    private function localScopeTarget(string $reference): ?string
    {
        $parts = explode(':', $reference, 3);
        if (count($parts) !== 3 || $parts[0] !== 'php' || $parts[1] !== 'method') {
            return null;
        }
        $separator = strrpos($parts[2], '::');
        if ($separator === false || $separator === 0) {
            return null;
        }
        $member = substr($parts[2], $separator + 2);
        if ($member === '' || str_starts_with($member, 'scope')) {
            return null;
        }
        $scope = 'php:method:' . substr($parts[2], 0, $separator) . '::scope' . ucfirst($member);

        return $this->nodeMap[$scope] ?? $this->members->inheritedMemberTarget($scope);
    }

    /**
     * The classes directly in the namespace a runtime-built class name starts
     * with: `new ('App\\Cards\\' . $command)`, named by the scanner as
     * `<language>:class_prefix:App\\Cards`. A class in a nested namespace is
     * not one the prefix can name unless the reference ends `\\**`, and an
     * empty prefix names nothing.
     *
     * @return list<string>
     */
    private static function classPrefixTargets(string $reference, NodeReferenceIndex $references): array
    {
        [$language, , $namespace] = array_pad(explode(':', $reference, 3), 3, '');
        // A trailing `\\**` reaches the namespaces below the prefix.
        $nested = str_ends_with($namespace, '\\**');
        $namespace = trim($nested ? substr($namespace, 0, -3) : $namespace, '\\');
        if ($namespace === '') {
            return [];
        }
        $prefix = $language . ':class:' . $namespace . '\\';
        $targets = [];
        foreach ($references->withPrefix($prefix) as $candidate => $nodeId) {
            // Direct children only, or, for `\\**`, only classes in a
            // namespace below: the expression puts a segment after the prefix.
            if (str_contains(substr($candidate, strlen($prefix)), '\\') === $nested) {
                $targets[] = $nodeId;
            }
        }

        return $targets;
    }

    /**
     * The modules a directory import loads: `require.context(dir, recursive,
     * pattern)`, named by the scanner as `<language>:module_context:<json>`.
     *
     * Each module under the directory whose `./`-relative path the pattern
     * matches, descending only when the import is recursive. A pattern PCRE
     * cannot compile loads nothing.
     *
     * @return list<string>
     */
    private static function contextTargets(string $reference, NodeReferenceIndex $references): array
    {
        [$language, , $json] = array_pad(explode(':', $reference, 3), 3, '');
        $context = json_decode($json, true);
        if (!is_array($context) || !is_string($context['directory'] ?? null) || !is_string($context['pattern'] ?? null)) {
            return [];
        }
        $flags = preg_replace('/[^imsu]/', '', (string) ($context['flags'] ?? ''));
        $pattern = '~' . str_replace('~', '\\~', $context['pattern']) . '~' . $flags;
        $prefix = $context['directory'] === '' ? '' : $context['directory'] . '/';
        $modulePrefix = $language . ':module:' . $prefix;
        $targets = [];
        foreach ($references->withPrefix($modulePrefix) as $candidate => $nodeId) {
            $inner = substr($candidate, strlen($modulePrefix));
            if ($inner === '' || (($context['recursive'] ?? true) !== true && str_contains($inner, '/'))) {
                continue;
            }
            $matched = @preg_match($pattern, './' . $inner);
            if ($matched === false) {
                return [];
            }
            if ($matched === 1) {
                $targets[] = $nodeId;
            }
        }

        return $targets;
    }

    /**
     * The implementation behind a reference into a hand-written declaration file.
     *
     * `tokens.mjs` with `tokens.d.mts` beside it is imported through the
     * declaration, so every call named `tokens.d.mts#lees` while the code that
     * runs is `tokens.mjs#lees`. When the graph holds the implementation under
     * the same name and kind, the edge goes there; otherwise null, and the
     * declaration keeps it.
     *
     * @param array<string, string> $nodeMap
     */
    private static function implementationTarget(string $reference, array $nodeMap): ?string
    {
        $implementation = preg_replace('~\.d\.(m|c)?ts(?=#|$)~', '.$1js', $reference, 1, $count);
        if ($count !== 1 || !is_string($implementation) || $implementation === $reference) {
            return null;
        }

        return $nodeMap[$implementation] ?? null;
    }

    /**
     * Resolve an unqualified PHP function call to the namespace's function, or the global one.
     *
     * PHP tries the current namespace first and falls back to the global
     * function, a choice that depends on what other files declare — so the
     * scanner defers it and this decides, being the only place every
     * declaration is known. Unlike a deferred receiver this never drops the
     * edge: the call definitely happens, and an undeclared global name is a
     * genuine external symbol.
     *
     * @param array<string, string> $nodeMap
     */
    private static function namespacedFunctionReference(string $reference, array $nodeMap): string
    {
        $parts = explode(':', $reference, 3);
        if (count($parts) !== 3 || $parts[2] === '') {
            return $reference;
        }
        [$language, , $canonical] = $parts;
        $namespaced = $language . ':function:' . $canonical;
        if (isset($nodeMap[$namespaced])) {
            return $namespaced;
        }
        $separator = strrpos($canonical, '\\');

        return $language . ':function:' . ($separator === false ? $canonical : substr($canonical, $separator + 1));
    }
}
