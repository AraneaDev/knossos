/**
 * The JavaScript a declaration file describes, when it sits beside it.
 *
 * `import { plugin } from "./plugin.js"` with a `plugin.d.ts` beside
 * `plugin.js` resolves to the declaration file: the compiler reads types
 * first. What runs is `plugin.js`, so a call or import read off the
 * declaration file is a use of the implementation. Without this, a config
 * file's call to a plugin it imports landed on a declaration, which is never
 * dead code, and the plugin itself read as unreferenced.
 */

import ts from "typescript";

/** `x.d.ts` describes `x.js`, `x.d.mts` describes `x.mjs`, `x.d.cts` `x.cjs`. */
const IMPLEMENTED_BY = [
    [".d.ts", ".js"],
    [".d.mts", ".mjs"],
    [".d.cts", ".cjs"],
];

/**
 * The source file of the program that `declarationFile` describes, or null
 * when there is none beside it or the program does not hold it.
 *
 * @param {ts.SourceFile} declarationFile
 * @param {(fileName: string) => ts.SourceFile | undefined} sourceFileAt
 */
export function implementationOf(declarationFile, sourceFileAt) {
    if (!declarationFile.isDeclarationFile || sourceFileAt === undefined)
        return null;
    const fileName = declarationFile.fileName;
    const pair = IMPLEMENTED_BY.find(([suffix]) => fileName.endsWith(suffix));
    if (pair === undefined) return null;
    const implementation = sourceFileAt(
        fileName.slice(0, -pair[0].length) + pair[1],
    );
    return implementation !== undefined && !implementation.isDeclarationFile
        ? implementation
        : null;
}

/**
 * The symbol of the implementation that stands where `declaration` stands in
 * its declaration file: the export by the same name, or a member of one.
 * Null when the declaration is not an export (or a member of one) or the
 * implementation has nothing by that name.
 *
 * @param {ts.TypeChecker} checker
 * @param {ts.Declaration} declaration
 * @param {ts.SourceFile} implementation
 */
export function implementationSymbol(checker, declaration, implementation) {
    const path = exportPath(checker, declaration);
    const module = checker.getSymbolAtLocation(implementation);
    if (path === null || module === undefined) return null;
    const [exported, member] = path;
    let symbol = checker
        .getExportsOfModule(module)
        .find((item) => item.escapedName === exported);
    if (symbol === undefined) return null;
    if (symbol.flags & ts.SymbolFlags.Alias)
        symbol = checker.getAliasedSymbol(symbol);
    if (member === undefined) return symbol;
    return symbol.members?.get(member) ?? symbol.exports?.get(member) ?? null;
}

/**
 * The export name of `declaration` in its declaration file, and the member
 * name when it is a member of an exported class: `["Stamp", "write"]`.
 */
function exportPath(checker, declaration) {
    const owner = memberOwner(declaration);
    const exported = owner ?? declaration;
    const module = checker.getSymbolAtLocation(exported.getSourceFile());
    const local = checker.getSymbolAtLocation(exported.name ?? exported);
    if (module === undefined || local === undefined) return null;
    const name = checker
        .getExportsOfModule(module)
        .find(
            (item) =>
                item === local ||
                (item.flags & ts.SymbolFlags.Alias &&
                    checker.getAliasedSymbol(item) === local),
        )?.escapedName;
    if (name === undefined) return null;
    if (owner === null) return [name];
    const member = declaration.name;
    return member !== undefined && ts.isIdentifier(member)
        ? [name, member.escapedText]
        : null;
}

/** The class a member is declared in, or null for anything else. */
function memberOwner(declaration) {
    const parent = declaration.parent;
    return parent !== undefined &&
        ts.isClassDeclaration(parent) &&
        declaration !== parent
        ? parent
        : null;
}

/**
 * The implementation's export an imported name stands for, when its import
 * resolved to a declaration file that does not declare it.
 *
 * A `.d.ts` often types only what TypeScript callers use: a
 * `build-inputs-hash.d.ts` declares the digest a spec calls, and the plugin
 * `vite.config.js` registers is in the `.js` alone. The checker then knows no
 * symbol for the call, so this reads the name the import asks for out of the
 * implementation beside the declaration file.
 *
 * @param {ts.TypeChecker} checker
 * @param {ts.Node} location the identifier the import bound
 * @param {(fileName: string) => ts.SourceFile | undefined} sourceFileAt
 */
export function importedImplementation(checker, location, sourceFileAt) {
    if (!ts.isIdentifier(location)) return null;
    const alias = checker.getSymbolAtLocation(location);
    if (alias === undefined || !(alias.flags & ts.SymbolFlags.Alias))
        return null;
    const resolved = checker.getAliasedSymbol(alias);
    if (resolved.declarations?.length) return null;
    const binding = alias.declarations?.[0];
    const imported = importedName(binding);
    if (imported === null) return null;
    const module = checker.getSymbolAtLocation(imported.specifier);
    const declarationFile = module?.declarations?.find(ts.isSourceFile);
    const implementation =
        declarationFile === undefined
            ? null
            : implementationOf(declarationFile, sourceFileAt);
    const exports =
        implementation === null
            ? undefined
            : checker.getSymbolAtLocation(implementation);
    if (exports === undefined) return null;
    const symbol = checker
        .getExportsOfModule(exports)
        .find((item) => item.escapedName === imported.name);
    if (symbol === undefined) return null;
    return symbol.flags & ts.SymbolFlags.Alias
        ? checker.getAliasedSymbol(symbol)
        : symbol;
}

/** The export an import binding asks for, and the module specifier it asks. */
function importedName(binding) {
    if (binding === undefined) return null;
    if (ts.isImportSpecifier(binding)) {
        const name = (binding.propertyName ?? binding.name).text;
        return {
            name,
            specifier: binding.parent.parent.parent.moduleSpecifier,
        };
    }
    if (ts.isImportClause(binding) && binding.name !== undefined)
        return { name: "default", specifier: binding.parent.moduleSpecifier };
    return null;
}
