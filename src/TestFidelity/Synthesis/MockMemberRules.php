<?php

declare(strict_types=1);

namespace Knossos\TestFidelity\Synthesis;

use Knossos\Scanner\Protocol\NodeFact;
use Knossos\TestFidelity\TestFidelityGraph;

/**
 * Whether one child of a mocked type's lineage is a member its mock answers
 * (see MockMembers): kept as a MockMember, left out without a word (a
 * constructor, a static or non-public member), or left out with the reason
 * it cannot be rendered faithfully.
 */
final class MockMemberRules
{
    /**
     * One child as a member: null when a mock has no use for it (a
     * constructor, a static or non-public member), the reason when it is
     * left out because it cannot be rendered faithfully.
     *
     * @param array<string, array{type: ?string, required: bool, line: int, visibility?: string}> $fields the target interface's fields, for its properties
     */
    public static function member(TestFidelityGraph $graph, NodeFact $target, NodeFact $declarer, NodeFact $node, string $language, array $fields): MockMember|string|null
    {
        $name = $node->displayName;
        $attributes = $node->attributes;
        if ($node->kind === 'property') {
            return self::property($target, $declarer, $node, $language, $fields);
        }
        if (self::isConstructorOrStatic($name, $attributes, $language) || !self::isVisible($attributes, $language)) {
            return null;
        }
        $signature = $attributes['signature'] ?? null;
        if (!is_array($signature) || !is_array($signature['params'] ?? null)) {
            return 'no signature recorded';
        }
        $refusal = self::recordedRefusal($attributes, $signature);
        if ($refusal !== null) {
            return $refusal;
        }
        $implTrait = $language === 'rust' && is_string($attributes['impl_trait'] ?? null) ? $attributes['impl_trait'] : null;
        if (self::isUnnamedTraitImpl($node, $language, $implTrait)) {
            return "a trait impl's method, whose trait the scan does not record: mock that trait instead";
        }
        $associated = $language === 'rust' && !isset($signature['receiver']);
        // An inherent associated function (`new`) is the mock's own; a trait impl's is its impl's.
        if ($associated && $declarer->kind !== 'interface' && $implTrait === null) {
            return null;
        }

        return self::typeParameterRefusal($target, $declarer, $name, $signature, $language)
            ?? new MockMember($name, 'method', $node, $declarer, $signature, associated: $associated, note: self::note($name, $attributes['visibility'] ?? null, $language), implTrait: $implTrait);
    }

    /**
     * A property child as a member: only a TypeScript interface's own
     * instance properties are, typed from its field entry; null otherwise.
     *
     * @param array<string, array{type: ?string, required: bool, line: int, visibility?: string}> $fields the target interface's fields
     */
    private static function property(NodeFact $target, NodeFact $declarer, NodeFact $node, string $language, array $fields): ?MockMember
    {
        if ($language !== 'typescript' || $target->kind !== 'interface' || ($node->attributes['static'] ?? false) === true) {
            return null;
        }
        $field = $fields[$node->displayName] ?? null;

        return new MockMember($node->displayName, 'property', $node, $declarer, type: $field['type'] ?? null, optional: $field !== null && !$field['required']);
    }

    /**
     * Why a method's recorded signature cannot stand for it: it is
     * overloaded, cut or decorated; null when the signature is whole.
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $signature
     */
    private static function recordedRefusal(array $attributes, array $signature): ?string
    {
        if (($attributes['overloaded'] ?? false) === true) {
            return 'overloaded: one recorded signature cannot stand for every overload';
        }
        if (($signature['truncated'] ?? false) === true) {
            return 'its signature was cut (more than 12 parameters, or a type over 80 characters)';
        }
        if (($attributes['decorated'] ?? false) === true) {
            return 'decorated: a decorator or a rebinding may change its signature';
        }

        return null;
    }

    /** Whether a Rust method belongs to a trait impl whose trait the scan does not record: it overrides, or sits in an `<impl …>` block, with no `impl_trait`. */
    private static function isUnnamedTraitImpl(NodeFact $node, string $language, ?string $implTrait): bool
    {
        return $language === 'rust' && $implTrait === null && (($node->attributes['overrides'] ?? false) === true || str_contains($node->canonicalName, '::<impl '));
    }

