/**
 * Object literals handed to a package that is not installed.
 *
 * With the package in place its types say which of the literal's functions
 * it calls. Without it the checker has no type, yet the import still says
 * where the literal goes: `Node.create({ addCommands() {} })`, with `Node`
 * from `@tiptap/core`, is the package's to call. Only a name a package.json
 * depends on is such a package: an import that merely does not resolve may
 * be the project's own.
 */

import ts from "typescript";
import fs from "node:fs";
import path from "node:path";
import { relativeInside } from "./project-paths.js";
import { isExpressionWrapper } from "./typescript-fact-utils.js";

/** Packages that hand the functions back: the project's own templates and components call them, so its references decide. */
const HANDS_BACK = new Set(["vue", "pinia", "vuex"]);

/** A version that names a place in the project instead of a release. */
const LOCAL_VERSION = /^(?:workspace|file|link|portal):/;

const DEPENDENCY_FIELDS = [
    "dependencies",
    "devDependencies",
    "peerDependencies",
    "optionalDependencies",
];

/** The packages from elsewhere each directory's files may import, for the program a checker belongs to. */
const declaredByProgram = new WeakMap();

/**
 * Whether `literal` is an argument of a call into a package the checker
 * could not find, itself or as a part of the literal that is.
 *
 * @param {{checker: ts.TypeChecker, root: string}} context
 * @param {ts.ObjectLiteralExpression} literal
 * @returns {boolean}
 */
export function isHandedToAbsentPackage(context, literal) {
    for (let held = literal; held !== undefined; held = holderOf(held)) {
        const parent = held.parent;
        if (
            (ts.isCallExpression(parent) || ts.isNewExpression(parent)) &&
            (parent.arguments ?? []).includes(held)
        )
            return isFromAbsentPackage(context, parent.expression);
    }
    return false;
}

/** Syntax around a value that is not a value of its own: a wrapper or a `!`. */
const isAround = (node) =>
    isExpressionWrapper(node) || ts.isNonNullExpression(node);

/** The node an expression is a part of on its way to a call: around it, or the literal whose function returns it. */
function holderOf(node) {
    const parent = node.parent;
    if (
        isAround(parent) ||
        ts.isPropertyAssignment(parent) ||
        ts.isSpreadAssignment(parent) ||
        ts.isObjectLiteralExpression(parent) ||
        ts.isArrayLiteralExpression(parent) ||
        (ts.isConditionalExpression(parent) && parent.condition !== node)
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
function isFromAbsentPackage(context, callee) {
    let root = callee;
    while (
        ts.isPropertyAccessExpression(root) ||
        ts.isElementAccessExpression(root) ||
        ts.isCallExpression(root) ||
        isAround(root)
    )
        root = root.expression;
    if (!ts.isIdentifier(root)) return false;
    const imported = context.checker
        .getSymbolAtLocation(root)
        ?.declarations?.map((declaration) =>
            ts.findAncestor(declaration, ts.isImportDeclaration),
        )
        .find((declaration) => declaration !== undefined);
    const from = imported?.moduleSpecifier;
    if (
        from === undefined ||
        !ts.isStringLiteral(from) ||
        context.checker.getSymbolAtLocation(from) !== undefined
    )
        return false;
    const name = from.text
        .split("/")
        .slice(0, from.text.startsWith("@") ? 2 : 1)
        .join("/");
    if (HANDS_BACK.has(name)) return false;
    const { outside, own } = packagesFor(
        context,
        path.dirname(callee.getSourceFile().fileName),
    );
    if (own.has(name)) return false;
    if (outside.has(name)) return true;
    // `@tiptap/core` comes along with `@tiptap/react`: a scope the project
    // depends on is its publisher's, unless a package of the project is in it.
    const scope = scopeOf(name);
    const inScope = (other) => scopeOf(other) === scope;
    return (
        scope !== null && [...outside].some(inScope) && ![...own].some(inScope)
    );
}

/** The scope a package name carries (`@tiptap`), or null. */
const scopeOf = (name) => (name.startsWith("@") ? name.split("/")[0] : null);

/**
 * The packages a package.json at or above `directory`, inside the root,
 * depends on: those from `outside`, and the project's `own`.
 */
function packagesFor({ checker, root }, directory) {
    let known = declaredByProgram.get(checker);
    if (known === undefined)
        declaredByProgram.set(checker, (known = new Map()));
    let found = known.get(directory);
    if (found !== undefined) return found;
    const outside = new Set();
    const own = new Set();
    let current = directory;
    while (relativeInside(root, current) !== null) {
        const manifest = manifestIn(current);
        for (const field of DEPENDENCY_FIELDS)
            for (const [name, version] of Object.entries(
                manifest?.[field] ?? {},
            ))
                (LOCAL_VERSION.test(String(version)) ? own : outside).add(name);
        if (typeof manifest?.name === "string") own.add(manifest.name);
        for (const name of workspaceNames(current, manifest)) own.add(name);
        const parent = path.dirname(current);
        if (parent === current) break;
        current = parent;
    }
    found = { outside, own };
    known.set(directory, found);
    return found;
}

/** The names of the packages a manifest's `workspaces` hold; a pattern's last `*` stands for each folder there. */
function workspaceNames(directory, manifest) {
    const patterns = Array.isArray(manifest?.workspaces)
        ? manifest.workspaces
        : (manifest?.workspaces?.packages ?? []);
    return (Array.isArray(patterns) ? patterns : [])
        .filter((pattern) => typeof pattern === "string")
        .flatMap((pattern) => {
            const folder = path.join(directory, pattern.replace(/\/\*+$/, ""));
            return /\/\*+$/.test(pattern) ? foldersIn(folder) : [folder];
        })
        .map((folder) => manifestIn(folder)?.name)
        .filter((name) => typeof name === "string");
}

function foldersIn(directory) {
    try {
        return fs
            .readdirSync(directory, { withFileTypes: true })
            .filter((entry) => entry.isDirectory())
            .map((entry) => path.join(directory, entry.name));
    } catch {
        return [];
    }
}

/** The package.json in `directory`, which the core hashes into the cache key; null when absent or unreadable. */
function manifestIn(directory) {
    try {
        return JSON.parse(
            fs.readFileSync(path.join(directory, "package.json"), "utf8"),
        );
    } catch {
        return null;
    }
}
