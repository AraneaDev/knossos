<?php

declare(strict_types=1);

namespace KnossosPhpScanner;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;

/**
 * The declaration facts {@see FactCollector} collects: classes, interfaces, traits and
 * enums with their inheritance, methods, functions and properties, the classes their
 * signatures name, and the classes an annotation names in a docblock.
 */
final class DeclarationFacts
{
    use ResolvesClassName;
    use ResolvesDeclarationName;

    /**
     * The `@template` parameters in scope in each function-like node the
     * traversal is inside, innermost last: a method's and its class's, a
     * function's own, a closure's own and those around it.
     *
     * @var list<list<string>>
     */
    private array $templates = [];

    public function __construct(
        private readonly string $relativePath,
        private readonly CollectedFacts $facts,
        private readonly DeclarationScope $scope,
        private readonly DocblockTypes $docblocks,
        private readonly VariableTypeScope $variables,
        private readonly LaunchArgv $launchArgv,
    ) {}

    /** Collect the facts a class-like, method, function, trait use or property declares. */
    public function enter(Node $node): void
    {
        if ($node instanceof Stmt\ClassLike) {
            $this->enterClassLike($node);
        } elseif ($node instanceof Stmt\ClassMethod) {
            $this->enterMethod($node);
        } elseif ($node instanceof Stmt\Function_) {
            $this->enterFunction($node);
        } elseif ($node instanceof Stmt\TraitUse) {
            $this->traitUse($node);
        } elseif ($node instanceof Stmt\Property) {
            $this->property($node);
        } elseif ($node instanceof Stmt\Foreach_) {
            $this->documentedLocals($node);
        }
    }

    /** Open a function-like node's `@template` scope, before its declaration is read. */
    public function enterTemplates(Node\FunctionLike $node): void
    {
        $class = $this->scope->currentClass()['templates'] ?? [];
        $around = match (true) {
            $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction => $this->templates === [] ? $class : $this->templates[array_key_last($this->templates)],
            $node instanceof Stmt\ClassMethod => $class,
            default => [],
        };
        $this->templates[] = [...$around, ...DocblockTypes::templates($node->getDocComment()?->getText() ?? '')];
    }

    /** Close the innermost function-like node's `@template` scope. */
    public function leaveTemplates(): void
    {
        array_pop($this->templates);
    }

    /**
     * Remember the element shape a statement's `@var` gives a local list,
     * `@var list<array{X, Y}> $pairs` on a loop over it or on the assignment
     * that binds it, so a loop destructuring its elements types what it binds.
     * An assignment's is read once it has bound the variable.
     */
    public function documentedLocals(Stmt\Foreach_|Stmt\Expression $node): void
    {
        $class = $this->scope->currentClass()['name'] ?? null;
        foreach (DocblockTypes::documentedVariables($node->getDocComment()?->getText() ?? '') as $name => $type) {
            $shape = $this->docblocks->documentedShape(DocblockTypes::elementShapeTypes($type), $this->scope->namespaceScope(), $this->scope->namespaceName(), $class, $this->templates === [] ? [] : $this->templates[array_key_last($this->templates)]);
            if ($shape !== []) {
                $this->variables->setElementShape($name, $shape);
            }
        }
    }

    /**
     * Classes a Doctrine-style annotation names in a string.
     *
     * `@Gedmo\SlugHandler(class="App\Slug\Handler")` and
     * `@ORM\Entity(repositoryClass="App\Repository\X")` hand a class to a
     * library by name, and nothing else refers to it. Only fully qualified
     * names are taken: a short one would need the file's imports to resolve.
     */
    public function annotationReferences(Node $node): void
    {
        $comment = $node->getDocComment();
        if ($comment === null) {
            return;
        }
        preg_match_all(
            '/\b(?:class|repositoryClass|targetEntity|entityClass|handler)\s*=\s*"\\\\{0,2}([A-Za-z_][A-Za-z0-9_]*(?:\\\\{1,2}[A-Za-z_][A-Za-z0-9_]*)+)"/',
            $comment->getText(),
            $matches,
        );
        $classNames = array_map(static fn(string $className): string => str_replace('\\\\', '\\', $className), $matches[1]);
        // `@AdminEmail` and `@Assert\NotBlank(...)`: an annotation is a class,
        // named through the imports. A tag nothing imports (`@param`) is not.
        preg_match_all('/(?:^|[\s*])@(\\\\?[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*)/m', $comment->getText(), $tags);
        foreach ($tags[1] as $tag) {
            if (str_starts_with($tag, '\\')) {
                $classNames[] = substr($tag, 1);
                continue;
            }
            $imported = $this->docblocks->imported($this->scope->namespaceScope(), $tag);
            if ($imported !== null) {
                $classNames[] = $imported;
            }
        }
        foreach (array_unique($classNames) as $className) {
            $this->facts->addEdge('references', $this->scope->currentSource(), CollectedFacts::reference('class', $className), $node);
        }
    }