    /**
     * Why a method's type parameters keep it out: a TypeScript generic
     * method, or an inherited signature naming a parameter of its declarer
     * whose argument is not recorded; null when neither applies.
     *
     * @param array<string, mixed> $signature
     */
    private static function typeParameterRefusal(NodeFact $target, NodeFact $declarer, string $name, array $signature, string $language): ?string
    {
        if ($language === 'typescript' && is_array($signature['type_params'] ?? null) && $signature['type_params'] !== []) {
            return sprintf("generic: a vitest or jest mock's type cannot keep its own type parameters, so no stub fits it; write it as vi.fn() as unknown as %s['%s']", $target->displayName, $name);
        }
        if ($declarer->localId !== $target->localId && ($inherited = self::inheritedParameter($declarer, $signature)) !== null) {
            return sprintf('uses %s, a type parameter of %s, whose argument for %s the scan does not record', $inherited, $declarer->displayName, $target->displayName);
        }

        return null;
    }

    /** What a reader should know of a kept method that is not plainly public: a Python `_x`, a restricted Rust one; null otherwise. */
    private static function note(string $name, mixed $visibility, string $language): ?string
    {
        return match (true) {
            $language === 'python' && $visibility === 'protected' => sprintf('%s is protected (a leading underscore): it is kept, as create_autospec allows it, though a test should rarely need it.', $name),
            $language === 'rust' && is_string($visibility) => sprintf('%s is %s: it is kept, as the crate\'s own tests call it; a mock outside the crate cannot.', $name, $visibility),
            default => null,
        };
    }

    /**
     * Whether a member is a constructor, a static or class member or a magic method, none of which an
     * instance double stubs.
     *
     * @param array<string, mixed> $attributes
     */
    private static function isConstructorOrStatic(string $name, array $attributes, string $language): bool
    {
        $decorators = is_array($attributes['decorators'] ?? null) ? $attributes['decorators'] : [];

        return match ($language) {
            'typescript' => $name === 'constructor' || ($attributes['static'] ?? false) === true,
            // A magic method (`__call`, `__get`, `__toString`) is no stub of a member; `__call` makes the list open.
            'php' => str_starts_with($name, '__') || ($attributes['static'] ?? false) === true,
            'python' => preg_match('/^__\w+__$/', $name) === 1 || array_intersect($decorators, ['staticmethod', 'classmethod']) !== [],
            default => false,
        };
    }

    /**
     * Whether a member is part of what callers see: absent visibility is
     * public from every worker; PHP sends `public` too; a Python `_x`
     * (protected) and a Rust restricted one (`pub(crate)`) are kept.
     *
     * @param array<string, mixed> $attributes
     */
    private static function isVisible(array $attributes, string $language): bool
    {
        $visibility = $attributes['visibility'] ?? null;

        return $visibility === null || $visibility === 'public' || ($language === 'python' && $visibility === 'protected')
            || ($language === 'rust' && is_string($visibility) && str_starts_with($visibility, 'pub('));
    }

    /**
     * The first type parameter of `$declarer` an inherited signature names,
     * whose argument for the target is not recorded; null when it names none.
     *
     * @param array<string, mixed> $signature
     */
    private static function inheritedParameter(NodeFact $declarer, array $signature): ?string
    {
        $own = array_map(TypeText::parameterName(...), is_array($signature['type_params'] ?? null) ? array_filter($signature['type_params'], is_string(...)) : []);
        $names = array_values(array_diff(array_map(TypeText::parameterName(...), MockMembers::typeParamsOf($declarer)), $own));
        $texts = [is_string($signature['returns'] ?? null) ? $signature['returns'] : ''];
        foreach ($signature['params'] as $param) {
            $texts[] = is_array($param) && is_string($param['type'] ?? null) ? $param['type'] : '';
        }
        foreach ($names as $name) {
            foreach ($texts as $text) {
                if (TypeText::mentions($text, [$name])) {
                    return $name;
                }
            }
        }

        return null;
    }
}
