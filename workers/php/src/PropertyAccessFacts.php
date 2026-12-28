<?php

declare(strict_types=1);

namespace KnossosPhpScanner;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;

/**
 * The properties {@see FactCollector} sees the code read and write: `$x->prop`, `$x?->prop`
 * and `Foo::$prop`, each a speculative reference saying how the site accesses it.
 */
final class PropertyAccessFacts
{
    /**
     * How the code accesses the property fetches it assigns to, keyed by node id: `write` for a
     * plain or destructuring assignment or an `unset`, `read_write` for a compound assignment,
     * `++` or `--`, or any write to an element of the array the property holds.
     * A fetch not listed is a read.
     *
     * @var array<int, 'write'|'read_write'>
     */
    private array $propertyWrites = [];

    public function __construct(
        private readonly CollectedFacts $facts,
        private readonly DeclarationScope $scope,
        private readonly VariableTypeScope $variables,
        private readonly LaravelEloquentFactCollector $eloquent,
    ) {}

    /** Remember the properties an assignment, `++`, `--` or `unset` writes, before the traversal reaches them. */
    public function markWrites(Node $node): void
    {
        if ($node instanceof Expr\Assign || $node instanceof Expr\AssignRef) {
            $this->markPropertyWrite($node->var, 'write');
        } elseif ($node instanceof Expr\AssignOp
            || $node instanceof Expr\PreInc || $node instanceof Expr\PreDec || $node instanceof Expr\PostInc || $node instanceof Expr\PostDec) {
            $this->markPropertyWrite($node->var, 'read_write');
        }
        if ($node instanceof Node\Stmt\Unset_) {
            foreach ($node->vars as $var) {
                $this->markPropertyWrite($var, 'write');
            }
        }
    }

    /** Reference the property a static or instance property fetch names. */
    public function enter(Node $node): void
    {
        if ($node instanceof Expr\StaticPropertyFetch) {
            $this->staticPropertyReference($node);
        } elseif ($node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch) {
            $this->propertyRead($node);
        }
    }

    /**
     * A property read or write on a typed receiver. It references the
     * property, and it may be an Eloquent relation: `$line->product` runs
     * `Line::product()` through the model's magic accessor. Both edges are
     * speculative, so the reconciler keeps only the one whose target the class
     * (or a supertype or trait of it) declares. Where it declares both, PHP
     * reads the property: `accessor` says to drop the method then.
     */
    private function propertyRead(Expr\PropertyFetch|Expr\NullsafePropertyFetch $node): void
    {
        if (!$node->name instanceof Identifier) {
            return;
        }
        $class = $this->eloquent->factoryModel($node->var);
        if ($node->var instanceof Expr\Variable && is_string($node->var->name)) {
            $class = $node->var->name === 'this'
                ? $this->scope->currentClass()['name'] ?? null
                : $this->variables->type($node->var->name);
        }
        if ($class !== null) {
            $this->facts->addEdge('references', $this->scope->currentSource(), CollectedFacts::reference('method', $class . '::' . $node->name->toString()), $node, 'probable', ['speculative' => true, 'accessor' => true]);
            $this->propertyReference($class, $node->name->toString(), $node);

            return;
        }
        // Nothing types the receiver, and a relation read this way runs a
        // method of the name, so it counts like an untyped call does.
        $this->facts->untypedCall($this->scope->currentSource(), $node->name->toString());
    }

    /**
     * Remember the property an assignment writes. Going through a `[...]` it appends or indexes
     * edits the array the property already holds, so that is a `read_write`. Every target of a `[$a->x, $b] = ...` or `list(...)` destructuring.
     *
     * @param 'write'|'read_write' $access
     */
    private function markPropertyWrite(Expr $target, string $access): void
    {
        if ($target instanceof Expr\List_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    $this->markPropertyWrite($item->value, $access);
                }
            }

            return;
        }
        while ($target instanceof Expr\ArrayDimFetch) {
            $target = $target->var;
            $access = 'read_write';
        }
        if ($target instanceof Expr\PropertyFetch || $target instanceof Expr\NullsafePropertyFetch || $target instanceof Expr\StaticPropertyFetch) {
            $this->propertyWrites[spl_object_id($target)] = $access;
        }
    }

    /** `Foo::$count` and `self::$count` reference the static property they name. */
    private function staticPropertyReference(Expr\StaticPropertyFetch $node): void
    {
        if (!$node->class instanceof Name || !$node->name instanceof Node\VarLikeIdentifier) {
            return;
        }
        $this->propertyReference($this->scope->resolvedClassName($node->class), $node->name->toString(), $node);
    }

    /**
     * A speculative `references` edge to `$class::$name`, in the form property nodes are declared
     * under. `access` says whether the site reads, writes, or (`+=`, `++`) reads and writes it; the
     * core keeps one edge of each.
     */
    private function propertyReference(string $class, string $name, Expr $evidence): void
    {
        $access = $this->propertyWrites[spl_object_id($evidence)] ?? 'read';
        $this->facts->addEdge('references', $this->scope->currentSource(), CollectedFacts::reference('property', $class . '::$' . $name), $evidence, 'probable', ['speculative' => true, 'access' => $access]);
    }
}
