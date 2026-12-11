/**
 * A config's program whose dependencies are not installed: no node_modules
 * beside a package that declares dependencies, or a `types` entry that does
 * not resolve. Every package import then fails and the cascade says nothing
 * about the code, so the program reports one diagnostic in its place.
 */

import fs from "node:fs";
import path from "node:path";
import { relativeInside } from "./project-paths.js";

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
export function missingDependencies(program, root, byFile, programLevel) {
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
export function suppressedForMissingDependencies(
    byFile,
    programLevel,
    missing,
) {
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
