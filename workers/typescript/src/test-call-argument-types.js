/**
 * The literals a call matcher lists that the member's declared parameter
 * types refuse, as `refused_arguments` on the matcher (GS-15 (7)):
 * `toHaveBeenCalledWith('eur', 10)` for `post(amount: number, currency:
 * string)` asserts a call the member's callers cannot make.
 *
 * Only a plain literal is judged: a string, number, boolean or bigint
 * literal, a negated number, and a template literal with no substitution.
 * `null` and `undefined` are not: production may hand on one typed `any`,
 * and the assertion then passes. An asymmetric matcher (`expect.any(Number)`),
 * a cast, a spread and any other expression are not, nor is a matcher read
 * through `.not`. The member must be declared in the project with one call
 * signature and no type parameter. A parameter is judged only when its type
 * is written, every type it names is declared in the project (a keyword type
 * is; an alias from a dependency or the standard library is not), it is no
 * rest parameter, and every part of the type is a primitive (no enum,
 * brand, `any`, `unknown` or object); a union with a part of the literal's
 * own kind (`'usd' | 'gbp'` for `'eur'`) is never judged. What is left, the
 * checker judges.
 */

import ts from "typescript";
import { declaredInProject } from "./test-double-types.js";

/** Primitive types a literal is held to, each with the kind of literal it takes. */
const KINDS = [
    [ts.TypeFlags.StringLike, "string"],
    [ts.TypeFlags.NumberLike, "number"],
    [ts.TypeFlags.BooleanLike, "boolean"],
    [ts.TypeFlags.BigIntLike, "bigint"],
    [ts.TypeFlags.Null, "null"],
    [ts.TypeFlags.Undefined | ts.TypeFlags.Void, "undefined"],
];

/**
 * The arguments of `call`, a matcher on member `name` of `owner` (a named
 * target, or null), that the member's parameter types refuse, each as
 * `{position, parameter, argument, declared}`; empty when none is or none
 * can be told. `skip` is how many leading arguments are no argument of the
 * call (the call number of `toHaveBeenNthCalledWith`).
 */
export function refusedArguments(file, call, skip, owner, name) {
    try {
        const parameters = judgedParameters(file, owner, name);
        if (parameters === null) return [];
        const refused = [];
        call.arguments.slice(skip).forEach((argument, index) => {
            const parameter = parameters[index];
            const kind = literalKind(argument);
            if (parameter === undefined || parameter === null || kind === null)
                return;
            if (kindsOf(parameter.type).has(kind)) return;
            const type = file.checker.getTypeAtLocation(argument);
            if (file.checker.isTypeAssignableTo(type, parameter.type)) return;
            refused.push({
                position: index + 1,
                parameter: parameter.name,
                argument: argument.getText(file.sourceFile),
                declared: file.checker.typeToString(parameter.type),
            });
        });
        return refused;
    } catch {
        return [];
    }
}

/**
 * The parameters of the member a matcher may be held to, in order, each
 * `{name, type}` or null where it is not judged; null when the
 * member is not the project's, has more than one signature or a type
 * parameter. A rest parameter ends the list.
 */
function judgedParameters(file, owner, name) {
    if (
        owner === null ||
        owner === undefined ||
        !declaredInProject(file.context.root, owner)
    )
        return null;
    const property = file.checker.getPropertyOfType(owner.type, name);
    if (
        property === undefined ||
        !declaredInProject(file.context.root, { symbol: property })
    )
        return null;
    const signatures = file.checker
        .getTypeOfSymbol(property)
        .getCallSignatures();
    if (
        signatures.length !== 1 ||
        (signatures[0].getTypeParameters()?.length ?? 0) > 0
    )
        return null;
    const judged = [];
    for (const symbol of signatures[0].getParameters()) {
        const declaration = symbol.valueDeclaration;
        if (declaration === undefined || !ts.isParameter(declaration))
            return judged;
        if (declaration.dotDotDotToken !== undefined) return judged;
        const type = file.checker.getTypeOfSymbol(symbol);
        judged.push(
            declaration.type === undefined ||
                !primitive(type) ||
                !namesOnlyProjectTypes(file, declaration.type)
                ? null
                : { name: symbol.getName(), type },
        );
    }
    return judged;
}

/**
 * Whether every type a written type node names is declared in the project:
 * a keyword or literal type names none; `Locale` imported from a dependency,
 * or `Capitalize<string>` from the standard library, is not the project's.
 */
function namesOnlyProjectTypes(file, node) {
    if (ts.isTypeReferenceNode(node)) {
        let symbol = file.checker.getSymbolAtLocation(node.typeName);
        if (symbol !== undefined && symbol.flags & ts.SymbolFlags.Alias)
            symbol = file.checker.getAliasedSymbol(symbol);
        if (
            symbol === undefined ||
            !declaredInProject(file.context.root, { symbol })
        )
            return false;
    }
    let inProject = true;
    ts.forEachChild(node, (child) => {
        if (inProject && ts.isTypeNode(child))
            inProject = namesOnlyProjectTypes(file, child);
    });
    return inProject;
}

/** Whether every part of a type is a primitive that is no enum. */
function primitive(type) {
    const parts = type.isUnion() ? type.types : [type];
    return parts.every(
        (part) =>
            !(part.flags & ts.TypeFlags.EnumLike) &&
            KINDS.some(([flags]) => (part.flags & flags) !== 0),
    );
}

/** The kinds of literal the parts of a primitive type take. */
function kindsOf(type) {
    const parts = type.isUnion() ? type.types : [type];
    const kinds = new Set();
    for (const part of parts)
        for (const [flags, kind] of KINDS)
            if (part.flags & flags) kinds.add(kind);
    return kinds;
}

/** The kind of a plain literal argument, or null for any other expression. */
function literalKind(argument) {
    if (
        ts.isStringLiteral(argument) ||
        ts.isNoSubstitutionTemplateLiteral(argument)
    )
        return "string";
    if (ts.isNumericLiteral(argument)) return "number";
    if (ts.isBigIntLiteral(argument)) return "bigint";
    if (
        ts.isPrefixUnaryExpression(argument) &&
        argument.operator === ts.SyntaxKind.MinusToken
    ) {
        if (ts.isNumericLiteral(argument.operand)) return "number";
        if (ts.isBigIntLiteral(argument.operand)) return "bigint";
        return null;
    }
    switch (argument.kind) {
        case ts.SyntaxKind.TrueKeyword:
        case ts.SyntaxKind.FalseKeyword:
            return "boolean";
        default:
            return null;
    }
}
