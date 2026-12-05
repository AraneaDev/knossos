<?php

declare(strict_types=1);

namespace Knossos\Query;

/**
 * How sure the dead-code report is that a candidate it keeps is dead, and
 * why: the confidence, the sentence a reader sees and the reason code a
 * caller tallies by.
 *
 * Split out of {@see DeadCodeAnalysis}, which decides what is reported and
 * asks this class how to qualify it.
 */
final class DeadCodeConfidence
{
    /**
     * Methods a JavaScript runtime calls implicitly: `JSON.stringify` calls
     * `toJSON`, string and number conversion `toString`, `valueOf` and
     * `[Symbol.toPrimitive]`, `await` a `then`, `for ... of` and `for await`
     * the iterators, `using` the disposers, and Node's `util.inspect` an
     * `inspect` hook.
     */
    private const IMPLICIT_PROTOCOL_METHODS = [
        'toJSON', 'toString', 'valueOf', 'then', 'inspect',
        '[Symbol.iterator]', '[Symbol.asyncIterator]', '[Symbol.dispose]', '[Symbol.asyncDispose]',
        '[Symbol.toPrimitive]', '[util.inspect.custom]', '[inspect.custom]',
    ];

    /**
     * How sure the report is that a candidate is dead, and why.
     *
     * @param array{component: array<string, mixed>, row: array<string, mixed>, roles: list<array<string, mixed>>, out_degree: int, reachability: string} $candidate
     * @param array{inherited: bool, contracts?: list<string>, implemented: bool, implementations: list<string>, declaring_kind: ?string, declaring_type: ?string, external_ancestor: ?string, uncontracted_literal: bool} $context
     * The third element names the reason in a word, for a caller that
     * sorts or tallies by it: `unreferenced` or `test_only` alone,
     * `framework_role`, `dynamic_origin`, `untyped_receiver`,
     * `shape_contract`, `uncontracted_literal`, `external_ancestor`,
     * `macro_items` or `implicit_protocol`.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function confidenceAndReason(array $candidate, string $reachability, array $context, CandidateGraphFacts $facts): array
    {
        $dynamicRisk = $candidate['row']['origin'] !== 'ast' || self::hasFrameworkRole($candidate['roles']);
        $confidence = $dynamicRisk ? 'possible' : 'probable';
        // Every qualifier below builds on what was found, so a test-only
        // candidate never reads as one nothing calls.
        $found = $reachability === 'test_only'
            ? 'The only inbound static references come from test code (or example code)'
            : 'No inbound static reference was found';
        $reason = $reachability === 'test_only'
            ? $found . ', so nothing the product runs reaches this.'
            : $found . ' among the selected edge kinds.';
        // A framework's role or a non-AST origin (a regex fallback, a
        // convention) is why such a candidate starts `possible`.
        $code = match (true) {
            !$dynamicRisk => $reachability,
            self::hasFrameworkRole($candidate['roles']) => 'framework_role',
            default => 'dynamic_origin',
        };
        // A call by this name on a receiver its scanner could not type may
        // be the one that reaches it, so the absence of an edge proves less.
        // Of one only tests reach, only a call outside tests says the product may.
        if ($confidence === 'probable'
            && in_array($candidate['row']['kind'], ['method', 'function'], true)
            && $facts->mayBeCalledUntyped((string) ($candidate['row']['language'] ?? ''), (string) $candidate['row']['display_name'], $reachability === 'test_only')) {
            $confidence = 'possible';
            $reason = $found . ', but a member of this name is called on a receiver the scan could not type, or typed only as an object type no component stands for (as a cast to one writes), which may be this one.';
            $code = 'untyped_receiver';
        }
        // A class meeting an interface by shape is passed where the interface
        // is expected with no `implements` to say so, and the interface's
        // callers reach this method with no edge to it.
        if ($confidence === 'probable' && $candidate['row']['kind'] === 'method' && $context['declaring_type'] !== null) {
            $contract = $facts->shapeContractOf((string) ($candidate['row']['language'] ?? ''), $context['declaring_type'], (string) $candidate['row']['display_name']);
            if ($contract !== null) {
                $confidence = 'possible';
                $reason = sprintf('%s, but its type has every member of the interface %s, whose member of this name is called; a value of this type handed on as %s reaches this method.', $found, $contract, $contract);
                $code = 'shape_contract';
            }
        }
        if ($context['uncontracted_literal'] && $confidence === 'probable') {
            $confidence = 'possible';
            $reason = $found . ', but this method belongs to an object literal handed to other code with no type naming its methods; whatever receives the literal may call it.';
            $code = 'uncontracted_literal';
        }
        // A Rust trait's methods are items of their own, under the impl
        // (`Type::<impl Debug>::fmt`): `Debug` or `Drop` dispatches to those
        // and never to an inherent method of the type, whatever its name.
        if ($context['external_ancestor'] !== null && !self::isRustInherentMethod($candidate['row'])) {
            $confidence = 'possible';
            $reason = sprintf(
                '%s, but the declaring type extends or implements %s, whose members are not statically visible; dispatch may reach this method.',
                $found,
                $context['external_ancestor'],
            );
            $code = 'external_ancestor';
        }
        // A module invoking a macro among its items (`shape!(Options, ..)`)
        // holds what the macro expands to, which the scan never sees: an
        // `impl Shape for Options` is reached through the trait, never by a
        // path that names the module.
        if ($candidate['row']['kind'] === 'module' && self::invokesItemMacros($candidate['row'])) {
            $confidence = 'possible';
            $reason = $found . ', but this module invokes a macro among its items; what the macro expands to (a trait implementation, an item) is not visible to the scan and may be what reaches it.';
            $code = 'macro_items';
        }
        // The runtime calls these by name or symbol with no call site naming
        // them (`JSON.stringify` calls `toJSON`, `await` calls `then`, `for
        // ... of` calls `[Symbol.iterator]`), whatever the class extends.
        $name = (string) $candidate['row']['display_name'];
        if ($candidate['row']['kind'] === 'method' && in_array($name, self::IMPLICIT_PROTOCOL_METHODS, true)) {
            $confidence = 'possible';
            $reason = sprintf('%s, but the runtime calls `%s` implicitly (serialising, converting, awaiting, iterating, disposing or inspecting a value), with no call site that names it.', $found, $name);
            $code = 'implicit_protocol';
        }

        return [$confidence, $reason, $code];
    }

    /**
     * Whether a module's scanner marked it as invoking a macro among its
     * items, whose expansion the scan does not see.
     *
     * @param array<string, mixed> $row
     */
    private static function invokesItemMacros(array $row): bool
    {
        $attributes = is_string($row['attributes_json'] ?? null) ? json_decode($row['attributes_json'], true) : null;

        return is_array($attributes) && ($attributes['item_macros'] ?? false) === true;
    }

    /**
     * Whether a candidate is a method of a Rust type's own `impl` block,
     * rather than one fulfilling a trait under `<impl Trait>`.
     *
     * @param array<string, mixed> $row
     */
    private static function isRustInherentMethod(array $row): bool
    {
        return ($row['language'] ?? null) === 'rust'
            && ($row['kind'] ?? null) === 'method'
            && !str_contains((string) $row['canonical_name'], '::<impl ');
    }

    /**
     * Whether a framework convention explains the node, which usually means a framework calls it.
     *
     * @param list<array<string, mixed>> $roles
     */
    private static function hasFrameworkRole(array $roles): bool
    {
        foreach ($roles as $role) {
            if (str_starts_with($role['role'], 'laravel.') || str_starts_with($role['origin'], 'framework_')) {
                return true;
            }
        }
        return false;
    }
}
