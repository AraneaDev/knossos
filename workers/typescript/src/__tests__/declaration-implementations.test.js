import { afterEach, describe, expect, it } from "vitest";
import fs from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";

import { TypeScriptScanner } from "../scanner.js";
import { SCAN_LIMITS } from "./support/scan-limits.mjs";

// `vite.config.js` imports `./build-inputs-hash.js`, which ships a
// `build-inputs-hash.d.ts` beside it. The compiler resolves the specifier to
// the declaration file, so the config's call landed on a declaration, which
// is never dead code, and the implementation that runs read as unreferenced.

const created = [];

afterEach(() => {
    while (created.length > 0) {
        fs.rmSync(created.pop(), { recursive: true, force: true });
    }
});

function scan(given) {
    const files = Object.fromEntries(
        Object.entries(given).filter(([, contents]) => contents !== undefined),
    );
    const root = fs.realpathSync(
        fs.mkdtempSync(join(tmpdir(), "knossos-ts-implementations-")),
    );
    created.push(root);
    for (const [path, contents] of Object.entries(files)) {
        fs.mkdirSync(dirname(join(root, path)), { recursive: true });
        fs.writeFileSync(join(root, path), contents);
    }
    const contributions = [];
    new TypeScriptScanner().scan(
        {
            limits: SCAN_LIMITS,
            root,
            files: Object.keys(files).filter((path) => !path.endsWith(".json")),
            config_files: ["tsconfig.json"],
        },
        (c) => contributions.push(c),
    );
    return contributions;
}

function edgesOf(contributions, path) {
    return contributions
        .find((c) => c.owner_key === `knossos.typescript:file:${path}`)
        .edges.filter((edge) => edge.kind !== "contains");
}

const PROJECT = {
    "tsconfig.json":
        '{"compilerOptions":{"module":"ESNext","moduleResolution":"bundler","noEmit":true},"include":["src/**/*.ts","plugin.d.ts"]}',
    "plugin.js":
        "export function buildInputsPlugin() {\n    return { name: 'x' };\n}\nexport class Stamp {\n    write() {}\n}\n",
    "plugin.d.ts":
        "export declare function buildInputsPlugin(): { name: string };\nexport declare class Stamp {\n    write(): void;\n}\n",
    "vite.config.js":
        "import { buildInputsPlugin, Stamp } from './plugin.js'\nnew Stamp().write()\nexport default { plugins: [buildInputsPlugin()] }\n",
    "src/main.ts": "export const x = 1;\n",
};

describe("a call through a declaration file reaches the implementation beside it", () => {
    it("calls the function the JavaScript file declares", () => {
        const edges = edgesOf(scan(PROJECT), "vite.config.js");

        expect(
            edges.filter((edge) => edge.kind === "calls").map((e) => e.target),
        ).toContain("ts:function:plugin.js#buildInputsPlugin");
    });

    it("calls the method of the class the JavaScript file declares", () => {
        const targets = edgesOf(scan(PROJECT), "vite.config.js").map(
            (edge) => edge.target,
        );

        expect(targets).toContain("ts:method:plugin.js#Stamp::write");
    });

    it("imports the JavaScript module", () => {
        const edges = edgesOf(scan(PROJECT), "vite.config.js");

        expect(
            edges
                .filter((edge) => edge.kind === "imports")
                .map((e) => e.target),
        ).toEqual(["ts:module:plugin.js"]);
    });

    it("calls an export the declaration file leaves out", () => {
        // A build-inputs-hash.d.ts that types only the digest a spec
        // calls; the plugin the config registers is in the .js alone.
        const edges = edgesOf(
            scan({
                ...PROJECT,
                "plugin.d.ts":
                    "export declare class Stamp {\n    write(): void;\n}\n",
            }),
            "vite.config.js",
        );

        expect(
            edges.filter((edge) => edge.kind === "calls").map((e) => e.target),
        ).toContain("ts:function:plugin.js#buildInputsPlugin");
    });

    it("keeps a declaration file with no implementation beside it", () => {
        const edges = edgesOf(
            scan({
                ...PROJECT,
                "plugin.js": undefined,
                "vite.config.js":
                    "import { buildInputsPlugin } from './plugin.js'\nexport default { plugins: [buildInputsPlugin()] }\n",
            }),
            "vite.config.js",
        );

        expect(
            edges.filter((edge) => edge.kind === "calls").map((e) => e.target),
        ).toContain("ts:function:plugin.d.ts#buildInputsPlugin");
    });
});
