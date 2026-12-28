<?php

declare(strict_types=1);

namespace KnossosPhpScanner;

use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Infers what a local variable holds from the code that binds it, so a later
 * `$x->m()` can name the class it calls into.
 *
 * Reads assignments, `??=` and loop headers, and records the result in the
 * variable scope: a class when this file proves one, the call a value came
 * from when only another file's declaration could say, and nothing when the
 * value is untracked. The class enclosing the code is passed to each entry
 * point, since `$this`, `self` and `parent` are read against it.
 *
 * The return types it reads are this file's own, indexed before the traversal
 * because a method is routinely called above its own declaration.
 */
final class ReceiverTypeInference
{
    use ResolvesClassName;

    /**
     * Declared return types of the methods this file declares, keyed
     * `Class::method` in lower case, since PHP reads both names so.
     *
     * Collected up front because a method is routinely called above its own
     * declaration, and a single-pass visitor would not have read the signature
     * yet when it reaches the call.
     *
     * @var array<string, string>
     */
    private array $returnTypes = [];

    /**
     * What the closure a method returns yields when it is called, keyed as
     * {@see self::$returnTypes} is, for a method whose docblock declares
     * `@return \Closure(): X`. The native type says only `\Closure`.
     *
     * @var array<string, DocumentedClass>
     */
    private array $closureReturns = [];

    /**
     * The class each element of the list a method returns is, keyed as
     * {@see self::$returnTypes} is, for a method whose docblock declares
     * `@return list<X>`. The native type says only `array`.
     *
     * @var array<string, DocumentedClass>
     */
    private array $elementReturns = [];

    /** @var array<string, true> The methods of {@see self::$returnTypes} declared to return `?X`. */
    private array $nullableReturns = [];

    /** The variables a destructuring of a documented return shape binds. */
    private readonly ShapeReturns $shapes;

    public function __construct(
        private readonly VariableTypeScope $variables,
        private readonly DocblockTypes $docblocks,
    ) {
        $this->shapes = new ShapeReturns($variables, $docblocks);
    }

    /**
     * Index what the closures returned by one namespace block's methods yield,
     * and what the lists they return hold, as their docblocks declare it, read
     * through that block's imports.
     *
     * @param array<\PhpParser\Node> $statements
     */
    public function readClosureReturns(int $scope, string $namespace, array $statements): void
    {
        foreach ((new NodeFinder())->findInstanceOf($statements, Stmt\ClassLike::class) as $class) {
            $className = $class->namespacedName?->toString();
            $classTemplates = DocblockTypes::templates($class->getDocComment()?->getText() ?? '');
            foreach ($className === null ? [] : $class->getMethods() as $method) {
                $docComment = $method->getDocComment()?->getText() ?? '';
                $templates = [...$classTemplates, ...DocblockTypes::templates($docComment)];
                $key = strtolower($className . '::' . $method->name->toString());
                $yielded = DocblockTypes::documentedClosureResult($docComment);
                $resolved = $yielded === null ? null : $this->docblocks->documentedClass($yielded, $scope, $namespace, $className, $templates);
                if ($resolved !== null) {
                    $this->closureReturns[$key] = $resolved;
                }
                $returned = DocblockTypes::documentedReturn($docComment);
                $element = $returned === null ? null : DocblockTypes::elementType($returned);
                $elementClass = $element === null ? null : $this->docblocks->documentedClass($element, $scope, $namespace, $className, $templates);
                if ($elementClass !== null) {
                    $this->elementReturns[$key] = $elementClass;
                }
                $this->shapes->read($key, $returned, $scope, $namespace, $className, $templates);
            }
        }
    }

