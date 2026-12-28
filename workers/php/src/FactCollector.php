<?php

declare(strict_types=1);

namespace KnossosPhpScanner;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;

/**
 * Collects the language-level facts for one PHP file.
 *
 * Declarations, inheritance, signature types, calls, and instantiations, with light
 * variable-type tracking so `$x = new Foo; $x->bar()` resolves to Foo rather than
 * being dropped. Anything not provable from syntax is recorded at lower confidence
 * or not at all.
 */
final class FactCollector extends NodeVisitorAbstract
{
    /** @var list<array<string, mixed>> */
    private array $diagnostics = [];

    /** The facts collected so far. */
    private readonly CollectedFacts $facts;

    /** The namespace, classes and callables the traversal is in. */
    private readonly DeclarationScope $scope;

    /** Class names read out of docblocks, through the file's imports. */
    private readonly DocblockTypes $docblocks;

    /** What each local variable in scope holds, as far as the code shows. */
    private readonly VariableTypeScope $variables;

    /** What this file's own methods are declared to return. */
    private readonly DeclaredReturns $returns;

    /** Infers those variables' classes from the code that binds them. */
    private readonly ReceiverTypeInference $receivers;

    /** Eloquent query builders and factories, and the relations they name. */
    private readonly LaravelEloquentFactCollector $eloquent;

    /** What the argvs the code builds launch. */
    private readonly LaunchArgv $launchArgv;

    /** Declarations and the classes their signatures and annotations name. */
    private readonly DeclarationFacts $declarations;

    /** The properties the code reads and writes. */
    private readonly PropertyAccessFacts $properties;

    /** Calls, class references and launched files in expressions. */
    private readonly ReferenceFacts $references;

    /**
     * Each `foreach` whose variables are bound once the value it iterates
     * is read, by that value's node id.
     *
     * @var array<int, Stmt\Foreach_>
     */
    private array $loops = [];

    public function __construct(private readonly string $relativePath)
    {
        $this->facts = new CollectedFacts($relativePath);
        $this->scope = new DeclarationScope($this->facts);
        $this->docblocks = new DocblockTypes();
        $this->variables = new VariableTypeScope();
        $shapes = new ShapeReturns($this->variables, $this->docblocks);
        $this->returns = new DeclaredReturns($this->docblocks, $shapes);
        $this->receivers = new ReceiverTypeInference($this->variables, $this->returns, $shapes);
        [$this->eloquent, $this->launchArgv, $this->declarations, $this->properties, $this->references] = $this->createConcerns();
    }

    /**
     * Index the file's method return types before collecting facts from it.
     *
     * A helper reached only through `$x = $this->make(); $x->use()` otherwise
     * has no inbound edge at all and reads as dead code, which is how this
     * repository's own `server_info` and `diagnose_runtime` entry points came
     * to report the environment methods they call on every request as unused.
     *
     * @param list<Node> $nodes
     */
    #[\Override]
    public function beforeTraverse(array $nodes): ?array
    {
        $scopes = [];
        $namespaces = [];
        foreach ($nodes as $node) {
            if ($node instanceof Stmt\Namespace_) {
                $scopes[spl_object_id($node)] = $node->stmts;
                $namespaces[spl_object_id($node)] = $node->name?->toString() ?? '';
            }
        }
        foreach ($scopes === [] ? [0 => $nodes] : $scopes as $scope => $statements) {
            $this->docblocks->readImports($scope, $statements);
            $this->returns->readClosureReturns($scope, $namespaces[$scope] ?? '', $statements);
        }
        $this->returns->readReturnTypes($nodes);

        return null;
    }

