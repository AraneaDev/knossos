/**
 * The diagnostics a built program contributes: each file's own syntactic and
 * semantic diagnostics, the program-wide ones anchored to a carrier file,
 * component parse failures and declaration files over the byte cap.
 */

import fs from "node:fs";
import path from "node:path";
import ts from "typescript";
import { exceedsByteCap } from "./byte-caps.js";
import {
    componentDiagnosticKept,
    componentDialect,
} from "./component-source.js";
import { rethrowStackOverflow } from "./errors.js";
import { belowNodeModules, relativeInside } from "./project-paths.js";
import { componentSources } from "./source-caches.js";

/**
 * The errors that say a global name or a type library is missing: "Cannot
 * find name", the hints to install `@types/node` or a test runner's types or
 * to change `lib`, and a `types` entry that is not installed. Under a
 * tsconfig they are real; in a fallback program they describe the `types`
 * and `lib` it does not inherit. A missing module stays: the fallback does
 * inherit how modules resolve.
 */
const UNKNOWN_GLOBAL_CODES = new Set(
    [
        2304, 2503, 2552, 2580, 2581, 2582, 2583, 2584, 2591, 2592, 2593, 2688,
    ].map((code) => `TS${code}`),
);

/**
 * A program's compiler diagnostics, by file and program-wide.
 *
 * Compiler diagnostics are best-effort: failing to compute them must not cost
 * the facts. A stack overflow still reaches the program-level backstop, which
 * reports the files as too deep.
 *
 * No tsconfig includes a fallback program's files, and the fallback inherits
 * no `types` or `lib`: a missing global or type library is its gap. Its
 * options are partly made up by the scanner rather than read from the user's
 * config, so an option error that names no file describes those made-up
 * options, not anything the user can fix, and is dropped. When the project
 * has configs and none of them includes the files (`orphaned`), the files
 * are part of no TypeScript project: whatever they import may only exist
 * where they are really compiled (a config mounted into a container), so
 * each diagnostic is reported as info, marked so, and a note says why.
 */
export function programDiagnostics(
    program,
    root,
    maxFileBytes,
    fallback,
    orphaned = false,
    programConfigs = new Set(),
) {
    let byFile = new Map();
    let programLevel = [];
    try {
        ({ byFile, programLevel } = diagnosticsForProgram(
            program,
            root,
            maxFileBytes,
            programConfigs,
        ));
    } catch (error) {
        rethrowStackOverflow(error);
    }
    if (!fallback) {
        const missing = missingDependencies(
            program,
            root,
            byFile,
            programLevel,
        );
        return missing === null
            ? { byFile, programLevel }
            : suppressedForMissingDependencies(byFile, programLevel, missing);
    }
    for (const [relative, items] of byFile) {
        const kept = items.filter(
            (item) =>
                !UNKNOWN_GLOBAL_CODES.has(item.code) &&
                !uncheckedStyleImport(item),
        );
        if (!orphaned) {
            byFile.set(relative, kept);
            continue;
        }
        const note = outsideEveryProgram(relative, kept);
        const marked = kept.map(asOrphanInfo);
        byFile.set(relative, note === null ? marked : [...marked, note]);
    }
    return { byFile, programLevel: [] };
}

/** "Cannot find type definition file for 'vitest/globals'": a `types` entry that does not resolve. */
const UNRESOLVED_TYPES_CODE = "TS2688";

/** The lockfile beside a package.json, to the command that installs from it. */
const INSTALL_COMMANDS = [
    ["package-lock.json", "npm ci"],
    ["npm-shrinkwrap.json", "npm ci"],
    ["pnpm-lock.yaml", "pnpm install --frozen-lockfile"],
    ["yarn.lock", "yarn install --frozen-lockfile"],
    ["bun.lock", "bun install --frozen-lockfile"],
    ["bun.lockb", "bun install --frozen-lockfile"],
];

/**
 * Why a config's program cannot be type-checked as the project builds it,
 * or null when it can: the package that holds the config declares
 * dependencies and no `node_modules` sits at or above it inside the root, or
 * a `types` entry of the config does not resolve. Either way every import of
 * a package fails and the cascade (implicit any, unknown globals, excess
 * properties against `any`-typed props) says nothing about the code.
 *
 * Read straight off the filesystem: package.json is a unit the core hashes
 * into the cache key, and so is the state of `node_modules` beside each one,
 * so a contribution built under one answer is not reused under the other.
 */
