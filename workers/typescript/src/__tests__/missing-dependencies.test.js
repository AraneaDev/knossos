import { afterEach, describe, expect, it } from "vitest";
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";

import { TypeScriptScanner } from "../scanner.js";
import { SCAN_LIMITS } from "./support/scan-limits.mjs";

// A checkout whose dependencies were never installed reports every import of
// a package as missing, and every parameter typed through one as an implicit
// any: thousands of errors that `npm ci` clears. The program reports that as
// one diagnostic naming the directory to install in, not as the cascade.

const created = [];

function fixture(files) {
    const root = mkdtempSync(join(tmpdir(), "knossos-ts-deps-"));
    created.push(root);
    for (const [rel, contents] of Object.entries(files)) {
        const abs = join(root, rel);
        mkdirSync(dirname(abs), { recursive: true });
        writeFileSync(abs, contents);
    }
    return root;
}

afterEach(() => {
    while (created.length > 0) {
        rmSync(created.pop(), { recursive: true, force: true });
    }
});

function scan(root, files, configFiles) {
    const contributions = [];
    new TypeScriptScanner().scan(
        { limits: SCAN_LIMITS, root, files, config_files: configFiles },
        (contribution) => contributions.push(contribution),
    );
    return contributions.flatMap((contribution) => contribution.diagnostics);
}

const PACKAGE = JSON.stringify({
    name: "app",
    private: true,
    dependencies: { vue: "^3.5.0", axios: "^1.0.0" },
    devDependencies: { vitest: "^3.0.0" },
});

const SOURCE = [
    "import { ref } from 'vue';",
    "import axios from 'axios';",
    "export const count = ref(0);",
    "export const handler = (event, { id }) => axios.get(id + event);",
    "export const broken: number = 'not a number';",
    "",
].join("\n");

describe("dependencies not installed", () => {
    it("reports one diagnostic per program instead of the cascade", () => {
        const root = fixture({
            "frontend/package.json": PACKAGE,
            "frontend/package-lock.json": "{}\n",
            "frontend/tsconfig.json": JSON.stringify({
                compilerOptions: { strict: true, noEmit: true },
                include: ["src"],
            }),
            "frontend/src/a.ts": SOURCE,
            "frontend/src/b.ts": SOURCE,
        });

        const diagnostics = scan(
            root,
            ["frontend/src/a.ts", "frontend/src/b.ts"],
            ["frontend/tsconfig.json"],
        );

        expect(diagnostics.map((item) => item.code)).toEqual([
            "TS_DEPENDENCIES_NOT_INSTALLED",
        ]);
        const [item] = diagnostics;
        expect(item.severity).toBe("warning");
        expect(item.message).toContain("run `npm ci` in frontend/");
        expect(item.message).toMatch(/\b\d+ type errors suppressed/);
    });

    it("counts a `types` entry that does not resolve as not installed", () => {
        const root = fixture({
            "package.json": PACKAGE,
            "node_modules/.package-lock.json": "{}\n",
            "tsconfig.json": JSON.stringify({
                compilerOptions: {
                    strict: true,
                    noEmit: true,
                    types: ["vitest/globals"],
                },
                include: ["src"],
            }),
            "src/a.ts": "export const x = describe;\n",
        });

        const diagnostics = scan(root, ["src/a.ts"], ["tsconfig.json"]);

        expect(diagnostics.map((item) => item.code)).toEqual([
            "TS_DEPENDENCIES_NOT_INSTALLED",
        ]);
        expect(diagnostics[0].message).toContain("run `npm install` in ./");
    });

    it("keeps reporting real errors once the dependencies are installed", () => {
        const root = fixture({
            "package.json": JSON.stringify({ name: "app", private: true }),
            "tsconfig.json": JSON.stringify({
                compilerOptions: { strict: true, noEmit: true },
                include: ["src"],
            }),
            "src/a.ts": "export const broken: number = 'not a number';\n",
        });

        const diagnostics = scan(root, ["src/a.ts"], ["tsconfig.json"]);

        expect(diagnostics.map((item) => item.code)).toEqual(["TS2322"]);
    });
});
