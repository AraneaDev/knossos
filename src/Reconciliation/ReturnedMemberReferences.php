<?php

declare(strict_types=1);

namespace Knossos\Reconciliation;

use Knossos\Scanner\Protocol\ScanContribution;

/**
 * Turns a member named through what a call returns or a property holds into a
 * plain member reference, for one reconcile.
 *
 * A scanner reads one file at a time, so it cannot see the return type of a
 * factory or the declared type of a property declared elsewhere, and names
 * the path instead: `method_of_return` for `Type::factory()->m()`,
 * `method_of_property` for `$context->options->flag()`. Each step is read
 * here against every file's declared return and property types, through the
 * type's traits and parents.
 *
 * Built by {@see EdgeTargetResolver} once per node map.
 */
final class ReturnedMemberReferences
{
    /**
     * @param array<string, string> $nodeMap reference to node id
     * @param array<string, string> $returnTypes reference to the type reference it returns or holds
     */
    public function __construct(
        private readonly array $nodeMap,
        private readonly array $returnTypes,
        private readonly TypeMemberLookup $members,
    ) {}

    /**
     * Every method's declared return type, from the `returns` edges the
     * scanners report, and every property's declared type, from the
     * `references` edge a property's declaration carries.
     *
     * @param list<ScanContribution> $contributions @return array<string, string>
     */
    public static function returnTypes(array $contributions): array
    {
        $types = [];
        foreach ($contributions as $contribution) {
            foreach ($contribution->edges as $edge) {
                if ($edge->kind === 'returns'
                    || ($edge->kind === 'references' && str_contains($edge->sourceReference, ':property:'))) {
                    // First declaration wins, matching how a duplicate node is
                    // resolved; a method has one declared return type anyway.
                    $types[$edge->sourceReference] ??= $edge->targetReference;
                }
            }
        }

        return $types;
    }

    /**
     * Turn "the member `m` of whatever `Type::factory()` returns" into a plain member reference.
     *
     * A scanner reads one file at a time, so it cannot see the return type of a
     * factory declared elsewhere and cannot name the receiver of a call on its
     * result. It names the call instead, and this resolves it here, where every
     * file's declared return types are known. Returns null when the call is not
     * one the graph knows, which is the caller's cue to drop the edge.
     */
    public function returnedMemberReference(string $reference): ?string
    {
        $parts = explode(':', $reference, 3);
        if (count($parts) === 3 && $parts[1] === 'method_of_property') {
            return $this->propertyMemberReference($parts[0], $parts[2]);
        }
        if (count($parts) !== 3 || $parts[1] !== 'method_of_return') {
            return null;
        }
        [$language, , $canonical] = $parts;
        $separator = strrpos($canonical, '::');
        if ($separator === false) {
            return null;
        }
        $callee = substr($canonical, 0, $separator);
        $member = substr($canonical, $separator + 2);
        if ($callee === '' || $member === '') {
            return null;
        }
        $returned = $this->calleeReturnType($language, $callee);
        if ($returned === null) {
            return null;
        }
        // The returns edge names a type; its members are addressed by the type's
        // canonical name, whatever kind the declaration turns out to be.
        $returnedParts = explode(':', $returned, 3);

        return count($returnedParts) === 3 && $returnedParts[2] !== ''
            ? $language . ':method:' . $returnedParts[2] . '::' . $member
            : null;
    }

    /**
     * The type reference a call to `$callee` is declared to return, or null.
     *
     * The callee is a method (`State::new().mode()`) or a free function
     * (`make().mode()`); a canonical name says which only by its kind.
     */
    private function calleeReturnType(string $language, string $callee): ?string
    {
        return $this->returnTypes[$language . ':method:' . $callee]
            ?? $this->returnTypes[$language . ':function:' . $callee]
            ?? $this->inheritedReturnType($language, $callee)
            ?? $this->modelFactoryType($language, $callee)
            ?? $this->enumCaseType($language, $callee);
    }

    /**
     * The enum `Enum::from()` and `Enum::tryFrom()` return a case of.
     *
     * PHP declares both on every backed enum itself, so no declaration in the
     * graph gives them a return type, and a call on the case they hand back
     * (`Kind::tryFrom($x)?->label()`) was dropped. Only a type the graph holds
     * as an enum counts: a class may declare a `from()` of its own.
     */
    private function enumCaseType(string $language, string $callee): ?string
    {
        $separator = strrpos($callee, '::');
        if ($language !== 'php' || $separator === false || !in_array(strtolower(substr($callee, $separator + 2)), ['from', 'tryfrom'], true)) {
            return null;
        }
        $enum = 'php:enum:' . substr($callee, 0, $separator);

        return isset($this->nodeMap[$enum]) ? $enum : null;
    }

