/**
 * Object literals handed to a package that is not installed.
 *
 * With the package in place its types say which of the literal's functions
 * it calls. Without it the checker has no type, yet the import still says
 * where the literal goes: `Node.create({ addCommands() {} })`, with `Node`
 * from `@tiptap/core`, is the package's to call.
 */

import ts from "typescript";

/** A package's name with or without a path in it; an alias such as `@/x` or `~/x` is none. */
const PACKAGE = /^(?:@[a-z0-9][\w.-]*\/)?[a-z0-9][\w.-]*(?:\/|$)/;

/**
 * Whether `literal` is an argument of a call into a package the checker
 * could not find, itself or as a part of the literal that is.
 *
 * @param {ts.TypeChecker} checker
 * @param {ts.ObjectLiteralExpression} literal
 * @returns {boolean}
 */
export function isHandedToAbsentPackage(checker, literal) {
    for (let held = literal; held !== undefined; held = holderOf(held)) {
        const parent = held.parent;
        if (
            (ts.isCallExpression(parent) || ts.isNewExpression(parent)) &&
            (parent.arguments ?? []).includes(held)
        )
            return isFromAbsentPackage(checker, parent.expression);
    }
    return false;
}

/** The node an expression is a part of on its way to a call: around it, or the literal whose function returns it. */
function holderOf(node) {
    const parent = node.parent;
    if (
        ts.isParenthesizedExpression(parent) ||
        ts.isPropertyAssignment(parent) ||
        ts.isObjectLiteralExpression(parent) ||
        ts.isArrayLiteralExpression(parent)
    )
        return parent;
    const fn = ts.isReturnStatement(parent)
        ? ts.findAncestor(parent, ts.isFunctionLike)
        : ts.isArrowFunction(parent) && parent.body === node
          ? parent
          : undefined;
    // Only a function that is itself a member of a literal goes along with it.
    return fn !== undefined &&
        (ts.isObjectLiteralExpression(fn.parent) ||
            ts.isPropertyAssignment(fn.parent))
        ? fn.parent
        : undefined;
}

/** Whether what is called starts at a name imported from a package the checker did not find. */
function isFromAbsentPackage(checker, callee) {
    let root = callee;
    while (
        ts.isPropertyAccessExpression(root) ||
        ts.isCallExpression(root) ||
        ts.isParenthesizedExpression(root)
    )
        root = root.expression;
    if (!ts.isIdentifier(root)) return false;
    const imported = checker
        .getSymbolAtLocation(root)
        ?.declarations?.map((declaration) =>
            ts.findAncestor(declaration, ts.isImportDeclaration),
        )
        .find((declaration) => declaration !== undefined);
    const from = imported?.moduleSpecifier;
    return (
        from !== undefined &&
        ts.isStringLiteral(from) &&
        PACKAGE.test(from.text) &&
        checker.getSymbolAtLocation(from) === undefined
    );
}