    /**
     * Index the declared return types of the methods the file declares.
     *
     * @param array<\PhpParser\Node> $nodes
     */
    public function readReturnTypes(array $nodes): void
    {
        foreach ((new NodeFinder())->findInstanceOf($nodes, Stmt\ClassLike::class) as $class) {
            $className = $class->namespacedName?->toString();
            if ($className === null) {
                // An anonymous class has no name to key its members by.
                continue;
            }
            foreach ($class->getMethods() as $method) {
                // Only one named type is usable: a union or an intersection names
                // no one receiver. `?Reader` names Reader, as the reconciler reads it.
                $type = OptionalValue::namedType($method->returnType);
                if ($method->returnType instanceof NullableType) {
                    $this->nullableReturns[strtolower($className . '::' . $method->name->toString())] = true;
                }
                if ($type !== null) {
                    // `self` and `static` name the declaring class itself.
                    $returned = $type->toString();
                    $this->returnTypes[strtolower($className . '::' . $method->name->toString())] = in_array(strtolower($returned), ['self', 'static'], true) ? $className : $returned;
                }
            }
        }
    }

    /**
     * Track `$x = new Foo` so later `$x->method()` calls can be attributed to Foo.
     *
     * @param array{name: string, parent: ?string, properties: array<string, string>}|null $class
     */
    public function assignment(Expr\Assign $node, ?array $class): void
    {
        if ($node->var instanceof Expr\List_ || $node->var instanceof Expr\Array_) {
            $this->shapes->destructure($node->var, $this->calledMethodKey($node->expr, $class));

            return;
        }
        if (!$node->var instanceof Expr\Variable || !is_string($node->var->name)) {
            return;
        }
        $prefix = NamespacePrefix::of($node->expr);
        if ($prefix === null) {
            $this->variables->clearPrefix($node->var->name);
        } else {
            $this->variables->setPrefix($node->var->name, $prefix);
        }
        if ($node->expr instanceof Expr\New_ && $node->expr->class instanceof Name) {
            // Inferred from local construction flow — only ever probable.
            $this->variables->set($node->var->name, $this->resolvedClassNameIn($node->expr->class, $class), 'probable');

            return;
        }
        if ($node->expr instanceof Expr\Variable && is_string($node->expr->name) && $node->expr->name !== $node->var->name) {
            $copied = $this->variables->type($node->expr->name);
            if ($copied !== null) {
                // `$handler = $candidate`: the copy holds what the original holds.
                $this->variables->set($node->var->name, $copied, 'probable', $this->variables->template($node->expr->name));

                return;
            }
        }
        $read = $this->readElementType($node->expr, $class);
        if ($read !== null) {
            // `$route = $candidate['template']`, `$first = self::own()[0]`: what
            // a docblock says the array holds there.
            $this->variables->setDocumented($node->var->name, $read, 'probable');

            return;
        }
        $list = $this->returnedElementType($node->expr, $class);
        if ($list !== null) {
            // `$items = self::own()`: the variable holds the list, so a loop over it or a read from it is an element.
            $this->variables->clear($node->var->name);
            $this->variables->setElement($node->var->name, $list);

            return;
        }
        $invoked = $this->invokedType($node->expr);
        if ($invoked !== null) {
            // `$result = $run()` where `$run` holds a closure whose result type is declared.
            $this->variables->setDocumented($node->var->name, $invoked, 'probable');

            return;
        }
        $yields = $this->closureResult($node->expr, $class);
        if ($yields !== null) {
            $this->variables->set($node->var->name, 'Closure', 'probable');
            $this->variables->setInvokes($node->var->name, $yields);

            return;
        }
        $returned = $this->returnedType($node->expr, $class);
        if ($returned !== null) {
            // The type is declared, but the binding to this variable is local
            // flow like the `new` case above, so it stays probable.
            $this->variables->set($node->var->name, $returned, 'probable');

            return;
        }
        $optional = $this->optionalType($node->expr, $class);
        if ($optional !== null) {
            // `$x = $flag ? new Y() : null` is how PHP spells an optional
            // collaborator; losing the type there loses every call through it.
            $this->variables->set($node->var->name, $optional, 'probable');

            return;
        }
        if ($this->propertyAssignment($node->var->name, $node->expr, $class)) {
            return;
        }
        $callee = $this->calleeReference(OptionalValue::withoutNull($node->expr), $class);
        if ($callee !== null) {
            // The receiver is whatever that call returns, and the declaration
            // that would say what is in another file. Record the call so a
            // member access on this variable can name it; the reconciler, which
            // sees every file, finishes the resolution.
            $this->variables->setReturnSource($node->var->name, $callee);

            return;
        }
        // Reassignment to any untracked value invalidates the inferred type so a
        // stale `$x = new A; …; $x = something(); $x->m()` no longer resolves to A.
        $this->variables->clear($node->var->name);
    }

