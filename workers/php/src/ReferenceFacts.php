<?php

declare(strict_types=1);

namespace KnossosPhpScanner;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;

/**
 * The calls and class references {@see FactCollector} collects from expressions: `new`,
 * static, method and function calls, the classes `Foo::X`, `Foo::$x` and `instanceof`
 * name, callables handed to a call, and the files an argv the code builds launches.
 */
final class ReferenceFacts
{
    use ResolvesDeclarationName;

    /** The PhpParser traversers that call a visitor's hooks. */
    private const TRAVERSERS = ['PhpParser\\NodeTraverser', 'PhpParser\\NodeTraverserInterface'];

    /** What a traverser calls on every visitor it is given. */
    private const VISITOR_HOOKS = ['beforeTraverse', 'enterNode', 'leaveNode', 'afterTraverse'];

    public function __construct(
        private readonly string $relativePath,
        private readonly CollectedFacts $facts,
        private readonly DeclarationScope $scope,
        private readonly VariableTypeScope $variables,
        private readonly ReceiverTypeInference $receivers,
        private readonly LaravelEloquentFactCollector $eloquent,
        private readonly LaunchArgv $launchArgv,
    ) {}

    /** Collect the calls and class references an expression makes. */
    public function enter(Node $node): void
    {
        if ($node instanceof Expr\New_) {
            $this->newExpression($node);
        } elseif ($node instanceof Expr\StaticCall) {
            $this->staticCall($node);
        } elseif ($node instanceof Expr\ClassConstFetch || $node instanceof Expr\StaticPropertyFetch || $node instanceof Expr\Instanceof_) {
            $this->classReference($node->class, $node);
        } elseif ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
            $this->methodCall($node);
        } elseif ($node instanceof Expr\FuncCall) {
            $this->functionCall($node);
        } elseif ($node instanceof Expr\Array_) {
            $this->launchedFile($node);
        }
    }

    /**
     * The files an argv the code builds runs ({@see LaunchArgv}). Each is a speculative
     * `launches` edge naming the file by path, which the core resolves to that file's module
     * and drops when the project holds no such file; a path known only by its tail is marked
     * `suffix`, for the one project file ending with it, and one a method of the class built
     * names that method (`helper`), whose directory the core puts before the tail; a `bare`
     * name, which names a file only so, is dropped without a class to name the helper by.
     * Where the process is started does not matter: the code that names what runs is what a
     * change to that file affects.
     */
    private function launchedFile(Expr\Array_ $array): void
    {
        $class = $this->scope->currentClass();
        foreach ($this->launchArgv->launches($array) as [$path, $suffix, $named, $helper, $bare]) {
            $through = $helper === null || $class === null ? [] : ['helper' => CollectedFacts::reference('method', $class['name'] . '::' . $helper)] + ($bare ? ['bare' => true] : []);
            if ($bare && $through === []) {
                continue;
            }
            $attributes = ($suffix ? ['speculative' => true, 'suffix' => true] : ['speculative' => true]) + $through;
            $this->facts->addEdge('launches', $this->scope->currentSource(), CollectedFacts::reference('launched_file', $path), $array, 'probable', $attributes);
            if (!$bare) {
                $this->launchedCommand($path, $named, $array);
            }
        }
    }

    /**
     * The console command an argv runs by name: `[PHP_BINARY, 'artisan', 'orders:poll']`
     * runs the Artisan command declaring `orders:poll`, and `['php', 'bin/console', 'app:sync']`
     * the Symfony command named `app:sync`. A speculative call, resolved by the core
     * as `Artisan::call()` and `#[AsCommand]` names are, and dropped when no command
     * of the project declares the name.
     */
    private function launchedCommand(string $script, ?Expr $argument, Expr\Array_ $array): void
    {
        if (!$argument instanceof Node\Scalar\String_) {
            return;
        }
        $name = preg_split('/\s/', trim($argument->value), 2)[0] ?? '';
        $kind = match (true) {
            basename($script) === 'artisan' => 'artisan_command',
            $script === 'bin/console' || str_ends_with($script, '/bin/console') => 'command',
            default => null,
        };
        if ($kind !== null && $name !== '' && !str_starts_with($name, '-')) {
            $this->facts->addEdge('calls', $this->scope->currentSource(), 'php:' . $kind . ':' . $name, $array, 'probable', ['speculative' => true]);
        }
    }

    /** Emit an `instantiates` edge for a `new` whose class is statically known. */
    private function newExpression(Expr\New_ $node): void
    {
        if ($node->class instanceof Name) {
            $class = $this->scope->resolvedClassName($node->class);
            $this->facts->addEdge('constructs', $this->scope->currentSource(), CollectedFacts::reference('class', $class), $node);
            if (self::isTraverser($class)) {
                foreach ($node->args as $argument) {
                    $this->traverserHooks($argument, $node);
                }
            }

            return;
        }
        // `new class { ... }` builds the class it declares, under the same
        // path:line name its declaration gets.
        if ($node->class instanceof Stmt\Class_) {
            $this->facts->addEdge('constructs', $this->scope->currentSource(), CollectedFacts::reference('class', $this->declarationName($node->class, $this->relativePath)), $node);

            return;
        }
        // `new ('App\\Cards\\' . $name)` or `new $card` after `$card = 'App\\Cards\\' . $name`:
        // any class in that namespace may be the one built.
        $prefix = match (true) {
            $node->class instanceof Expr\Variable && is_string($node->class->name) => $this->variables->prefix($node->class->name),
            $node->class instanceof Expr => NamespacePrefix::of($node->class),
            default => null,
        };
        if ($prefix !== null) {
            $this->facts->addEdge('references', $this->scope->currentSource(), 'php:class_prefix:' . $prefix, $node, 'probable');
        }
    }

    /** Emit a `calls` edge for a static call, resolving `self`/`static`/`parent` against the current class. */
    private function staticCall(Expr\StaticCall $node): void
    {
        if (!$node->class instanceof Name || !$node->name instanceof Identifier) {
            return;
        }
        $source = $this->scope->currentSource();
        $class = $this->scope->resolvedClassName($node->class);
        $this->facts->addEdge('calls', $source, CollectedFacts::reference('method', $class . '::' . $node->name->toString()), $node, 'certain', $node->isFirstClassCallable() ? ['callable' => true] : []);
        $this->classReference($node->class, $node);
        $this->eagerLoads($node, $class);
    }

    /**
     * Edge the Eloquent relations a query or a model on `$class` names in a
     * string (see {@see LaravelEloquentFactCollector::relations()}). The edge
     * is speculative: if the class declares no method of that name, the
     * reconciler drops it.
     */
    private function eagerLoads(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $node, ?string $class): void
    {
        if ($class === null) {
            return;
        }
        foreach ($this->eloquent->relations($node) as $relation) {
            $this->facts->addEdge('references', $this->scope->currentSource(), CollectedFacts::reference('method', $class . '::' . $relation), $node, 'probable', ['speculative' => true]);
        }
    }

    /**
     * Record that the enclosing symbol names a class in an expression position:
     * `Foo::bar()`, `Foo::CONST`, `Foo::class`, `Foo::$prop`, `x instanceof Foo`.
     *
     * The call and constant edges point at the *member*, so without this a class
     * or enum reached only through its static members has no inbound edge of its
     * own and reads as unreferenced — the same gap parameter and property types
     * already close by edging `references` to the declaring type.
     *
     * A class naming itself is skipped: `self::`, `static::`, and an explicit
     * mention of the enclosing class, in any case, are internal traffic, not usage, and
     * counting them would make every class with one internal static call look
     * reachable. `parent::` resolves to a different class and is kept.
     */
    private function classReference(Node $class, Node $evidence): void
    {
        if (!$class instanceof Name) {
            return;
        }
        $source = $this->scope->currentSource();
        $resolved = $this->scope->resolvedClassName($class);
        if (strcasecmp($resolved, $this->scope->currentClass()['name'] ?? '') === 0) {
            return;
        }
        $this->facts->addEdge('references', $source, CollectedFacts::reference('class', $resolved), $evidence);
    }

    /** Whether `$class` names one of the PhpParser traversers, in any case. */
    private static function isTraverser(string $class): bool
    {
        foreach (self::TRAVERSERS as $traverser) {
            if (strcasecmp($class, $traverser) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * A traverser calls `beforeTraverse`, `enterNode`, `leaveNode` and `afterTraverse` on every
     * visitor it is given, from vendor code that no scan sees. Where the visitor's class is known
     * (built inline, the enclosing class itself as `$this`, or held in a typed variable or
     * property) the call is implied at the place it is given:
     * one probable, speculative `calls` edge per hook, so the core keeps the hooks the class or
     * its ancestors declare and drops the rest.
     */
    private function traverserHooks(Node\Arg|Node\VariadicPlaceholder $argument, Node $evidence): void
    {
        if (!$argument instanceof Node\Arg || $argument->unpack) {
            return;
        }
        $visitor = $this->valueClass($argument->value);
        if ($visitor === null) {
            return;
        }
        foreach (self::VISITOR_HOOKS as $hook) {
            $this->facts->addEdge('calls', $this->scope->currentSource(), CollectedFacts::reference('method', $visitor . '::' . $hook), $evidence, 'probable', ['speculative' => true, 'dispatch' => 'PhpParser\\NodeTraverser']);
        }
    }

    /**
     * The class of an object the code holds, where it shows it: built inline,
     * `$this`, or held in a typed variable or `$this` property. `new Y()`
     * names its class inline, so unlike a variable assigned earlier nothing
     * could reassign it; an anonymous class has no name. `$a ?? $b` is
     * whichever operand is set, so it has a class only when both have that one.
     */
    private function valueClass(Expr $value): ?string
    {
        if ($value instanceof Expr\BinaryOp\Coalesce) {
            $left = $this->valueClass($value->left);

            return $left !== null && $left === $this->valueClass($value->right) ? $left : null;
        }

        return match (true) {
            $value instanceof Expr\New_ && $value->class instanceof Name => $this->scope->resolvedClassName($value->class),
            $value instanceof Expr\Variable && $value->name === 'this' => $this->scope->currentClass()['name'] ?? null,
            $value instanceof Expr\Variable && is_string($value->name) => $this->variables->type($value->name),
            ($value instanceof Expr\PropertyFetch || $value instanceof Expr\NullsafePropertyFetch) && $value->var instanceof Expr\Variable && $value->var->name === 'this' && $value->name instanceof Identifier => $this->scope->propertyType($value->name->toString()),
            default => null,
        };
    }

    /** Each method a call is handed as a callable argument (`CallableReach`): a speculative `calls` edge marked `callable`, since PHP may pass it more arguments than it takes. */
    public function callableReach(Node $node): void
    {
        if (!$node instanceof Expr\CallLike) {
            return;
        }
        foreach (CallableReach::arguments($node, $this->valueClass(...), $this->scope->resolvedClassName(...)) as [$method, $argument]) {
            $this->facts->addEdge('calls', $this->scope->currentSource(), CollectedFacts::reference('method', $method), $argument, 'probable', ['speculative' => true, 'callable' => true]);
        }
    }

    /** Emit a `calls` edge, using the tracked variable type to name the receiver where possible. */
    private function methodCall(Expr\MethodCall|Expr\NullsafeMethodCall $node): void
    {
        if (!$node->name instanceof Identifier) {
            return;
        }
        $source = $this->scope->currentSource();

        // A declared parameter or property type stays certain; one inferred
        // from a local `$x = new Y` assignment is only ever probable (the
        // variable may be conditional or reassigned before the call). In
        // `$this->make()->use()` the receiver is the inner call itself, so its
        // declared return type names it with nothing in between to reassign it.
        // `($k === null ? null : Readers::json($k))?->read()` calls on the non-null branch.
        $receiver = OptionalValue::withoutNull($node->var);
        $class = $receiver instanceof Expr\MethodCall || $receiver instanceof Expr\StaticCall
            ? $this->receivers->returnedType($receiver, $this->scope->currentClass())
            : $this->valueClass($receiver);
        $confidence = match (true) {
            $receiver instanceof Expr\Variable && is_string($receiver->name) && $receiver->name !== 'this' => $this->variables->confidence($receiver->name),
            // `$a ?? $b`: the operand that runs is chosen at run time.
            $receiver instanceof Expr\BinaryOp\Coalesce => 'probable',
            // `?Reader`: the value may be null, as with a method of another file.
            $this->receivers->returnsNullable($receiver, $this->scope->currentClass()) => 'probable',
            default => 'certain',
        };
        $this->eagerLoads($node, $class ?? $this->eloquent->builderRoot($node->var));
        if ($class !== null && $node->name->toString() === 'addVisitor' && self::isTraverser($class) && isset($node->args[0])) {
            $this->traverserHooks($node->args[0], $node);
        }

        if ($class !== null) {
            // A docblock's `@template` parameter (`@param list<T> $rules`)
            // names no class: kept only when the reconciler finds the member.
            $template = $receiver instanceof Expr\Variable && is_string($receiver->name) && $this->variables->template($receiver->name);
            $attributes = ($node->isFirstClassCallable() ? ['callable' => true] : []) + ($template ? ['speculative' => true] : []);
            $this->facts->addEdge('calls', $source, CollectedFacts::reference('method', $class . '::' . $node->name->toString()), $node, $confidence, $attributes);

            return;
        }
        $path = $this->receivers->propertyPath($receiver, $this->scope->currentClass());
        if ($path !== null) {
            // A property of a typed receiver (`$context->options->flag()`),
            // declared in whatever file declares that type, often as a
            // promoted constructor parameter. Resolved by the reconciler from
            // every file's declared property types, and dropped there if a
            // step names no typed property.
            $this->facts->addEdge(
                'calls',
                $source,
                CollectedFacts::reference('method_of_property', $path . '::' . $node->name->toString()),
                $node,
                'probable',
            );

            return;
        }
        $returnedBy = $this->receiverReturnSource($receiver);
        if ($returnedBy !== null) {
            // Named indirectly: the member, and the call whose result it is on.
            // Resolved by the reconciler once every file's return types are known,
            // and dropped there if they do not name a member that exists.
            $this->facts->addEdge(
                'calls',
                $source,
                CollectedFacts::reference('method_of_return', $returnedBy . '::' . $node->name->toString()),
                $node,
                'probable',
            );

            return;
        }
        // Nothing types the receiver. A method by this name may be what the
        // call reaches, so the caller records it for dead-code confidence.
        $this->facts->untypedCall($source, $node->name->toString());
    }

    /** The call a receiver's value came from, whether held in a variable or used inline. */
    private function receiverReturnSource(Expr $receiver): ?string
    {
        if ($receiver instanceof Expr\Variable && is_string($receiver->name) && $receiver->name !== 'this') {
            return $this->variables->returnSource($receiver->name);
        }

        return $receiver instanceof Expr\MethodCall || $receiver instanceof Expr\NullsafeMethodCall || $receiver instanceof Expr\StaticCall
            ? $this->receivers->calleeReference($receiver, $this->scope->currentClass())
            : null;
    }

    /** Emit a `calls` edge to a free function. */
    private function functionCall(Expr\FuncCall $node): void
    {
        if ($node->name instanceof Name) {
            $this->facts->addEdge('calls', $this->scope->currentSource(), $this->functionReference($node->name), $node);
        }
    }

    /**
     * The reference a function call names, deferring the ambiguous case.
     *
     * PHP resolves an unqualified call inside a namespace to that namespace's
     * function when one exists and to the global function otherwise — a choice
     * that depends on declarations in other files, which a per-file scanner
     * cannot see. Naming it as written resolved every such call to the global
     * candidate, so a namespaced free function called from its own namespace
     * gained a phantom global twin and carried no inbound edge itself.
     *
     * A `use function` import and a leading backslash are already unambiguous:
     * the parser marks both fully qualified, and they are named outright.
     */
    private function functionReference(Name $name): string
    {
        $resolved = $name->getAttribute('resolvedName');
        if ($resolved instanceof Name) {
            return CollectedFacts::reference('function', $resolved->toString());
        }
        $namespaced = $name->getAttribute('namespacedName');
        if (!$name instanceof Name\FullyQualified
            && $namespaced instanceof Name
            && $namespaced->toString() !== $name->toString()) {
            return CollectedFacts::reference('namespaced_function', $namespaced->toString());
        }

        return CollectedFacts::reference('function', $name->toString());
    }
}