    /**
     * The factory class an Eloquent model's `factory()` returns.
     *
     * `factory()` comes from the vendor `HasFactory` trait, so no declaration
     * in the graph gives it a return type and every state called on its result
     * is dropped. Laravel builds the factory from the model's `newFactory()`
     * when it declares one, and otherwise by convention: the model's name
     * after `Models\`, or its short name, under `Database\Factories`, with a
     * `Factory` suffix. The convention only counts when that class exists.
     */
    private function modelFactoryType(string $language, string $callee): ?string
    {
        if ($language !== 'php' || !str_ends_with($callee, '::factory')) {
            return null;
        }
        $model = substr($callee, 0, -strlen('::factory'));
        if ($model === '') {
            return null;
        }
        $declared = $this->returnTypes['php:method:' . $model . '::newFactory'] ?? $this->inheritedReturnType('php', $model . '::newFactory');
        if ($declared !== null) {
            return $declared;
        }
        $modelsAt = strpos($model, '\\Models\\');
        $relative = $modelsAt === false ? substr($model, (int) strrpos('\\' . $model, '\\')) : substr($model, $modelsAt + strlen('\\Models\\'));
        $factory = 'php:class:Database\\Factories\\' . $relative . 'Factory';

        return isset($this->nodeMap[$factory]) ? $factory : null;
    }

    /**
     * The declared return type of a factory the named type reaches through a trait or an ancestor.
     *
     * A scanner names `$this->make()` against the class the call is written in,
     * so a factory a trait or a parent provides is looked up under a name it
     * was never declared with. Without this, every call on that factory's
     * result is dropped — trait-heavy suites and framework base classes lose
     * whole call chains that way.
     */
    private function inheritedReturnType(string $language, string $callee): ?string
    {
        $separator = strrpos($callee, '::');
        if ($separator === false) {
            return null;
        }
        $type = substr($callee, 0, $separator);
        $member = substr($callee, $separator + 2);
        if ($type === '' || $member === '') {
            return null;
        }

        return $this->members->throughComposition(
            $language,
            $type,
            fn(string $declaringType): ?string => $this->returnTypes[$language . ':method:' . $declaringType . '::' . $member] ?? null,
        );
    }

    /**
     * Turn "the member `m` of what `Type`'s property `$a`, then that value's
     * property `$b`, holds" into a plain member reference.
     *
     * `$context->options->flag()` reaches its receiver through a property
     * declared in another file, often as a promoted constructor parameter, so
     * a scanner reading one file cannot name it. It names the path instead
     * (`Type::$a::$b::m`), and each step is looked up here among every file's
     * declared property types, through the type's traits and parents. A step
     * written `name()` is a call instead, read through the method's declared
     * return type the way a `method_of_return` callee is:
     * `Type::services()::$queries::m` for `$typed->services()->queries->m()`,
     * `Type::wire()::brief()::m` for `Type::wire()->brief()->m()`. Returns
     * null when a step names a property or method no declaration types, which
     * drops the edge.
     */
    private function propertyMemberReference(string $language, string $path): ?string
    {
        $declaredTypes = $this->returnTypes;
        $segments = explode('::', $path);
        $member = array_pop($segments);
        $type = array_shift($segments);
        if ($type === null || $type === '' || $member === '' || $segments === []) {
            return null;
        }
        foreach ($segments as $property) {
            if (str_ends_with($property, '()') && $property !== '()' && !str_starts_with($property, '$')) {
                $declared = $this->calleeReturnType($language, $type . '::' . substr($property, 0, -2));
                $declaredParts = $declared === null ? [] : explode(':', $declared, 3);
                if (count($declaredParts) !== 3 || $declaredParts[2] === '') {
                    return null;
                }
                $type = $declaredParts[2];
                continue;
            }
            if (!str_starts_with($property, '$') || $property === '$') {
                return null;
            }
            $declared = $declaredTypes[$language . ':property:' . $type . '::' . $property]
                ?? $this->members->throughComposition(
                    $language,
                    $type,
                    static fn(string $declaringType): ?string => $declaredTypes[$language . ':property:' . $declaringType . '::' . $property] ?? null,
                );
            $declaredParts = $declared === null ? [] : explode(':', $declared, 3);
            if (count($declaredParts) !== 3 || $declaredParts[2] === '') {
                return null;
            }
            $type = $declaredParts[2];
        }

        return $language . ':method:' . $type . '::' . $member;
    }
}
