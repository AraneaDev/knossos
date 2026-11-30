/**
 * Which module an import, export, `require` or path names.
 *
 * The collector hands it each import and export of its file, and its
 * enrichers ask it what a specifier names: a module of the project, a
 * package or nothing. It emits the `imports` and `re_exports` edges of the
 * file's module through its context, the file's collector.
 */

import path from "node:path";
import ts from "typescript";
import { importIsTypeOnly, unalias } from "./declaration-kinds.js";
import { moduleAttributes } from "./module-entry.js";
import { nodeBuiltinPackage } from "./node-builtins.js";
import {
    allowedCompilerPath,
    belowNodeModules,
    normalize,
    relativeInside,
} from "./project-paths.js";
import { REQUIRE_SUFFIXES, TYPESCRIPT_SOURCES } from "./syntax-predicates.js";
import { reference } from "./typescript-fact-utils.js";

export class ModuleTargets {
    /**
     * @param {import("./language-fact-collector.js").TypeScriptLanguageFactCollector} context
     *     The file's collector, whose checker, nodes and edges these are.
     */
    constructor(context) {
        this.context = context;
    }

    /** Adds the node of the file's own module. */
    initialize() {
        this.context.addNode(
            this.context.moduleId,
            "module",
            this.context.relative,
            path.basename(this.context.relative),
            this.context.sourceFile,
            moduleAttributes(this.context.sourceFile, this.context.checker),
        );
    }

    importDeclaration(node) {
        if (!ts.isStringLiteral(node.moduleSpecifier)) return;
        this.context.nest.importDeclaration(node);
        const target = this.moduleTarget(
            node.moduleSpecifier.text,
            node.moduleSpecifier,
        );
        if (target === null) return;
        this.context.addEdge("imports", this.context.moduleId, target, node, {
            type_only: importIsTypeOnly(node.importClause),
        });
    }

    exportDeclaration(node) {
        if (!node.moduleSpecifier || !ts.isStringLiteral(node.moduleSpecifier))
            return;
        const target = this.moduleTarget(
            node.moduleSpecifier.text,
            node.moduleSpecifier,
        );
        if (target !== null)
            this.context.addEdge(
                "re_exports",
                this.context.moduleId,
                target,
                node,
                {
                    type_only: node.isTypeOnly,
                    // What the re-export passes on under the source's own names;
                    // absent for `export *`, which passes on everything.
                    ...(node.exportClause &&
                    ts.isNamedExports(node.exportClause)
                        ? {
                              names: node.exportClause.elements.map(
                                  (element) =>
                                      (element.propertyName ?? element.name)
                                          .text,
                              ),
                          }
                        : {}),
                },
            );
    }

    importEquals(node) {
        if (
            ts.isExternalModuleReference(node.moduleReference) &&
            ts.isStringLiteral(node.moduleReference.expression)
        ) {
            const target = this.moduleTarget(
                node.moduleReference.expression.text,
                node.moduleReference.expression,
            );
            if (target !== null)
                this.context.addEdge(
                    "imports",
                    this.context.moduleId,
                    target,
                    node,
                    {
                        type_only: node.isTypeOnly,
                    },
                );
        }
    }

    /**
     * The `imports` edge of an `import('x')` or `require('x')` whose one
     * argument is a string literal, carrying `attributes`.
     */
    literalModuleImport(node, attributes) {
        const specifier = node.arguments[0];
        const target = this.moduleTarget(specifier.text, specifier);
        if (target !== null)
            this.context.addEdge(
                "imports",
                this.context.currentSource() ?? this.context.moduleId,
                target,
                node,
                attributes,
            );
    }

    /**
     * The program's file a relative `require('./local')` names.
     *
     * The compiler binds a `require` argument to its module only in a
     * JavaScript file; in TypeScript it is a string. Each candidate is tried
     * in the order Node loads it, so `require('./x')` beside both `x.js` and
     * `x.ts` means the `.js`. A specifier that names a JavaScript extension
     * is the exception, as it is for the compiler (NodeNext and bundler
     * resolution): `./x.js` is `x.ts` or `x.tsx` when one exists, then
     * `x.js` itself. Module mocks reach their target through this too.
     */
    requiredSourceFile(location) {
        if (
            !ts.isStringLiteralLike(location) ||
            !/^\.\.?(\/|$)/.test(location.text)
        )
            return undefined;
        const extension = path.extname(location.text);
        const stem = location.text.slice(0, -extension.length || undefined);
        for (const source of TYPESCRIPT_SOURCES[extension] ?? []) {
            const file = this.sourceFileNamed(stem + source, [""]);
            if (file !== undefined) return file;
        }
        return this.sourceFileNamed(location.text);
    }