function missingDependencies(program, root, byFile, programLevel) {
    const configPath = program.getCompilerOptions().configFilePath;
    if (typeof configPath !== "string") return null;
    const configDirectory = path.dirname(path.resolve(configPath));
    if (relativeInside(root, configDirectory) === null) return null;
    const packageDirectory = nearestPackage(root, configDirectory);
    const unresolvedTypes =
        programLevel.some((item) => item.code === UNRESOLVED_TYPES_CODE) ||
        [...byFile.values()].some((items) =>
            items.some((item) => item.code === UNRESOLVED_TYPES_CODE),
        );
    const notInstalled =
        packageDirectory !== null &&
        declaresDependencies(packageDirectory) &&
        !nodeModulesAtOrAbove(root, packageDirectory);
    if (!unresolvedTypes && !notInstalled) return null;
    const directory = packageDirectory ?? configDirectory;
    const shown = relativeInside(root, directory) || ".";
    return {
        directory: shown === "." ? "./" : `${shown}/`,
        command: installCommand(directory),
    };
}

/**
 * The program's diagnostics with every type error dropped and one warning in
 * their place, on the program's carrier. A syntax error (TS1xxx) does not
 * depend on what is installed, so it stays, and so does a warning.
 */
function suppressedForMissingDependencies(byFile, programLevel, missing) {
    let suppressed = 0;
    const isTypeError = (item) =>
        item.severity === "error" && !/^TS1\d{3}$/.test(item.code);
    for (const [relative, items] of byFile) {
        const kept = items.filter((item) => {
            if (item.code === UNRESOLVED_TYPES_CODE) return false;
            if (!isTypeError(item)) return true;
            suppressed++;
            return false;
        });
        byFile.set(relative, kept);
    }
    const kept = programLevel.filter(
        (item) => item.code !== UNRESOLVED_TYPES_CODE,
    );
    kept.push({
        severity: "warning",
        code: "TS_DEPENDENCIES_NOT_INSTALLED",
        message: `Dependencies not installed, run \`${missing.command}\` in ${missing.directory}; ${suppressed === 1 ? "1 type error" : `${suppressed} type errors`} suppressed (applies to the whole program)`,
    });
    return { byFile, programLevel: kept };
}

/** The nearest directory at or above `directory`, inside the root, holding a package.json. */
function nearestPackage(root, directory) {
    let current = directory;
    while (relativeInside(root, current) !== null) {
        if (fs.existsSync(path.join(current, "package.json"))) return current;
        const parent = path.dirname(current);
        if (parent === current) break;
        current = parent;
    }
    return null;
}

/** Whether a package.json names any dependency the program could import. */
function declaresDependencies(directory) {
    let manifest;
    try {
        manifest = JSON.parse(
            fs.readFileSync(path.join(directory, "package.json"), "utf8"),
        );
    } catch {
        return false;
    }
    return [
        "dependencies",
        "devDependencies",
        "peerDependencies",
        "optionalDependencies",
    ].some((field) => {
        const value = manifest?.[field];
        return (
            value !== null &&
            typeof value === "object" &&
            Object.keys(value).length > 0
        );
    });
}

/** Whether a node_modules directory sits at or above `directory`, inside the root. */
function nodeModulesAtOrAbove(root, directory) {
    let current = directory;
    while (relativeInside(root, current) !== null) {
        try {
            if (fs.statSync(path.join(current, "node_modules")).isDirectory())
                return true;
        } catch {
            // Absent here; look further up.
        }
        const parent = path.dirname(current);
        if (parent === current) break;
        current = parent;
    }
    return false;
}

/** The install command the package's lockfile asks for, `npm install` without one. */
function installCommand(directory) {
    for (const [lockfile, command] of INSTALL_COMMANDS) {
        if (fs.existsSync(path.join(directory, lockfile))) return command;
    }
    return "npm install";
}

/** A style sheet's extension: what a bundler loads when a module imports it bare. */
const STYLE_SHEET =
    /\.(?:css|scss|sass|less|styl|stylus|pcss|postcss|sss)(?:\?[^']*)?$/i;

/**
 * TS2882, an unresolved side-effect import, of a style sheet: `import
 * './custom.css'` is the bundler's to load, and its client types (`vite/client`
 * and the like) declare `*.css`. A fallback program inherits no `types`, so
 * under TypeScript 6's `noUncheckedSideEffectImports` default every such
 * import reported an error no build of the project does.
 */
function uncheckedStyleImport(item) {
    if (item.code !== "TS2882") return false;
    const module = /side-effect import of '([^']+)'/.exec(item.message)?.[1];
    return module !== undefined && STYLE_SHEET.test(module);
}