    /** Collect whatever facts this node declares as the traversal enters it. */
    #[\Override]
    public function enterNode(Node $node): ?int
    {
        if ($node instanceof Node\FunctionLike) {
            $this->variables->enter($node);
            $this->eloquent->enterFunction();
            $this->declarations->enterTemplates($node);
        }
        if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
            $this->declarations->closureSignature($node);
        }
        if ($node instanceof Stmt\Namespace_) {
            $this->scope->enterNamespace($node);
        }
        $this->properties->markWrites($node);
        $this->declarations->enter($node);
        $this->inferReceiverTypes($node);
        $this->references->enter($node);
        $this->properties->enter($node);
        $this->references->callableReach($node);
        if ($node instanceof Stmt\ClassLike || $node instanceof Stmt\Property || $node instanceof Stmt\ClassMethod) {
            $this->declarations->annotationReferences($node);
        }

        return null;
    }

    /** Unwind scope on the way out, keeping enclosing-class attribution correct. */
    #[\Override]
    public function leaveNode(Node $node): ?int
    {
        if ($node instanceof Expr\Assign) {
            // After the value is read: `$x = $x->next()` calls on the old `$x`.
            $this->receivers->assignment($node, $this->scope->currentClass());
            $this->eloquent->assignment($node);
        } elseif ($node instanceof Stmt\Expression) {
            // `/** @var list<array{X}> $rows */ $rows = …;` types `$rows` once bound.
            $this->declarations->documentedLocals($node);
        }
        if ($node instanceof Node\FunctionLike) {
            $this->variables->leave();
            $this->eloquent->leaveFunction();
            $this->declarations->leaveTemplates();
        }
        if ($node instanceof Stmt\ClassMethod || $node instanceof Stmt\Function_) {
            $this->scope->leaveCallable();
        } elseif ($node instanceof Stmt\ClassLike) {
            $this->scope->leaveClass();
            $this->launchArgv->leaveClass();
        }
        $loop = $this->loops[spl_object_id($node)] ?? null;
        if ($loop !== null) {
            // Last, once the iterated value is read: `foreach ($x->all() as $x)` calls on the
            // old `$x`, and `foreach ($y = new C() as $y)` rebinds `$y` after assigning it.
            unset($this->loops[spl_object_id($node)]);
            $this->receivers->foreachLoop($loop, $this->scope->currentClass());
        }

        return null;
    }

    /**
     * The node facts collected from this file.
     *
     * @return list<array<string, mixed>>
     */
    public function nodes(): array
    {
        return $this->facts->nodes();
    }

    /**
     * The edge facts collected from this file.
     *
     * @return list<array<string, mixed>>
     */
    public function edges(): array
    {
        return $this->facts->edges();
    }

    /**
     * What could not be analysed, reported rather than thrown.
     *
     * @return list<array<string, mixed>>
     */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    /**
     * Build the collector's concerns, which share its scope, its facts and what
     * it knows of the file's variables and docblocks.
     *
     * @return array{LaravelEloquentFactCollector, LaunchArgv, DeclarationFacts, PropertyAccessFacts, ReferenceFacts}
     */
    private function createConcerns(): array
    {
        $eloquent = new LaravelEloquentFactCollector($this->variables, $this->scope->resolvedClassName(...));
        $launchArgv = new LaunchArgv();

        return [
            $eloquent,
            $launchArgv,
            new DeclarationFacts($this->relativePath, $this->facts, $this->scope, $this->docblocks, $this->variables, $launchArgv),
            new PropertyAccessFacts($this->facts, $this->scope, $this->variables, $eloquent),
            new ReferenceFacts($this->relativePath, $this->facts, $this->scope, $this->variables, $this->receivers, $eloquent, $launchArgv),
        ];
    }

    /** Infer the classes the variables a `??=` or `catch` binds hold, and queue a `foreach` until its value is read. */
    private function inferReceiverTypes(Node $node): void
    {
        if ($node instanceof Expr\AssignOp\Coalesce) {
            $this->receivers->coalescingAssignment($node, $this->scope->currentClass());
        } elseif ($node instanceof Stmt\Foreach_) {
            $this->loops[spl_object_id($node->expr)] = $node;
        } elseif ($node instanceof Stmt\Catch_) {
            $this->receivers->catchClause($node, $this->scope->currentClass());
        }
    }
}
