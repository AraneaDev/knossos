import fs from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { afterEach, describe, expect, it } from "vitest";

import { TypeScriptScanner } from "../scanner.js";
import { SCAN_LIMITS } from "./support/scan-limits.mjs";

// A component's virtual source spells no default export (see
// program-diagnostics.js, namesComponentDefaultExport), so an assignment that
// requires one of a dynamically imported component is not the project's error.

const created = [];

afterEach(() => {
    while (created.length > 0)
        fs.rmSync(created.pop(), { recursive: true, force: true });
});

function scan(files, requested = Object.keys(files), configFiles) {
    const root = fs.realpathSync(
        fs.mkdtempSync(join(tmpdir(), "knossos-ts-component-default-")),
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
            files: requested,
            ...(configFiles ? { config_files: configFiles } : {}),
        },
        (c) => contributions.push(c),
    );
    return contributions;
}

const errors = (contributions) =>
    contributions
        .flatMap((c) => c.diagnostics)
        .filter((d) => d.severity === "error");

describe("a dynamically imported component's default export", () => {
    it("is a module with a default export where a typed loader expects one", () => {
        // A router's lazy view: the project types `*.vue` imports through its
        // shim, and vue-tsc checks this clean. The virtual source spells no
        // default export, so the assignment must not be reported against it.
        const contributions = scan(
            {
                "tsconfig.json":
                    '{"compilerOptions":{"strict":true,"noEmit":true,"module":"esnext","moduleResolution":"bundler"},"include":["src/**/*.ts","src/**/*.vue"]}',
                "src/env.d.ts":
                    "declare module '*.vue' {\n  const component: { name?: string };\n  export default component;\n}\n",
                "src/lazyView.ts":
                    "interface ViewModule {\n  default: { name?: string };\n}\nexport function lazyView(loader: () => Promise<ViewModule | undefined>): () => Promise<unknown> {\n  return async () => (await loader())?.default;\n}\n",
                "src/router.ts":
                    "import { lazyView } from './lazyView';\nexport const Home = lazyView(() => import('./Home.vue'));\n",
                "src/Home.vue":
                    '<template><p>home</p></template>\n<script setup lang="ts">\nconst title: string = "home";\n</script>\n',
            },
            [
                "src/env.d.ts",
                "src/lazyView.ts",
                "src/router.ts",
                "src/Home.vue",
            ],
            ["tsconfig.json"],
        );

        expect(
            errors(contributions).map((d) => `${d.code} ${d.message}`),
        ).toEqual([]);
        expect(
            contributions
                .flatMap((c) => c.edges)
                .filter((e) => e.kind === "imports")
                .map((e) => `${e.source} -> ${e.target}`),
        ).toContain("ts:module:src/router.ts -> ts:module:src/Home.vue");
    });

    it("leaves a TypeScript module's missing default reported", () => {
        const contributions = scan({
            "src/lazyView.ts":
                "interface ViewModule {\n  default: { name?: string };\n}\nexport function lazyView(loader: () => Promise<ViewModule | undefined>): void {}\n",
            "src/Home.ts": "export const title = 'home';\n",
            "src/router.ts":
                "import { lazyView } from './lazyView';\nlazyView(() => import('./Home'));\n",
        });

        expect(errors(contributions).map((d) => d.code)).toEqual(["TS2322"]);
    });
});
