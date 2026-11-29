<?php

declare(strict_types=1);

namespace KnossosPhpScanner\TestFacts;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * The namespaced classes a file names, read from its resolved syntax tree:
 * a `use`, a same-namespace name and a fully qualified one alike, since
 * `NameResolver` has replaced each with its fully qualified name.
 *
 * A name counts in class position only: `new`, `::class` and other class
 * constants, a static call or property, `instanceof`, `catch`, a parameter,
 * return or property type, and `extends` or `implements`. A function or
 * constant name is no class, and a global class such as `\RuntimeException`
 * has no namespace and is skipped, as is `self`, `static` or `parent`.
 */
final class TestFileClassNames
{
    private function __construct() {}

    /**
     * Each namespaced class named in class position, with the line it is named on, in file order.
     *
     * @param list<Node> $ast the file's syntax tree, its names resolved
     * @return list<array{string, int}>
     */
    public static function inClassPosition(array $ast): array
    {
        $classes = [];
        foreach ((new NodeFinder())->find($ast, static fn(Node $node): bool => true) as $node) {
            foreach (self::classSlots($node) as $slot) {
                foreach (self::typeNames($slot) as $name) {
                    if ($name instanceof Name\FullyQualified && str_contains($name->toString(), '\\')) {
                        $classes[] = [$name->toString(), $name->getStartLine()];
                    }
                }
            }
        }

        return $classes;
    }

    /**
     * Every resolved qualified name in the file, in any position: what tells
     * a namespace import, used as the first part of longer names, from a class.
     *
     * @param list<Node> $ast the file's syntax tree, its names resolved
     * @return list<string>
     */
    public static function qualified(array $ast): array
    {
        return array_map(static fn(Node $name): string => $name instanceof Name ? $name->toString() : '', (new NodeFinder())->findInstanceOf($ast, Name\FullyQualified::class));
    }

    /**
     * The sub-nodes of one node that hold a class name or a type.
     *
     * @return list<Node|null>
     */
    private static function classSlots(Node $node): array
    {
        return match (true) {
            $node instanceof Expr\New_, $node instanceof Expr\ClassConstFetch, $node instanceof Expr\StaticCall,
            $node instanceof Expr\StaticPropertyFetch, $node instanceof Expr\Instanceof_ => [$node->class],
            $node instanceof Stmt\Catch_ => $node->types,
            $node instanceof Node\Param, $node instanceof Stmt\Property => [$node->type],
            $node instanceof Node\FunctionLike => [$node->getReturnType()],
            $node instanceof Stmt\Class_ => [$node->extends, ...$node->implements],
            $node instanceof Stmt\Interface_ => $node->extends,
            $node instanceof Stmt\Enum_ => $node->implements,
            default => [],
        };
    }

    /**
     * The names a class slot holds, a nullable, union or intersection type opened to its members.
     *
     * @return list<Node>
     */
    private static function typeNames(?Node $slot): array
    {
        if ($slot instanceof Node\NullableType) {
            return self::typeNames($slot->type);
        }
        if ($slot instanceof Node\UnionType || $slot instanceof Node\IntersectionType) {
            return array_merge(...array_map(self::typeNames(...), $slot->types));
        }

        return $slot === null ? [] : [$slot];
    }
}