/** A diagnostic of a file in no TypeScript project, as info that says so. */
function asOrphanInfo(item) {
    if (item.severity === "info") return item;
    return {
        ...item,
        severity: "info",
        message: `${item.message} (not part of any TypeScript project: no tsconfig or jsconfig includes this file)`,
    };
}

/**
 * Why a fallback program's errors in a file went unseen: no tsconfig
 * includes the file (an `include` of `**` skips dot-directories, a config
 * mounted into a container is compiled only there), so a typecheck run from
 * the project's own configs never checks it. Null for a file with no errors,
 * where there is nothing to explain.
 */
function outsideEveryProgram(relative, items) {
    const errors = items.filter((item) => item.severity === "error").length;
    if (errors === 0) return null;
    return {
        severity: "info",
        code: "TS_OUTSIDE_EVERY_PROGRAM",
        message: `No tsconfig or jsconfig includes this file, so a typecheck run from the project's own configs (tsc -p, vue-tsc) never checks it; the ${errors === 1 ? "1 error" : `${errors} errors`} reported here as info come from a fallback program built for it.`,
        evidence: { path: relative, start_line: 1, end_line: 1 },
    };
}

/** Program-wide diagnostics, each anchored at the first line of one file. */
export function anchoredAt(programLevel, relative) {
    return programLevel.map((item) => ({
        ...item,
        evidence: { path: relative, start_line: 1, end_line: 1 },
    }));
}

/**
 * The one file of a program that carries its program-wide diagnostics.
 *
 * The sorted first of the program's own root files that a contribution can be
 * made for: inside the root, outside node_modules, owned by this config rather
 * than another that includes it, nameable by the core, loaded, and not a
 * redirected duplicate of another package copy. It depends only on the
 * program, so every request agrees on it however the files are batched.
 */
export function programWideCarrier(program, root, owner, owners) {
    const candidates = [];
    for (const fileName of program.getRootFileNames()) {
        const relative = relativeInside(root, fileName);
        if (
            relative === null ||
            belowNodeModules(relative) ||
            // Discovery skips a name with a control character, so such a file
            // is never requested and would carry the diagnostics nowhere.
            hasControlCharacter(relative) ||
            (owners.has(relative) && owners.get(relative) !== owner)
        )
            continue;
        const sourceFile = program.getSourceFile(fileName);
        if (sourceFile === undefined || sourceFile.redirectInfo !== undefined)
            continue;
        candidates.push(relative);
    }
    return candidates.sort()[0];
}

/** Whether a name holds a C0 control character or DEL, which the core cannot carry. */
function hasControlCharacter(name) {
    for (let index = 0; index < name.length; index++) {
        const code = name.charCodeAt(index);
        if (code < 32 || code === 127) return true;
    }
    return false;
}

/**
 * A program's compiler diagnostics by file, and the ones that name no file.
 *
 * The whole program is checked, in program order, before any fact is
 * collected, whichever files the request names. Checking one file can change
 * what the checker has cached for the next: a type instantiated in one file
 * comes back whole in another where, checked alone, that file ran out of
 * instantiation depth and its facts differed. Checking every file keeps a
 * file's facts and diagnostics the same in every batch, at the cost of the
 * program's whole type check for a one-file request. A diagnostic that names
 * no file is taken before the check (see programLevelDiagnostics).
 */
function diagnosticsForProgram(program, root, maxFileBytes, programConfigs) {
    const result = new Map();
    const programLevel = programLevelDiagnostics(program, root, programConfigs);
    for (const diagnostic of ts.getPreEmitDiagnostics(program)) {
        if (diagnostic.file)
            addFileDiagnostic(
                { program, root, maxFileBytes },
                diagnostic,
                result,
            );
    }
    componentParseDiagnostics(program, root, result);
    return { byFile: result, programLevel };
}

/**
 * The diagnostics of a program that name no file: an option or configuration
 * error, or a global type the checker cannot find. Each applies to the whole
 * program and is reported once, on the program's carrier.
 *
 * Taken before any file is checked. Checking a file can add a global
 * diagnostic of its own (a global type only that file's code asks for), and
 * the carrier is not rebuilt when another file's edit adds or removes one,
 * so it would go stale after an incremental scan. What the checker reports
 * when it is created, and what the config and options report, depends only
 * on the program's configuration.
 */