    /** Emit the class/interface/trait/enum node and its inheritance edges. */
    private function enterClassLike(Stmt\ClassLike $node): void
    {
        $kind = match (true) {
            $node instanceof Stmt\Interface_ => 'interface',
            $node instanceof Stmt\Trait_ => 'trait',
            $node instanceof Stmt\Enum_ => 'enum',
            default => 'class',
        };
        $name = $this->declarationName($node, $this->relativePath);
        $id = CollectedFacts::reference($kind, $name);
        $parent = $node instanceof Stmt\Class_ && $node->extends instanceof Name
            ? $this->name($node->extends)
            : null;
        $interfaces = [];
        if ($node instanceof Stmt\Class_ || $node instanceof Stmt\Enum_) {
            $interfaces = array_map(fn(Name $interface): string => $this->name($interface), $node->implements);
        } elseif ($node instanceof Stmt\Interface_) {
            $interfaces = array_map(fn(Name $interface): string => $this->name($interface), $node->extends);
        }

        $this->facts->addNode($id, $kind, $name, $node->name?->toString() ?? '{anonymous}', $node, [
            'abstract' => $node instanceof Stmt\Class_ && $node->isAbstract(),
            'final' => $node instanceof Stmt\Class_ && $node->isFinal(),
            'readonly' => $node instanceof Stmt\Class_ && $node->isReadonly(),
            'extends' => $parent, 'implements' => $interfaces,
            'php_attributes' => $this->attributeNames($node->attrGroups),
            ...MemberNames::of($node),
            ...Fields::of($node),
        ]);

        if ($node instanceof Stmt\Class_ && $node->extends instanceof Name) {
            $this->facts->addEdge('extends', $id, CollectedFacts::reference('class', $parent), $node->extends);
            if (strcasecmp($parent, 'Symfony\\Component\\Validator\\Constraint') === 0 && $node->getMethod('validatedBy') === null) {
                // Validated by `static::class . 'Validator'` unless its own
                // `validatedBy()` says otherwise; kept only when that class
                // exists.
                $this->facts->addEdge('references', $id, CollectedFacts::reference('class', $name . 'Validator'), $node, attributes: ['speculative' => true]);
            }
        }
        if ($node instanceof Stmt\Class_ || $node instanceof Stmt\Enum_) {
            foreach ($node->implements as $interface) {
                $this->facts->addEdge('implements', $id, CollectedFacts::reference('interface', $this->name($interface)), $interface);
            }
        }
        if ($node instanceof Stmt\Interface_) {
            foreach ($node->extends as $interface) {
                $this->facts->addEdge('extends', $id, CollectedFacts::reference('interface', $this->name($interface)), $interface);
            }
        }

        $this->scope->enterClass($id, $name, $parent, $interfaces, DocblockTypes::templates($node->getDocComment()?->getText() ?? ''));
        $this->launchArgv->enterClass($node);
    }

    /** Emit a method node, its edge to the declaring class, and its signature types. */
    private function enterMethod(Stmt\ClassMethod $node): void
    {
        $class = $this->scope->currentClass();
        if ($class === null) {
            return;
        }

        $name = $class['name'] . '::' . $node->name->toString();
        $id = CollectedFacts::reference('method', $name);
        $attributes = $this->attributeNames($node->attrGroups);
        $this->facts->addNode($id, 'method', $name, $node->name->toString(), $node, [
            'visibility' => $node->isPublic() ? 'public' : ($node->isProtected() ? 'protected' : 'private'),
            'static' => $node->isStatic(), 'abstract' => $node->isAbstract(),
            'signature' => Signature::of($node),
            'php_attributes' => $attributes,
            ...(MethodConventions::isVirtualProperty($node, $attributes) || MethodConventions::isEloquentConvention($this->scope->typeNames($node->returnType), $attributes) ? ['runtime_invoked' => true] : []),
            ...(MethodConventions::overridesSupertypeMember($node, $attributes, $class) ? ['overrides' => true] : []),
            ...(($directory = LaunchArgv::directory($node)) !== null ? ['path_prefix' => $directory] : []),
        ]);
        $this->facts->addEdge('contains', $class['id'], $id, $node);
        $this->scope->enterCallable($id);

        $constructor = strtolower($node->name->toString()) === '__construct';
        $this->parametersAndReturn($node->params, $node->returnType, $constructor ? $class['id'] : $id, $constructor);
        $this->documentedElementTypes($node);
    }

