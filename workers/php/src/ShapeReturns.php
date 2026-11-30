<?php

declare(strict_types=1);

namespace KnossosPhpScanner;

use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;

/**
 * Types the variables a destructuring assignment binds, `[$a, $b] = $this->pair()`
 * or `['k' => $v] = self::named()`, from the array shape the called method's
 * docblock returns (`@return array{X, ?Y}`, `@return array{k: X}`).
 *
 * Only the methods this file declares are read, as for the other docblock
 * returns {@see ReceiverTypeInference} reads. Every variable a destructuring
 * binds is rebound by it, so each one the shape does not type, a nested
 * one included, forgets what it held before.
 */
final class ShapeReturns
{
    /**
     * The class at each key of the shape a method returns, keyed
     * `Class::method` in lower case: a position is keyed by its index.
     *
     * @var array<string, array<string, string>>
     */
    private array $shapes = [];

    public function __construct(
        private readonly VariableTypeScope $variables,
        private readonly DocblockTypes $docblocks,
    ) {}

    /**
     * Index the classes a method's documented return shape holds.
     *
     * @param list<string> $templates the `@template` parameters the class and method declare
     */
    public function read(string $key, ?string $returned, int $scope, string $namespace, string $className, array $templates): void
    {
        $classes = [];
        foreach ($returned === null ? [] : DocblockTypes::shapeTypes($returned) as $shapeKey => $type) {
            $class = $this->docblocks->documentedClass($type, $scope, $namespace, $className, $templates);
            if ($class !== null) {
                $classes[$shapeKey] = $class;
            }
        }
        if ($classes !== []) {
            $this->shapes[$key] = $classes;
        }
    }

    /**
     * Bind the variables `$target` destructures from a call to the method
     * `$key` names (null when the value is no call to a method of this file).
     */
    public function destructure(Expr\List_|Expr\Array_ $target, ?string $key): void
    {
        foreach (self::bound($target) as $variable) {
            $this->variables->clear($variable);
            $this->variables->clearPrefix($variable);
        }
        $shape = $key === null ? [] : ($this->shapes[$key] ?? []);
        foreach ($target->items as $position => $item) {
            if ($item === null || $item->byRef || !$item->value instanceof Expr\Variable || !is_string($item->value->name)) {
                continue;
            }
            $itemKey = match (true) {
                $item->key === null => (string) $position,
                $item->key instanceof Scalar\String_ || $item->key instanceof Scalar\Int_ => (string) $item->key->value,
                default => null,
            };
            $class = $itemKey === null ? null : ($shape[$itemKey] ?? null);
            if ($class !== null) {
                // Declared, but bound by local flow like `$x = $this->make()`.
                $this->variables->set($item->value->name, $class, 'probable', $this->docblocks->isTemplate($class));
            }
        }
    }

    /**
     * The names of the variables a destructuring binds, nested ones included.
     *
     * @return list<string>
     */
    private static function bound(Expr\List_|Expr\Array_ $target): array
    {
        $names = [];
        foreach ($target->items as $item) {
            if ($item?->value instanceof Expr\Variable && is_string($item->value->name)) {
                $names[] = $item->value->name;
            } elseif ($item?->value instanceof Expr\List_ || $item?->value instanceof Expr\Array_) {
                $names = [...$names, ...self::bound($item->value)];
            }
        }

        return $names;
    }
}