function programLevelDiagnostics(program, root, programConfigs) {
    const programLevel = [];
    const diagnostics = ts.sortAndDeduplicateDiagnostics([
        ...program.getConfigFileParsingDiagnostics(),
        ...program.getOptionsDiagnostics(),
        ...program.getGlobalDiagnostics(),
    ]);
    for (const diagnostic of diagnostics) {
        if (diagnostic.file) continue;
        const text = ts.flattenDiagnosticMessageText(
            diagnostic.messageText,
            "\n",
        );
        // An option one config sets is reported once, by the program of
        // that config: another program the request builds inherits it
        // through `extends` and leaves it to that one.
        const setter = optionSetter(program, optionNamed(text));
        const own = program.getCompilerOptions().configFilePath;
        if (
            setter !== undefined &&
            own !== undefined &&
            path.resolve(setter) !== path.resolve(own) &&
            programConfigs.has(path.resolve(setter))
        )
            continue;
        const deprecated = isDeprecation(diagnostic, text);
        const message =
            text +
            (setter === undefined
                ? ""
                : ` (set in ${relativeInside(root, setter) ?? setter})`) +
            (deprecated
                ? ` (deprecated by the TypeScript ${ts.version} Knossos bundles, which may be newer than the project's own compiler)`
                : "") +
            " (applies to the whole program)";
        const code = `TS${diagnostic.code}`;
        if (
            programLevel.some(
                (item) => item.code === code && item.message === message,
            )
        )
            continue;
        programLevel.push({
            severity:
                diagnostic.category === ts.DiagnosticCategory.Error &&
                !deprecated
                    ? "error"
                    : "warning",
            code,
            message,
        });
    }
    return programLevel;
}

/**
 * The compiler option a program-wide diagnostic names: `downlevelIteration`
 * in "Option 'downlevelIteration' is deprecated", `moduleResolution` in
 * "Option 'moduleResolution=node10' is deprecated".
 */
function optionNamed(text) {
    return /Option '([A-Za-z][A-Za-z0-9]*)/.exec(text)?.[1];
}

/**
 * A deprecation of an option: TS5101 and its siblings. The project builds
 * with its own compiler, which may predate the deprecation, so it is no
 * error of the project's.
 */
function isDeprecation(diagnostic, text) {
    return (
        [5101, 5107, 5108].includes(diagnostic.code) ||
        / is deprecated\b/.test(text)
    );
}

/**
 * The config file of a program's `extends` chain that sets `name` in its
 * `compilerOptions`, its own first, or undefined when none does or the
 * diagnostic names no option. Only a relative `extends` is followed: a
 * package's config sets no option of the project's. The chain's files were
 * read when the program's config was parsed, which recorded them.
 */
function optionSetter(program, name) {
    if (name === undefined) return undefined;
    let file = program.getCompilerOptions().configFilePath;
    const seen = new Set();
    while (typeof file === "string" && !seen.has(file) && seen.size < 16) {
        seen.add(file);
        const text = ts.sys.readFile(file);
        if (text === undefined) return undefined;
        const { config } = ts.parseConfigFileTextToJson(file, text);
        const compilerOptions = config?.compilerOptions;
        if (
            compilerOptions !== null &&
            typeof compilerOptions === "object" &&
            Object.prototype.hasOwnProperty.call(compilerOptions, name)
        )
            return file;
        const parents = [config?.extends ?? []].flat();
        file = parents
            .filter(
                (parent) =>
                    typeof parent === "string" && parent.startsWith("."),
            )
            .map((parent) => {
                const resolved = path.resolve(path.dirname(file), parent);
                return resolved.endsWith(".json")
                    ? resolved
                    : `${resolved}.json`;
            })
            .find((parent) => ts.sys.fileExists(parent));
    }
    return undefined;
}