    /**
     * The program's file, or a file in the project, a path from this file
     * names, tried with each suffix in the order Node loads them, or with
     * the ones a caller gives (`[""]` for the exact name only).
     */
    sourceFileNamed(specifier, suffixes = REQUIRE_SUFFIXES) {
        const sourceFileAt = this.context.project.sourceFileAt;
        if (sourceFileAt === undefined) return undefined;
        const base = path.resolve(
            path.dirname(this.context.sourceFile.fileName),
            specifier,
        );
        for (const suffix of suffixes) {
            const fileName = normalize(base + suffix);
            const file = sourceFileAt(fileName);
            if (file !== undefined) return file;
            // A file the program leaves out (a tsconfig `exclude`, or `.js`
            // without `allowJs`) is still the module the call loads. Only its
            // existence is asked, as the compiler host asks it, so nothing is
            // read; the answer is attributed to this file like any probe.
            if (
                allowedCompilerPath(
                    this.context.root,
                    fileName,
                    this.context.project.exclusions,
                ) &&
                this.context.project.fileExists(fileName)
            )
                return { fileName };
        }
        return undefined;
    }

    moduleTarget(specifier, location) {
        const internal = this.internalModuleTarget(location);
        if (internal !== null) return internal;
        // An import nothing resolved under a tsconfig `paths` key (bundler
        // aliases are folded into them) names the project's own code that is
        // missing, not a dependency: `@app/missing` under `@app/*`. One that
        // resolved into a dependency (`vue` aliased to a file of the `vue`
        // package) is that package.
        if (!this.resolvedImport(location) && this.underAlias(specifier))
            return null;

        const packageName = externalPackageName(specifier);
        if (packageName !== null) {
            const id = reference("package", packageName);
            this.context.addNode(
                id,
                "package",
                packageName,
                packageName,
                location,
                {
                    external: true,
                },
            );
            return id;
        }
        return null;
    }

    /** Whether the compiler resolved an import's specifier to any file. */
    resolvedImport(location) {
        if (this.context.checker.getSymbolAtLocation(location) !== undefined)
            return true;
        return (
            ts.isStringLiteralLike(location) &&
            this.context.project.resolved?.(location) === true
        );
    }

    /**
     * Whether a `paths` key covers a specifier, as the compiler matches them.
     *
     * `ts.tryParsePatterns` and `ts.matchPatternOrExact` are the compiler's
     * internal helpers, not its public API, and their shape changed in
     * TypeScript 5.6; the package-name tests import `@app/missing` under
     * `@app/*`, so a TypeScript release that changes them again fails there.
     */
    underAlias(specifier) {
        return this.aliasPatterns().some(
            (patterns) =>
                ts.matchPatternOrExact(patterns, specifier) !== undefined,
        );
    }

    /**
     * The program's `paths` keys as the compiler matches them, without the
     * catch-all `*`, which says nothing about a name. Wrapped in a list, as
     * a program without `paths` has none.
     */
    aliasPatterns() {
        if (this.parsedAliases === undefined) {
            const keys = Object.keys(
                this.context.project.options?.paths ?? {},
            ).filter((key) => key !== "*");
            this.parsedAliases =
                keys.length === 0
                    ? []
                    : [
                          ts.tryParsePatterns(
                              Object.fromEntries(keys.map((key) => [key, []])),
                          ),
                      ];
        }
        return this.parsedAliases;
    }

    /**
     * The module id when the specifier resolves to a real file inside this
     * project, or null when it resolves outside it (an npm package's own
     * source, or a node_modules copy) or not at all.
     *
     * Split out of {@link moduleTarget} so a caller — {@link callExpression}'s
     * dynamic-import handling — can tell "resolved to a project module" apart
     * from "resolved to SOMETHING", which `moduleTarget`'s own return does
     * not: it falls back to minting an external `package` node for anything
     * that isn't internal, so a non-null `moduleTarget` result does not mean
     * an internal module.
     */
    internalModuleTarget(location) {
        const symbol = unalias(
            this.context.checker,
            this.context.checker.getSymbolAtLocation(location),
        );
        const declaration =
            symbol?.declarations?.find((item) => ts.isSourceFile(item)) ??
            this.requiredSourceFile(location);
        if (!declaration) return null;
        const relative = relativeInside(
            this.context.root,
            declaration.fileName,
        );
        if (relative === null || belowNodeModules(relative)) return null;
        return reference("module", relative);
    }
}

/**
 * A name npm can publish: an optional scope and a name of letters, digits,
 * `-`, `.` and `_`, neither starting with `.`, `_` or `-`. Capitals are
 * allowed, as older packages have them.
 */
const NPM_PACKAGE_NAME = /^(?:@[a-z0-9][a-z0-9._-]*\/)?[a-z0-9][a-z0-9._-]*$/i;

/**
 * The package a specifier names, or null when it names none.
 *
 * Only a name npm can publish is a package. A specifier nothing resolved
 * that is not one (`@/components`, `~/stores/user`, `$lib/x`, a bundler's
 * `virtual:` module) is a path under a name the project's bundler gives it,
 * and no dependency. A `node:` specifier is named by nodeBuiltinPackage.
 */
function externalPackageName(specifier) {
    if (specifier.startsWith("node:")) return nodeBuiltinPackage(specifier);
    // A built-in Node also offers bare, `_http_agent` included, which npm's
    // grammar would refuse for its leading underscore.
    const builtin = nodeBuiltinPackage(`node:${specifier}`);
    if (builtin !== null && !builtin.startsWith("node:")) return builtin;
    const parts = specifier.split("/");
    const name = specifier.startsWith("@")
        ? parts.slice(0, 2).join("/")
        : parts[0];
    return NPM_PACKAGE_NAME.test(name) ? name : null;
}
