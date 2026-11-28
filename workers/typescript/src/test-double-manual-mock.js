/**
 * A manual mock: a file under `__mocks__/` that Jest, and Vitest for a
 * module mocked without a factory, load in place of the module at the same
 * path beside that directory (`src/__mocks__/registry.ts` for
 * `src/registry.ts`). Each name it exports stands in for one the module
 * exports, so a name the module no longer has is a ghost (GS-15 (8)).
 *
 * The mock is held to a module of the project only, found as a file the
 * program holds; a mock of a package (`__mocks__/axios.ts` beside
 * `node_modules`), or of a file the program leaves out, stands for nothing
 * here. A module whose names are not all known gives no double, so its mock
 * is never judged: one that re-exports (`export *`), directly or through
 * another project module, a module outside the project or one nothing
 * resolves. `export =` leaves the module's own list open, which the core
 * reads as it does for every module double.
 */

import path from "node:path";
import ts from "typescript";
import { belowNodeModules, relativeInside } from "./project-paths.js";
import { writesCommonJs } from "./public-names.js";
import { reference } from "./typescript-fact-utils.js";

/** The directory whose files stand in for the modules beside it. */
const MOCKS_DIRECTORY = "__mocks__";

/** The files a mock's path may name, in the order a loader tries them. */
const MODULE_SUFFIXES = [
    ...[".ts", ".tsx", ".mts", ".cts"],
    ...[".js", ".jsx", ".mjs", ".cjs"],
    ...["/index.ts", "/index.tsx", "/index.js"],
];

/** Re-exports followed at most, through the project's own modules. */
const MAX_REEXPORTS = 64;

/**
 * The double a manual mock is: `{specifier, edge, members}`, the specifier
 * from the mock to the module it replaces, the module's node, and each name
 * the mock itself exports; null for a file that is no manual mock of a
 * module whose names are all known.
 */
export function manualMock(sourceFile, checker, context) {
    const segments = context.relative.split("/");
    const at = segments.lastIndexOf(MOCKS_DIRECTORY);
    // Jest loads `<dir>/__mocks__/<name>` for a user module: a file nested
    // deeper is a helper (or a scoped package's mock), never judged.
    if (at < 0 || at !== segments.length - 2) return null;
    const rest = segments.slice(at + 1).join("/");
    const stem = rest.replace(/\.[^./]+$/, "");
    let specifier = path.posix.relative(
        path.posix.dirname(context.relative),
        [...segments.slice(0, at), stem].join("/"),
    );
    if (!specifier.startsWith(".")) specifier = `./${specifier}`;
    const real = context.sourceFileNamed(specifier, MODULE_SUFFIXES);
    if (real?.statements === undefined || real === sourceFile) return null;
    const relative = relativeInside(context.root, real.fileName);
    if (
        relative === null ||
        belowNodeModules(relative) ||
        !namesKnown(checker, context, real)
    )
        return null;
    const exported = checker.getSymbolAtLocation(sourceFile);
    // A CommonJS mock, or one that hands back a single object (`export =`),
    // names no export its own syntax states for certain.
    if (exported === undefined || writesCommonJs(sourceFile)) return null;
    const symbols = checker.getExportsOfModule(exported);
    if (
        symbols.some((symbol) => symbol.getName() === "export=") ||
        sourceFile.statements.some(
            (statement) =>
                ts.isExportAssignment(statement) && statement.isExportEquals,
        )
    )
        return null;
    const members = [];
    for (const symbol of symbols) {
        const declaration = symbol.declarations?.[0];
        // A name the mock re-exports from elsewhere is that module's, not one
        // it stands in with; a `__` name is a test-only helper (Jest's
        // `__setMockFiles`), and a type stands in for no value.
        if (
            declaration === undefined ||
            declaration.getSourceFile() !== sourceFile ||
            reexports(checker, symbol, declaration, sourceFile) ||
            symbol.getName().startsWith("__") ||
            !isValue(checker, symbol, declaration)
        )
            continue;
        members.push({
            name: symbol.getName(),
            nameNode: declaration.name ?? declaration,
            // The file is the module's factory written out: each export a key of it.
            api: "mockFactoryKey",
            pins: [],
        });
    }
    return {
        specifier,
        edge: reference("module", relative),
        members,
    };
}

/**
 * Whether every name a module exports is known: each `export *` it holds,
 * and each of the modules those reach, resolves to a module of the project.
 * Every file read is attributed to the mock, so a change to it rescans it.
 */
function namesKnown(checker, context, module) {
    const seen = new Set();
    const pending = [module];
    while (pending.length > 0) {
        const file = pending.pop();
        if (seen.has(file.fileName)) continue;
        if (seen.size >= MAX_REEXPORTS) return false;
        seen.add(file.fileName);
        context.project.sourceFileAt?.(file.fileName);
        for (const statement of file.statements) {
            if (
                !ts.isExportDeclaration(statement) ||
                statement.exportClause !== undefined ||
                statement.moduleSpecifier === undefined
            )
                continue;
            const target = checker
                .getSymbolAtLocation(statement.moduleSpecifier)
                ?.declarations?.find((item) => ts.isSourceFile(item));
            const relative =
                target === undefined
                    ? null
                    : relativeInside(context.root, target.fileName);
            if (
                relative === null ||
                belowNodeModules(relative) ||
                target.isDeclarationFile
            )
                return false;
            pending.push(target);
        }
    }
    return true;
}

/**
 * Whether the mock's export hands on another module's name: one exported
 * from a module (`export { d as leaf } from '../leaf'`, `export * as tree
 * from '../leaf'`), or a name imported and exported again (`export { e }`),
 * including one nothing resolves. A local name exported under another
 * (`export { kept as stays }`) is the mock's own.
 */
function reexports(checker, symbol, declaration, sourceFile) {
    if (ts.isNamespaceExport(declaration)) return true;
    if (!ts.isExportSpecifier(declaration)) return false;
    if (declaration.parent.parent.moduleSpecifier !== undefined) return true;
    const target = checker.getAliasedSymbol(symbol);
    return !(target.declarations ?? []).some(
        (item) => item.getSourceFile() === sourceFile,
    );
}

/** Whether an exported symbol is a value at run time, not only a type. */
function isValue(checker, symbol, declaration) {
    if (
        ts.isExportSpecifier(declaration) &&
        (declaration.isTypeOnly || declaration.parent.parent.isTypeOnly)
    )
        return false;
    const target =
        symbol.flags & ts.SymbolFlags.Alias
            ? checker.getAliasedSymbol(symbol)
            : symbol;
    return (target.flags & ts.SymbolFlags.Value) !== 0;
}
