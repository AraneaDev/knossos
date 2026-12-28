<?php

declare(strict_types=1);

namespace KnossosPhpScanner;

use PhpParser\Node\NullableType;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * What the methods one file declares return, as their signatures and docblocks
 * say it, for {@see ReceiverTypeInference} to read.
 */
final class DeclaredReturns
{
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

    public function __construct(
        private readonly DocblockTypes $docblocks,
        private readonly ShapeReturns $shapes,
    ) {}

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

    /** The class a method is declared to return, by its lower-cased `class::method`. */
    public function type(?string $key): ?string
    {
        return $this->returnTypes[$key ?? ''] ?? null;
    }

    /** Whether a method is declared to return `?X`. */
    public function isNullable(?string $key): bool
    {
        return isset($this->nullableReturns[$key ?? '']);
    }

    /** What the closure a method returns yields when it is called. */
    public function closureResult(?string $key): ?DocumentedClass
    {
        return $this->closureReturns[$key ?? ''] ?? null;
    }

    /** What each element of the list a method returns is. */
    public function element(?string $key): ?DocumentedClass
    {
        return $this->elementReturns[$key ?? ''] ?? null;
    }
}
