<?php

declare(strict_types=1);

namespace KnossosPhpScanner;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;

/**
 * Where {@see FactCollector}'s traversal is: the namespace, the enclosing classes and
 * callables, and the property types each class declares. A fact is attributed to the
 * innermost of them, and a class name written in code is resolved against them.
 */
final class DeclarationScope
{
    use ResolvesClassName;

    /** @var list<array{id: string, name: string, parent: ?string, interfaces: list<string>, properties: array<string, string>, templates: list<string>, elements?: array<string, DocumentedClass>}> */
    private array $classes = [];

    /** @var list<array{id: string}> */
    private array $callables = [];

    /** The namespace block the traversal is in: its node id, 0 for a file without one. */
    private int $namespaceScope = 0;

    /** The name of that namespace, empty outside one, which a docblock's unqualified class name is read in. */
    private string $namespaceName = '';

    public function __construct(private readonly CollectedFacts $facts) {}

    /** Enter a namespace block. */
    public function enterNamespace(Stmt\Namespace_ $node): void
    {
        $this->namespaceScope = spl_object_id($node);
        $this->namespaceName = $node->name?->toString() ?? '';
    }

    /** The namespace block the traversal is in: its node id, 0 for a file without one. */
    public function namespaceScope(): int
    {
        return $this->namespaceScope;
    }

    /** The name of the namespace the traversal is in, empty outside one. */
    public function namespaceName(): string
    {
        return $this->namespaceName;
    }

    /**
     * Enter a class-like declaration, with no property types known yet, and
     * the `@template` parameters its docblock declares.
     *
     * @param list<string> $interfaces
     * @param list<string> $templates
     */
    public function enterClass(string $id, string $name, ?string $parent, array $interfaces, array $templates = []): void
    {
        $this->classes[] = ['id' => $id, 'name' => $name, 'parent' => $parent, 'interfaces' => $interfaces, 'properties' => [], 'templates' => $templates];
    }

    /** Leave the innermost class-like declaration. */
    public function leaveClass(): void
    {
        array_pop($this->classes);
    }

    /** Enter a method or function, whose id then sources the facts inside it. */
    public function enterCallable(string $id): void
    {
        $this->callables[] = ['id' => $id];
    }

    /** Leave the innermost method or function. */
    public function leaveCallable(): void
    {
        array_pop($this->callables);
    }

    /**
     * The innermost enclosing class-like declaration, or null at file scope.
     *
     * @return array{id: string, name: string, parent: ?string, interfaces: list<string>, properties: array<string, string>, templates: list<string>, elements?: array<string, DocumentedClass>}|null
     */
    public function currentClass(): ?array
    {
        return $this->classes === [] ? null : $this->classes[array_key_last($this->classes)];
    }

    /** The innermost enclosing method or function id, used as an edge source. */
    public function currentCallableId(): ?string
    {
        return $this->callables === [] ? null : $this->callables[array_key_last($this->callables)]['id'];
    }

    /**
     * The node a fact should be attributed to: the callable, else the class, else the file itself.
     *
     * PHP has no module scope, so a procedural script — an entry point, a route
     * file, a tools script — makes its calls from file scope, where neither a
     * callable nor a class encloses them. Attributing those to nothing dropped
     * them outright, leaving anything reached only from a script body with no
     * inbound edge and reading as dead code.
     */
    public function currentSource(): string
    {
        return $this->currentCallableId() ?? ($this->currentClass()['id'] ?? $this->facts->moduleId());
    }

    /** Remember a property's declared type for resolving calls on `$this->x`. */
    public function setPropertyType(string $property, string $type): void
    {
        if ($this->classes !== []) {
            $this->classes[array_key_last($this->classes)]['properties'][$property] = $type;
        }
    }

    /** Remember the class a property's documented array type holds, for a loop over it. */
    public function setPropertyElement(string $property, DocumentedClass $class): void
    {
        if ($this->classes !== []) {
            $this->classes[array_key_last($this->classes)]['elements'][$property] = $class;
        }
    }

    /** The tracked type for a property, or null when it was never declared. */
    public function propertyType(string $property): ?string
    {
        return $this->classes === []
            ? null
            : ($this->classes[array_key_last($this->classes)]['properties'][$property] ?? null);
    }

    /**
     * Fully-qualified name, honouring the parser's resolved name attribute when
     * present, with `self`, `static` and `parent` read against the current
     * class; see {@see ResolvesClassName::resolvedClassNameIn()}.
     */
    public function resolvedClassName(Name $name): string
    {
        return $this->resolvedClassNameIn($name, $this->currentClass());
    }

    /**
     * Flatten a type declaration to class names, walking union, intersection, and nullable forms.
     *
     * @return list<string>
     */
    public function typeNames(?Node $type): array
    {
        if ($type instanceof Name) {
            return [$this->resolvedClassName($type)];
        }
        if ($type instanceof Node\NullableType) {
            return $this->typeNames($type->type);
        }
        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            $types = [];
            foreach ($type->types as $inner) {
                $types = array_merge($types, $this->typeNames($inner));
            }
            return array_values(array_unique($types));
        }

        return [];
    }
}