    /**
     * Track `$x ??= new Foo()`, the way PHP builds a collaborator on first use.
     *
     * The variable holds what it held unless that was null, so the
     * construction types it only where nothing else did, and a type it
     * already had survives only when the construction agrees with it.
     *
     * @param array{name: string, parent: ?string, properties: array<string, string>}|null $class
     */
    public function coalescingAssignment(Expr\AssignOp\Coalesce $node, ?array $class): void
    {
        if (!$node->var instanceof Expr\Variable || !is_string($node->var->name)) {
            return;
        }
        $assigned = $node->expr instanceof Expr\New_ && $node->expr->class instanceof Name
            ? $this->resolvedClassNameIn($node->expr->class, $class)
            : $this->returnedType($node->expr, $class);
        $held = $this->variables->type($node->var->name);
        if ($assigned !== null && ($held === null || $held === $assigned) && $this->variables->returnSource($node->var->name) === null
            && $this->variables->propertySource($node->var->name) === null) {
            $this->variables->set($node->var->name, $assigned, 'probable');

            return;
        }
        if ($held !== $assigned) {
            $this->variables->clear($node->var->name);
        }
    }

    /**
     * Type the variables a `foreach` binds: `Enum::cases()` yields the enum's
     * own cases, a documented list its element, and a destructured element
     * ({@see ShapeReturns::iterate()}) what its documented shape holds.
     *
     * @param array{name: string, parent: ?string, properties: array<string, string>, elements?: array<string, DocumentedClass>}|null $class
     */
    public function foreachLoop(Stmt\Foreach_ $node, ?array $class): void
    {
        // The loop rebinds its variables, whatever they held before.
        foreach ([$node->keyVar, $node->valueVar] as $bound) {
            if ($bound instanceof Expr\Variable && is_string($bound->name)) {
                $this->variables->clear($bound->name);
                $this->variables->clearPrefix($bound->name);
            }
        }
        if ($node->valueVar instanceof Expr\List_ || $node->valueVar instanceof Expr\Array_) {
            $this->shapes->iterate($node->valueVar, $node->expr, $this->calledMethodKey($node->expr, $class));
        }
        if (!$node->valueVar instanceof Expr\Variable || !is_string($node->valueVar->name)) {
            return;
        }
        if ($node->expr instanceof Expr\StaticCall
            && $node->expr->class instanceof Name
            && $node->expr->name instanceof Identifier
            && strtolower($node->expr->name->toString()) === 'cases') {
            $this->variables->set($node->valueVar->name, $this->resolvedClassNameIn($node->expr->class, $class), 'probable');

            return;
        }
        $element = match (true) {
            $node->expr instanceof Expr\Variable && is_string($node->expr->name) => $this->variables->element($node->expr->name),
            // A property of this class whose docblock names its element type.
            $node->expr instanceof Expr\PropertyFetch && $node->expr->var instanceof Expr\Variable && $node->expr->var->name === 'this'
                && $node->expr->name instanceof Identifier => $class['elements'][$node->expr->name->toString()] ?? null,
            default => $this->returnedElementType($node->expr, $class),
        };
        if ($element !== null) {
            // A parameter whose docblock names its element type, or a call to
            // a method of this file whose docblock returns a list of one.
            $this->variables->setDocumented($node->valueVar->name, $element, 'probable');

            return;
        }
        // Any other loop rebinds the variable to something untracked.
        $this->variables->clear($node->valueVar->name);
    }

