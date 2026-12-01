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
 * A loop that destructures each element, `foreach ($pairs as [$k, $v])`, is
 * typed the same way from the shape of the list's element: a method's
 * `@return list<array{X, Y}>`, or what a docblock says a variable's list holds.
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

    /**
     * The class at each key of the shape each element of the list a method
     * returns holds, keyed as {@see self::$shapes} is.
     *
     * @var array<string, array<string, string>>
     */
    private array $elementShapes = [];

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
        if ($returned === null) {
            return;
        }
        $classes = $this->docblocks->documentedShape(DocblockTypes::shapeTypes($returned), $scope, $namespace, $className, $templates);
        if ($classes !== []) {
            $this->shapes[$key] = $classes;
        }
        $elements = $this->docblocks->documentedShape(DocblockTypes::elementShapeTypes($returned), $scope, $namespace, $className, $templates);
        if ($elements !== []) {
            $this->elementShapes[$key] = $elements;
        }
    }

    /**
     * Bind the variables `$target` destructures from a call to the method
     * `$key` names (null when the value is no call to a method of this file).
     */
    public function destructure(Expr\List_|Expr\Array_ $target, ?string $key): void
    {
        $this->bind($target, $key === null ? [] : ($this->shapes[$key] ?? []));
    }

    /**
     * Bind the variables `$target` destructures from each element of the list
     * a loop iterates: a variable whose list a docblock shapes, or a call to
     * the method `$key` names (null when it is no call to a method of this file).
     */
    public function iterate(Expr\List_|Expr\Array_ $target, Expr $iterated, ?string $key): void
    {
        $this->bind($target, match (true) {
            $iterated instanceof Expr\Variable && is_string($iterated->name) => $this->variables->elementShape($iterated->name),
            $key !== null => $this->elementShapes[$key] ?? [],
            default => [],
        });
    }

    /**
     * Rebind every variable `$target` destructures, typing each one at a
     * position or key `$shape` names.
     *
     * @param array<string, string> $shape
     */
    private function bind(Expr\List_|Expr\Array_ $target, array $shape): void
    {
        foreach (self::bound($target) as $variable) {
            $this->variables->clear($variable);
            $this->variables->clearPrefix($variable);
        }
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