    /**
     * Resolved attribute class names, so attribute-driven wiring is visible statically.
     *
     * @param list<Node\AttributeGroup> $groups @return list<string>
     */
    private function attributeNames(array $groups): array
    {
        $names = [];
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                $names[] = $this->name($attribute->name);
            }
        }
        return array_values(array_unique($names));
    }

    /** Emit a free function node and its signature types. */
    private function enterFunction(Stmt\Function_ $node): void
    {
        $name = $this->declarationName($node, $this->relativePath);
        $id = CollectedFacts::reference('function', $name);
        $this->facts->addNode($id, 'function', $name, $node->name->toString(), $node, ['signature' => Signature::of($node)]);
        $this->scope->enterCallable($id);
        $this->parametersAndReturn($node->params, $node->returnType, $id, false);
        $this->documentedElementTypes($node);
    }

    /**
     * Remember the element type a parameter's docblock gives an array or
     * iterable parameter (`@param list<Fact> $facts`), so a loop over it types
     * its value. The native type says only `array`, and a loop over a list of
     * collaborators is how most of them are reached. A promoted constructor
     * parameter is also the property it declares, so a loop over
     * `$this->rules` reads the same element type.
     */
    private function documentedElementTypes(Stmt\ClassMethod|Stmt\Function_ $node): void
    {
        // Each parameter by name, and whether it is a property the constructor promotes.
        $parameters = [];
        foreach ($node->params as $param) {
            if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                $parameters[$param->var->name] = $param->isPromoted();
            }
        }
        $class = $this->scope->currentClass();
        $docComment = $node->getDocComment()?->getText() ?? '';
        // A name the class or the callable declares `@template` names no class.
        $templates = [...$class['templates'] ?? [], ...DocblockTypes::templates($docComment)];
        foreach (DocblockTypes::documentedParameters($docComment) as $name => $type) {
            if (!isset($parameters[$name])) {
                continue;
            }
            $element = DocblockTypes::elementType($type);
            $resolved = $element === null ? null : $this->docblocks->documentedClass($element, $this->scope->namespaceScope(), $this->scope->namespaceName(), $class['name'] ?? null, $templates);
            if ($resolved !== null) {
                $this->variables->setElement($name, $resolved);
                if ($parameters[$name]) {
                    $this->scope->setPropertyElement($name, $resolved);
                }
            }
            // `@param array{template: X} $candidate`: what `$candidate['template']` holds.
            $keys = $this->docblocks->documentedShape(DocblockTypes::shapeTypes($type), $this->scope->namespaceScope(), $this->scope->namespaceName(), $class['name'] ?? null, $templates);
            if ($keys !== []) {
                $this->variables->setShape($name, $keys);
            }
            // `@param list<array{X, Y}> $pairs`: what a loop destructuring it binds.
            $elements = $this->docblocks->documentedShape(DocblockTypes::elementShapeTypes($type), $this->scope->namespaceScope(), $this->scope->namespaceName(), $class['name'] ?? null, $templates);
            if ($elements !== []) {
                $this->variables->setElementShape($name, $elements);
            }
        }
    }

    /**
     * Emit edges for parameter and return types, which is most of what couples one class to another.
     *
     * @param list<Node\Param> $params
     */
    private function parametersAndReturn(array $params, ?Node $returnType, string $source, bool $constructor): void
    {
        foreach ($params as $param) {
            $types = $this->scope->typeNames($param->type);
            foreach ($types as $type) {
                $this->facts->addEdge($constructor ? 'injects' : 'references', $source, CollectedFacts::reference('class', $type), $param);
            }
            if ($constructor && $param->flags !== 0 && is_string($param->var->name)) {
                $this->promotedProperty($param, $param->var->name, $types);
            }
            if ($types !== [] && is_string($param->var->name)) {
                $this->variables->set($param->var->name, $types[0]);
                if ($constructor && $param->flags !== 0) {
                    $this->scope->setPropertyType($param->var->name, $types[0]);
                }
            }
        }

        foreach ($this->scope->typeNames($returnType) as $type) {
            $this->facts->addEdge('returns', $this->scope->currentCallableId() ?? $source, CollectedFacts::reference('class', $type), $returnType);
        }
    }

    /** Emit `uses` edges; a trait's members otherwise appear to belong to nothing. */
    private function traitUse(Stmt\TraitUse $node): void
    {
        $class = $this->scope->currentClass();
        if ($class === null) {
            return;
        }
        foreach ($node->traits as $trait) {
            $this->facts->addEdge('uses_trait', $class['id'], CollectedFacts::reference('trait', $this->name($trait)), $trait, attributes: array_filter(['visibility_changed' => TraitUseVisibility::changed($node, $this->name($trait), $this->name(...))]));
        }
    }

    /**
     * Emit a promoted constructor parameter as the property it declares.
     *
     * A promoted parameter is a property like any other, and another file's
     * `$context->options->flag()` is resolved through its declared type, which
     * the reconciler reads from the property's `references` edge.
     *
     * @param list<string> $types
     */
    private function promotedProperty(Node\Param $param, string $name, array $types): void
    {
        $class = $this->scope->currentClass();
        if ($class === null) {
            return;
        }
        $canonical = $class['name'] . '::$' . $name;
        $id = CollectedFacts::reference('property', $canonical);
        $this->facts->addNode($id, 'property', $canonical, '$' . $name, $param, ['promoted' => true]);
        $this->facts->addEdge('contains', $class['id'], $id, $param);
        foreach ($types as $type) {
            $this->facts->addEdge('references', $id, CollectedFacts::reference('class', $type), $param->type ?? $param);
        }
    }

    /** Emit a property node and an edge for its declared type. */
    private function property(Stmt\Property $node): void
    {
        $class = $this->scope->currentClass();
        if ($class === null) {
            return;
        }
        $types = $this->scope->typeNames($node->type);
        foreach ($node->props as $property) {
            $name = $class['name'] . '::$' . $property->name->toString();
            $id = CollectedFacts::reference('property', $name);
            $this->facts->addNode($id, 'property', $name, '$' . $property->name->toString(), $property, self::artisanCommand($property));
            $this->facts->addEdge('contains', $class['id'], $id, $property);
            foreach ($types as $type) {
                $this->facts->addEdge('references', $id, CollectedFacts::reference('class', $type), $node->type ?? $node);
            }
            if ($types !== []) {
                $this->scope->setPropertyType($property->name->toString(), $types[0]);
            }
        }
        // `/** @var list<Command> */ private array $commands`: what a loop over it holds.
        $documented = DocblockTypes::documentedVar($node->getDocComment()?->getText() ?? '');
        $element = $documented === null ? null : DocblockTypes::elementType($documented);
        $resolved = $element === null ? null : $this->docblocks->documentedClass($element, $this->scope->namespaceScope(), $this->scope->namespaceName(), $class['name'], $class['templates']);
        if ($resolved !== null) {
            foreach ($node->props as $property) {
                $this->scope->setPropertyElement($property->name->toString(), $resolved);
            }
        }
    }

    /**
     * The Artisan command a console command's `$signature` or `$name` declares,
     * as an attribute of that property: `'orders:poll {--dry-run}'` is `orders:poll`.
     * The core reads it to resolve `artisan('orders:poll')` to the command.
     *
     * @return array<string, string>
     */
    private static function artisanCommand(Node\PropertyItem $property): array
    {
        if (!in_array($property->name->toString(), ['signature', 'name'], true) || !$property->default instanceof Node\Scalar\String_) {
            return [];
        }
        $command = preg_split('/[\s{]/', trim($property->default->value), 2)[0] ?? '';

        return $command === '' ? [] : ['artisan_command' => $command];
    }

    /**
     * Bind a closure's or arrow function's parameters by their declared
     * types, and record the classes its signature names as references of
     * the code that writes it. An untyped parameter shadows a captured
     * variable of the same name.
     */
    public function closureSignature(Expr\Closure|Expr\ArrowFunction $node): void
    {
        $source = $this->scope->currentSource();
        foreach ($node->params as $param) {
            $types = $this->scope->typeNames($param->type);
            foreach ($types as $type) {
                $this->facts->addEdge('references', $source, CollectedFacts::reference('class', $type), $param);
            }
            if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                if ($types === []) {
                    $this->variables->clear($param->var->name);
                } else {
                    $this->variables->set($param->var->name, $types[0]);
                }
            }
        }
        foreach ($this->scope->typeNames($node->returnType) as $type) {
            $this->facts->addEdge('references', $source, CollectedFacts::reference('class', $type), $node->returnType ?? $node);
        }
    }
}