/** One compiler diagnostic on a file, added to that file's list. */
function addFileDiagnostic(
    { program, root, maxFileBytes },
    diagnostic,
    result,
) {
    const component = componentSources.get(diagnostic.file);
    if (
        component !== undefined &&
        !componentDiagnosticKept(component, diagnostic)
    )
        return;
    if (diagnostic.code === 6059) return; // Analysis-only project-reference source merging triggers this.
    if (namesComponentDefaultExport(diagnostic)) return;
    const relative = relativeInside(root, diagnostic.file.fileName);
    if (relative === null || belowNodeModules(relative)) return;
    const overCap = declarationOverCap(program, diagnostic, root, maxFileBytes);
    if (overCap !== null) {
        const start = diagnostic.file.getLineAndCharacterOfPosition(
            diagnostic.start ?? 0,
        );
        const list = result.get(relative) ?? [];
        list.push({
            severity: "warning",
            code: "TS_DECLARATION_OVER_CAP",
            message: overCap,
            evidence: {
                path: relative,
                start_line: start.line + 1,
                end_line: start.line + 1,
            },
        });
        result.set(relative, list);
        return;
    }
    const start = diagnostic.start ?? 0;
    const startPosition = diagnostic.file.getLineAndCharacterOfPosition(start);
    const endPosition = diagnostic.file.getLineAndCharacterOfPosition(
        start + (diagnostic.length ?? 0),
    );
    const item = {
        severity:
            diagnostic.category === ts.DiagnosticCategory.Error
                ? "error"
                : "warning",
        code: `TS${diagnostic.code}`,
        message: ts.flattenDiagnosticMessageText(diagnostic.messageText, "\n"),
        evidence: {
            path: relative,
            start_line: startPosition.line + 1,
            end_line: Math.max(startPosition.line + 1, endPosition.line + 1),
        },
    };
    const list = result.get(relative) ?? [];
    list.push(item);
    result.set(relative, list);
}

/**
 * `Module "X.vue" has no default export`, `Module "X.svelte" has no exported
 * member 'default'` where `export { default as X }` names it, and `Property
 * 'default' does not exist on type 'typeof import("X.vue")'` where a dynamic
 * import destructures it: a component's default export is the component its
 * bundler compiles, which its virtual source never spells. Declaring one
 * instead, typed `any`, was worse: a test mounting it lost the component's
 * own typing and reported errors the framework's checker does not.
 */
function namesComponentDefaultExport(diagnostic) {
    const text = ts.flattenDiagnosticMessageText(diagnostic.messageText, "\n");
    if (
        diagnostic.code !== 1192 &&
        !(diagnostic.code === 2305 && /member 'default'/.test(text)) &&
        !(diagnostic.code === 2339 && /Property 'default'/.test(text))
    )
        return false;
    const module =
        /Module '"([^"]+)"'/.exec(text)?.[1] ??
        /typeof import\("([^"]+)"\)/.exec(text)?.[1];
    return module !== undefined && componentDialect(module) !== null;
}

/** A `COMPONENT_UNPARSED` warning for each component that could not be read. */
function componentParseDiagnostics(program, root, result) {
    for (const sourceFile of program.getSourceFiles()) {
        const component = componentSources.get(sourceFile);
        const relative = relativeInside(root, sourceFile.fileName);
        if (component?.unparsed === undefined || relative === null) continue;
        const list = result.get(relative) ?? [];
        list.push({
            severity: "warning",
            code: "COMPONENT_UNPARSED",
            message: `${relative} was not read as a ${component.dialect} component: ${component.unparsed}`,
            evidence: { path: relative, start_line: 1, end_line: 1 },
        });
        result.set(relative, list);
    }
}

/**
 * Why a `Cannot find module` is not what it says, or null when it is.
 *
 * A file over the byte cap is refused to bound memory, and a package whose
 * declaration file is that large resolves perfectly well: the compiler just
 * never receives it, and reports the import as missing. Read as a missing
 * dependency, that sends someone to install a package they already have.
 */
function declarationOverCap(program, diagnostic, root, maxFileBytes) {
    if (diagnostic.code !== 2307) return null;
    const text = ts.flattenDiagnosticMessageText(diagnostic.messageText, "\n");
    const name = /Cannot find module '([^']+)'/.exec(text)?.[1];
    if (name === undefined) return null;
    let resolved;
    program.forEachResolvedModule((resolution, moduleName) => {
        if (moduleName === name)
            resolved ??= resolution.resolvedModule?.resolvedFileName;
    }, diagnostic.file);
    if (resolved === undefined || !exceedsByteCap(resolved, maxFileBytes))
        return null;
    const shown = relativeInside(root, resolved) ?? resolved;
    return `Module '${name}' resolves to ${shown}, which is over the ${maxFileBytes}-byte per-file cap, so the scan did not read it and names imported from it are unresolved.`;
}
