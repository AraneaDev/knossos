<?php

declare(strict_types=1);

namespace KnossosPhpScanner;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;

/**
 * How PHP spells an optional value: a `?Reader` return type, or a ternary
 * with a null branch (`$k === null ? null : Readers::json($k)`). Either holds
 * the one class it names, or nothing to call a method on.
 */
final class OptionalValue
{
    /** Whether an expression is the `null` literal. */
    public static function isNull(Expr $expression): bool
    {
        return $expression instanceof Expr\ConstFetch && strtolower($expression->name->toString()) === 'null';
    }

    /**
     * The branch a ternary yields when it does not yield null, for a ternary
     * with exactly one null branch. Any other expression is itself.
     */
    public static function withoutNull(Expr $expression): Expr
    {
        if (!$expression instanceof Expr\Ternary || $expression->if === null || self::isNull($expression->if) === self::isNull($expression->else)) {
            return $expression;
        }

        return self::isNull($expression->if) ? $expression->else : $expression->if;
    }

    /** The one class a declared type names, `Reader` or `?Reader`; null for a union, an intersection or a builtin. */
    public static function namedType(?Node $type): ?Name
    {
        $type = $type instanceof Node\NullableType ? $type->type : $type;

        return $type instanceof Name ? $type : null;
    }
}
