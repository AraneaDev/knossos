/**
 * The complete list of names a module exports or a class or interface offers,
 * read through the checker, for the core to judge a test double against.
 *
 * A list is only worth sending when it is complete, so each reader also says
 * when it could not be: an `export *` from a module the program cannot
 * resolve, an `export =`, a base type the checker could not read, or an index
 * signature that makes any name a member. An over-long list is not sent.
 */

import ts from "typescript";

/** Names listed at most; a longer list is left out and the core stays silent. */
export const MAX_NAMES = 1000;

/** @returns {string[]} the names, sorted and without repeats */
function sorted(names) {
    return [...new Set(names)].sort();
}

/** The JavaScript files a module may be CommonJS in. */
const SCRIPT_FILE = /\.[cm]?jsx?$/i;

/**
 * Whether a JavaScript file writes CommonJS exports: `module.exports`, or
 * `exports` read as a value (`exports.x = 1`, `exports[name] = f`,
 * `Object.defineProperty(exports, ...)`). Their names may be built at run
 * time, so none is read with certainty.
 */
export function writesCommonJs(sourceFile) {
    if (!SCRIPT_FILE.test(sourceFile.fileName)) return false;
    let found = false;
    const visit = (node) => {
        if (found) return;
        if (ts.isIdentifier(node) && node.text === "exports") {
            const parent = node.parent;
            const named =
                parent !== undefined &&
                (ts.isPropertyAccessExpression(parent) ||
                    ts.isPropertyAssignment(parent) ||
                    ts.isPropertyDeclaration(parent) ||
                    ts.isMethodDeclaration(parent)) &&
                parent.name === node;
            if (
                !named ||
                (ts.isPropertyAccessExpression(parent) &&
                    ts.isIdentifier(parent.expression) &&
                    parent.expression.text === "module")
            ) {
                found = true;
                return;
            }
        }
        ts.forEachChild(node, visit);
    };
    visit(sourceFile);
    return found;
}

/**
 * Every name a module exports: declarations, `export const`, aliases,
 * `export default` (as "default") and what `export *` re-exports. A
 * CommonJS file's list is open (`writesCommonJs`).
 *
 * @returns {{exports: string[], open: boolean} | null} null when the file is
 *   not an ES module, or lists too many names
 */
export function moduleExports(checker, sourceFile) {
    const symbol = checker.getSymbolAtLocation(sourceFile);
    if (symbol === undefined) return null;
    let open = writesCommonJs(sourceFile);
    for (const statement of sourceFile.statements) {
        if (ts.isExportAssignment(statement) && statement.isExportEquals) {
            open = true;
        } else if (
            ts.isExportDeclaration(statement) &&
            statement.exportClause === undefined &&
            statement.moduleSpecifier !== undefined &&
            checker.getSymbolAtLocation(statement.moduleSpecifier) === undefined
        ) {
            open = true;
        }
    }
    const names = sorted(
        checker
            .getExportsOfModule(symbol)
            .map((exported) => exported.name)
            .filter((name) => name !== "export="),
    );
    return names.length > MAX_NAMES ? null : { exports: names, open };
}

/** Whether a heritage clause's type is one the checker could not read. */
function unreadableHeritage(checker, node) {
    return (node.heritageClauses ?? []).some((clause) =>
        clause.types.some(
            (type) =>
                (checker.getTypeAtLocation(type.expression).flags &
                    ts.TypeFlags.Any) !==
                0,
        ),
    );
}

/** Whether a property is an ECMAScript private member (`#name`), not one named by the string `'#name'`. */
function isPrivateIdentifier(property) {
    const name = property.valueDeclaration?.name;
    return name !== undefined && ts.isPrivateIdentifier(name);
}

/**
 * Every name a class or interface declares or inherits, on its instances and,
 * for a class, on the constructor (static members), and of those the
 * ECMAScript private members (`#name`): a member named by the string
 * `'#name'` is spelled the same and is public.
 *
 * @returns {{members: string[], privates: string[], open: boolean} | null}
 *   null when the declaration has no symbol, or lists too many names
 */
export function typeMembers(checker, node) {
    const symbol =
        node.name === undefined
            ? undefined
            : checker.getSymbolAtLocation(node.name);
    if (symbol === undefined) return null;
    const instance = checker.getDeclaredTypeOfSymbol(symbol);
    const properties = [...checker.getPropertiesOfType(instance)];
    let open =
        checker.getIndexInfosOfType(instance).length > 0 ||
        unreadableHeritage(checker, node) ||
        checker
            .getBaseTypes(instance)
            .some((base) => (base.flags & ts.TypeFlags.Any) !== 0);
    if (ts.isClassDeclaration(node)) {
        const constructorType = checker.getTypeOfSymbolAtLocation(symbol, node);
        for (const property of checker.getPropertiesOfType(constructorType)) {
            if (property.name !== "prototype") properties.push(property);
        }
        open = open || checker.getIndexInfosOfType(constructorType).length > 0;
    }
    const list = sorted(properties.map((p) => p.name));
    if (list.length > MAX_NAMES) return null;
    return {
        members: list,
        privates: sorted(
            properties.filter(isPrivateIdentifier).map((p) => p.name),
        ),
        open,
    };
}

/** The `exports` attributes of a module node: none for a file that lists none. */
export function exportAttributes(checker, sourceFile) {
    const listed = moduleExports(checker, sourceFile);
    if (listed === null) return {};
    return {
        exports: listed.exports,
        ...(listed.open ? { exports_open: true } : {}),
    };
}

/**
 * The `member_names` attributes of a class or interface node, with
 * `private_names` when some of them are `#private`; none for another
 * declaration.
 */
export function memberAttributes(checker, node) {
    if (
        checker === undefined ||
        !(ts.isClassDeclaration(node) || ts.isInterfaceDeclaration(node))
    ) {
        return {};
    }
    const listed = typeMembers(checker, node);
    if (listed === null) return {};
    return {
        member_names: listed.members,
        ...(listed.privates.length > 0
            ? { private_names: listed.privates }
            : {}),
        ...(listed.open ? { member_names_open: true } : {}),
    };
}