    /**
     * The declaring reference of a call whose receiver is statically known, if any.
     *
     * `Foo::make()` names its declaration outright; `$this->make()` names it once
     * the enclosing class is known. Anything else could dispatch anywhere.
     *
     * @param array{name: string, parent: ?string, properties: array<string, string>}|null $class
     */
    public function calleeReference(Expr $expression, ?array $class): ?string
    {
        if ($expression instanceof Expr\MethodCall
            && $expression->var instanceof Expr\Variable
            && $expression->var->name === 'this'
            && $expression->name instanceof Identifier) {
            $className = $class['name'] ?? null;

            return $className === null ? null : $className . '::' . $expression->name->toString();
        }
        if ($expression instanceof Expr\StaticCall
            && $expression->class instanceof Name
            && $expression->name instanceof Identifier) {
            return $this->resolvedClassNameIn($expression->class, $class) . '::' . $expression->name->toString();
        }
        if ($expression instanceof Expr\MethodCall
            && $expression->var instanceof Expr\New_
            && $expression->var->class instanceof Name
            && $expression->name instanceof Identifier) {
            // `(new Kernel())->server()`: the receiver is named inline.
            return $this->resolvedClassNameIn($expression->var->class, $class) . '::' . $expression->name->toString();
        }
        if ($expression instanceof Expr\MethodCall && $expression->name instanceof Identifier) {
            // A call on a collaborator whose type is declared — an injected
            // property or a typed parameter. The collaborator's own declaration
            // is usually in another file, which is exactly the case this exists
            // for.
            $receiver = $this->declaredReceiverType($expression->var, $class);

            return $receiver === null ? null : $receiver . '::' . $expression->name->toString();
        }

        return null;
    }

    /**
     * The class a call to one of this file's own methods is declared to return, if any.
     *
     * Only calls whose receiver is statically known are considered: `$this->m()`
     * and a static call naming a class. A call on any other receiver could be
     * dispatched anywhere, and guessing there would trade a missing edge for a
     * wrong one.
     *
     * @param array{name: string, parent: ?string, properties: array<string, string>}|null $class
     */
    public function returnedType(Expr $expression, ?array $class): ?string
    {
        $key = $this->calledMethodKey($expression, $class);

        return $key === null ? null : ($this->returnTypes[$key] ?? null);
    }

    /**
     * Whether a call {@see self::returnedType()} types is declared to return
     * `?X`, so a call on its value is as probable as one through another file.
     *
     * @param array{name: string, parent: ?string, properties: array<string, string>}|null $class
     */
    public function returnsNullable(Expr $expression, ?array $class): bool
    {
        return isset($this->nullableReturns[$this->calledMethodKey($expression, $class) ?? '']);
    }

    /**
     * A receiver read through properties of a typed root, as the path the
     * reconciler resolves: `Type::$a::$b` for `$x->a->b`, where `$x` is
     * `$this`, a variable of a known type, or a variable that holds what such
     * a path held. Null when the root's type is unknown or a step is not a
     * plain property name.
     *
     * A step may also be a call, written `name()`, which the reconciler reads
     * through the method's declared return type: `Type::services()::$a` for
     * `$this->typed->services()->a`, and `Type::wire()::brief()` for
     * `Type::wire()->brief()`, whose declarations are usually in other files.
     * A call {@see self::calleeReference()} names outright is no path: the
     * caller names it as a `method_of_return` instead.
     *
     * @param array{name: string, parent: ?string, properties: array<string, string>}|null $class
     */
    public function propertyPath(Expr $receiver, ?array $class): ?string
    {
        if ($receiver instanceof Expr\Variable && is_string($receiver->name) && $receiver->name !== 'this') {
            // `$request = $graph->request; $request->m()`: the variable stands
            // for the path it was read from.
            return $this->variables->propertySource($receiver->name);
        }
        if (($receiver instanceof Expr\MethodCall || $receiver instanceof Expr\NullsafeMethodCall)
            && $receiver->name instanceof Identifier
            && $this->calleeReference($receiver, $class) === null) {
            // `Type::wire()->brief()`: a call on what another call returns.
            $inner = $this->valuePath($receiver->var, $class);

            return $inner === null ? null : $inner . '::' . $receiver->name->toString() . '()';
        }
        if ((!$receiver instanceof Expr\PropertyFetch && !$receiver instanceof Expr\NullsafePropertyFetch)
            || !$receiver->name instanceof Identifier) {
            return null;
        }
        $property = '$' . $receiver->name->toString();
        $root = $receiver->var;
        if ($root instanceof Expr\Variable && is_string($root->name)) {
            $type = $root->name === 'this' ? ($class['name'] ?? null) : $this->variables->type($root->name);
            if ($type !== null) {
                return $type . '::' . $property;
            }
        }
        $inner = $this->valuePath($root, $class);

        return $inner === null ? null : $inner . '::' . $property;
    }

