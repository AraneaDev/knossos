<?php

declare(strict_types=1);

namespace KnossosPhpScanner\TestFacts;

use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;

/**
 * The type of a value a test pins a double's member to, as far as the
 * expression itself shows it.
 *
 * One of `int`, `float`, `string`, `bool`, `null`, `array`, `class:<FQCN>`,
 * `closure` or `unknown`. The worker has no type checker, so a variable, a
 * call or anything else whose type takes inference is `unknown`, and core
 * stays silent about it.
 *
 * A class built into PHP also says what it is (`ancestors()`): the worker
 * runs PHP, so Reflection on PHP's own classes names every class and
 * interface one extends or implements (G3-10). Only an internal class the
 * worker's PHP already holds is reflected, never a project class, which is
 * neither loaded nor autoloaded.
 */
final class PinnedType
{
    public const UNKNOWN = 'unknown';

    private function __construct() {}

    /** The pinned expression's type, `unknown` when the expression alone does not show it. */
    public static function of(Expr $value): string
    {
        return match (true) {
            $value instanceof Scalar\Int_, $value instanceof Expr\Cast\Int_, $value instanceof Scalar\MagicConst\Line => 'int',
            $value instanceof Scalar\Float_, $value instanceof Expr\Cast\Double => 'float',
            $value instanceof Scalar\String_, $value instanceof Scalar\InterpolatedString, $value instanceof Scalar\MagicConst,
            $value instanceof Expr\Cast\String_, $value instanceof Expr\BinaryOp\Concat, self::isClassName($value) => 'string',
            $value instanceof Expr\Cast\Bool_, $value instanceof Expr\BooleanNot => 'bool',
            $value instanceof Expr\Array_, $value instanceof Expr\Cast\Array_ => 'array',
            $value instanceof Expr\Closure, $value instanceof Expr\ArrowFunction => 'closure',
            $value instanceof Expr\ConstFetch => self::constant($value),
            $value instanceof Expr\New_ => self::instance($value),
            $value instanceof Expr\UnaryMinus, $value instanceof Expr\UnaryPlus => self::signed($value->expr),
            default => self::UNKNOWN,
        };
    }

    /**
     * The class and constant name of a pinned `Foo::BAR` (G3-19): what an
     * enum case looks like, since the worker cannot tell it from a constant.
     * Null for anything else, `Foo::class`, `static::X` and `$class::X` included.
     *
     * @return array{class: string, name: string}|null
     */
    public static function fetched(Expr $value): ?array
    {
        if (!$value instanceof Expr\ClassConstFetch || !$value->class instanceof Name || $value->class->isSpecialClassName() || !$value->name instanceof \PhpParser\Node\Identifier || self::isClassName($value)) {
            return null;
        }

        return ['class' => $value->class->toString(), 'name' => $value->name->toString()];
    }

    /**
     * For a `class:<FQCN>` type naming a class built into PHP, the classes
     * and interfaces it extends or implements, sorted; empty for any other
     * type or class.
     *
     * @return list<string>
     */
    public static function ancestors(string $type): array
    {
        $class = str_starts_with($type, 'class:') ? substr($type, strlen('class:')) : '';
        if ($class === '' || !class_exists($class, false) || !(new \ReflectionClass($class))->isInternal()) {
            return [];
        }
        $names = [...array_values(class_parents($class, false) ?: []), ...array_values(class_implements($class, false) ?: [])];
        sort($names, SORT_STRING);

        return $names;
    }

    /** `true`, `false` and `null` in any case; any other constant's value is not in the syntax. */
    private static function constant(Expr\ConstFetch $value): string
    {
        return match (strtolower($value->name->toString())) {
            'true', 'false' => 'bool',
            'null' => 'null',
            default => self::UNKNOWN,
        };
    }

    /** `new Foo()` is a `Foo`; `new self`, `new $class` and an anonymous class name nothing to check. */
    private static function instance(Expr\New_ $value): string
    {
        if (!$value->class instanceof Name || $value->class->isSpecialClassName()) {
            return self::UNKNOWN;
        }

        return 'class:' . $value->class->toString();
    }

    /** `-3` is an int and `-1.5` a float; a sign on anything else hides its type. */
    private static function signed(Expr $operand): string
    {
        return match (true) {
            $operand instanceof Scalar\Int_ => 'int',
            $operand instanceof Scalar\Float_ => 'float',
            default => self::UNKNOWN,
        };
    }

    /** Whether the value is `Foo::class`, which is a string. */
    private static function isClassName(Expr $value): bool
    {
        return $value instanceof Expr\ClassConstFetch && $value->name instanceof \PhpParser\Node\Identifier && strtolower($value->name->toString()) === 'class';
    }
}
