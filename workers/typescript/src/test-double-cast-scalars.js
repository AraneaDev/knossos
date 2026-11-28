/**
 * A scalar literal cast away and pinned as a member's return (GS-15 (9)):
 * `mockReturnValue('A-1' as any)`, or `'A-1' as unknown as CatalogItem`,
 * for `findBySku(): CatalogItem`. The cast silences the checker, but the
 * member still hands its callers a string where they read an object.
 *
 * Only a string, number, boolean or bigint literal (a template literal with
 * no substitution, a negated number) is judged, cast once or more. `null`
 * and `undefined` stand for "nothing found" and are never judged here, nor
 * is an object or array literal, which the pin check holds to the type as
 * written. The declared return must be one class or interface the project
 * declares, with a required property, no type argument and no `then`: a
 * union, `any`, `unknown`, a type parameter, a generic instance, a weak type
 * (every property optional), a primitive and a type from a dependency are
 * never judged.
 */

import ts from "typescript";

/** The literal kinds a cast scalar may be written as. */
function scalarLiteral(value) {
    if (
        ts.isStringLiteral(value) ||
        ts.isNoSubstitutionTemplateLiteral(value) ||
        ts.isNumericLiteral(value) ||
        ts.isBigIntLiteral(value) ||
        value.kind === ts.SyntaxKind.TrueKeyword ||
        value.kind === ts.SyntaxKind.FalseKeyword
    )
        return true;
    return (
        ts.isPrefixUnaryExpression(value) &&
        value.operator === ts.SyntaxKind.MinusToken &&
        (ts.isNumericLiteral(value.operand) ||
            ts.isBigIntLiteral(value.operand))
    );
}

/** The scalar literal under one or more casts, or undefined when the argument is no cast scalar. */
function castScalar(argument) {
    let value = argument;
    let cast = false;
    for (;;) {
        if (ts.isParenthesizedExpression(value)) value = value.expression;
        else if (
            ts.isAsExpression(value) ||
            ts.isTypeAssertionExpression(value)
        ) {
            cast = true;
            value = value.expression;
        } else break;
    }
    return cast && scalarLiteral(value) ? value : undefined;
}

/** Whether a type is one class or interface the project declares, with no type argument and a required property. */
function projectObject(checker, inProject, type) {
    if (!(type.flags & ts.TypeFlags.Object) || type.isUnionOrIntersection())
        return false;
    const symbol = type.getSymbol();
    if (
        symbol === undefined ||
        !(symbol.flags & (ts.SymbolFlags.Class | ts.SymbolFlags.Interface)) ||
        !inProject(symbol)
    )
        return false;
    if (
        type.objectFlags & ts.ObjectFlags.Reference &&
        checker.getTypeArguments(type).length > 0
    )
        return false;
    // A weak type, every property optional, takes almost anything a
    // healthy test hands it: one required property is what makes it judged.
    return (
        checker
            .getPropertiesOfType(type)
            .some((property) => !(property.flags & ts.SymbolFlags.Optional)) &&
        checker.getPropertyOfType(type, "then") === undefined
    );
}

/**
 * The verdict on a cast scalar `argument` pinned where `expected` is held
 * (the declared return, or what its promise resolves to), or null when it is
 * not this module's to judge. `declared` is `{type, typed}` as
 * `declaredReturn` reads it; `inProject(symbol)` says whether a symbol is
 * declared in the project, outside its dependencies.
 */
export function castScalarVerdict(
    checker,
    inProject,
    argument,
    expected,
    declared,
) {
    if (!declared.typed) return null;
    const literal = castScalar(argument);
    if (literal === undefined || !projectObject(checker, inProject, expected))
        return null;
    return checker.isTypeAssignableTo(
        checker.getTypeAtLocation(literal),
        expected,
    )
        ? null
        : { assignable: false, typed: true };
}