    /**
     * The path of the value an expression evaluates to, for a step of
     * {@see self::propertyPath()}: a call whose callee is named outright
     * (`Type::m()`), or else a property path. `$this->services ?? Type::wire()`
     * holds its left operand whenever that is set, the right being the
     * fallback for when it is not, so it is read as the left one when that
     * has a path.
     *
     * @param array{name: string, parent: ?string, properties: array<string, string>}|null $class
     */
    private function valuePath(Expr $expression, ?array $class): ?string
    {
        if ($expression instanceof Expr\BinaryOp\Coalesce) {
            return $this->valuePath($expression->left, $class) ?? $this->valuePath($expression->right, $class);
        }
        $callee = $this->calleeReference($expression, $class);
        if ($callee !== null) {
            return $callee . '()';
        }

        return $this->propertyPath($expression, $class);
    }

    /**
     * The class each element of the list a call to one of this file's own
     * methods returns is, as that method's docblock declares it.
     *
     * @param array{name: string, parent: ?string, properties: array<string, string>}|null $class
     */
    private function returnedElementType(Expr $expression, ?array $class): ?DocumentedClass
    {
        $key = $this->calledMethodKey($expression, $class);

        return $key === null ? null : ($this->elementReturns[$key] ?? null);
    }

    /**
     * What an array read holds when a docblock says: a literal key of a
     * parameter whose shape names it, an element of a list a variable holds,
     * or any element of what a call to one of this file's methods is declared
     * to return a list of.
     *
     * @param array{name: string, parent: ?string, properties: array<string, string>}|null $class
     */
    private function readElementType(Expr $expression, ?array $class): ?DocumentedClass
    {
        if (!$expression instanceof Expr\ArrayDimFetch) {
            return null;
        }
        if ($expression->var instanceof Expr\Variable && is_string($expression->var->name)) {
            $key = $expression->dim instanceof Scalar\String_ || $expression->dim instanceof Scalar\Int_
                ? $this->variables->shapeKey($expression->var->name, (string) $expression->dim->value)
                : null;

            // A key its shape names, else any element of the list the variable holds.
            return $key ?? $this->variables->element($expression->var->name);
        }

        return $this->returnedElementType($expression->var, $class);
    }

    /**
     * What `$run()` yields when `$run` holds a closure whose result type was
     * declared, by the method that returned it or by the closure itself.
     */
    private function invokedType(Expr $expression): ?DocumentedClass
    {
        if (!$expression instanceof Expr\FuncCall || !$expression->name instanceof Expr\Variable || !is_string($expression->name->name)) {
            return null;
        }

        return $this->variables->invokes($expression->name->name);
    }

    /**
     * What calling the closure an expression evaluates to yields, when that is
     * declared: a closure literal's own return type, or the docblock of a
     * method of this file that returns one.
     *
     * @param array{name: string, parent: ?string, properties: array<string, string>}|null $class
     */
    private function closureResult(Expr $expression, ?array $class): ?DocumentedClass
    {
        if (($expression instanceof Expr\Closure || $expression instanceof Expr\ArrowFunction) && $expression->returnType instanceof Name) {
            return new DocumentedClass($this->resolvedClassNameIn($expression->returnType, $class));
        }
        $key = $this->calledMethodKey($expression, $class);

        return $key === null ? null : ($this->closureReturns[$key] ?? null);
    }

    /**
     * Type the variable of `catch (TooLarge $error)`: only an instance of the
     * caught class reaches the block, so the binding is certain. A catch of
     * several classes (`A | B $error`) names no one type, and binds nothing.
     *
     * @param array{name: string, parent: ?string, properties: array<string, string>}|null $class
     */
    public function catchClause(Stmt\Catch_ $node, ?array $class): void
    {
        if (!$node->var instanceof Expr\Variable || !is_string($node->var->name)) {
            return;
        }
        $this->variables->clearPrefix($node->var->name);
        if (count($node->types) !== 1) {
            $this->variables->clear($node->var->name);

            return;
        }
        $this->variables->set($node->var->name, $this->resolvedClassNameIn($node->types[0], $class));
    }

    /**
     * Track `$x = $typed->property`, the property read into a local first.
     *
     * A property this file types (`$this->parser`) types the variable; any
     * other is declared in whatever file declares the receiver's type, so the
     * variable keeps the path for the reconciler to finish. Either binding is
     * local flow, so it stays probable. False when the value is no such read.
     *
     * @param array{name: string, parent: ?string, properties: array<string, string>}|null $class
     */
    private function propertyAssignment(string $variable, Expr $expression, ?array $class): bool
    {
        if (!$expression instanceof Expr\PropertyFetch && !$expression instanceof Expr\NullsafePropertyFetch) {
            return false;
        }
        $declared = $this->declaredReceiverType($expression, $class);
        if ($declared !== null) {
            $this->variables->set($variable, $declared, 'probable');

            return true;
        }
        $path = $this->propertyPath($expression, $class);
        if ($path === null) {
            return false;
        }
        $this->variables->setPropertySource($variable, $path);

        return true;
    }

    /**
     * The declared type of a receiver expression, when one is tracked.
     *
     * @param array{name: string, parent: ?string, properties: array<string, string>}|null $class
     */
    private function declaredReceiverType(Expr $receiver, ?array $class): ?string
    {
        if ($receiver instanceof Expr\Variable && is_string($receiver->name)) {
            return $receiver->name === 'this'
                ? ($class['name'] ?? null)
                : $this->variables->type($receiver->name);
        }
        if (($receiver instanceof Expr\PropertyFetch || $receiver instanceof Expr\NullsafePropertyFetch)
            && $receiver->var instanceof Expr\Variable
            && $receiver->var->name === 'this'
            && $receiver->name instanceof Identifier) {
            return $class['properties'][$receiver->name->toString()] ?? null;
        }

        return null;
    }

    /**
     * The single class a ternary or a `??` can yield, ignoring a null branch.
     * Null when the branches disagree or when either names something this file
     * cannot resolve: a receiver of one of two types has no one class.
     *
     * @param array{name: string, parent: ?string, properties: array<string, string>}|null $class
     */
    private function optionalType(Expr $expression, ?array $class): ?string
    {
        $branches = match (true) {
            $expression instanceof Expr\Ternary => [$expression->if ?? $expression->cond, $expression->else],
            $expression instanceof Expr\BinaryOp\Coalesce => [$expression->left, $expression->right],
            default => [],
        };
        $types = [];
        foreach ($branches as $branch) {
            if (OptionalValue::isNull($branch)) {
                continue;
            }
            $type = $branch instanceof Expr\New_ && $branch->class instanceof Name
                ? $this->resolvedClassNameIn($branch->class, $class)
                : $this->returnedType($branch, $class) ?? $this->declaredReceiverType($branch, $class);
            if ($type === null) {
                return null;
            }
            $types[$type] = true;
        }

        return count($types) === 1 ? array_key_first($types) : null;
    }

    /**
     * The `Class::method` key, lower-cased, of a call whose receiver is statically known: `$this->m()` or `Foo::m()`.
     *
     * @param array{name: string, parent: ?string, properties: array<string, string>}|null $class
     */
    private function calledMethodKey(Expr $expression, ?array $class): ?string
    {
        if ($expression instanceof Expr\MethodCall
            && $expression->var instanceof Expr\Variable
            && $expression->var->name === 'this'
            && $expression->name instanceof Identifier) {
            $className = $class['name'] ?? null;

            return $className === null ? null : strtolower($className . '::' . $expression->name->toString());
        }
        if ($expression instanceof Expr\StaticCall
            && $expression->class instanceof Name
            && $expression->name instanceof Identifier) {
            return strtolower($this->resolvedClassNameIn($expression->class, $class) . '::' . $expression->name->toString());
        }

        return null;
    }
}
