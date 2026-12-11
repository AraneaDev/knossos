import fs from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { afterEach, describe, expect, it } from "vitest";

import { TypeScriptScanner } from "../scanner.js";
import { SCAN_LIMITS } from "./support/scan-limits.mjs";

const created = [];

afterEach(() => {
    while (created.length > 0)
        fs.rmSync(created.pop(), { recursive: true, force: true });
});

function scan(files, requested = Object.keys(files), configFiles, extra = {}) {
    const root = fs.realpathSync(
        fs.mkdtempSync(join(tmpdir(), "knossos-ts-style-bindings-")),
    );
    created.push(root);
    for (const [path, contents] of Object.entries(files)) {
        fs.mkdirSync(dirname(join(root, path)), { recursive: true });
        fs.writeFileSync(join(root, path), contents);
    }
    const contributions = [];
    const result = new TypeScriptScanner().scan(
        {
            limits: SCAN_LIMITS,
            root,
            files: requested,
            ...(configFiles ? { config_files: configFiles } : {}),
            ...extra,
        },
        (c) => contributions.push(c),
    );
    return { root, result, contributions };
}

describe("a Vue component's style", () => {
    // `<style>` `v-bind(name)` reads a script-setup binding: Vue compiles it
    // into a CSS variable the component sets from that name, so the binding
    // is used and vue-tsc reports no TS6133 for it.
    it("counts a v-bind() in its style as a use of a script binding", () => {
        const { contributions } = scan(
            {
                "tsconfig.json":
                    '{"compilerOptions":{"strict":true,"noUnusedLocals":true,"noEmit":true},"include":["src/**/*.ts","src/**/*.vue"]}',
                "src/Sparkline.vue": [
                    '<script setup lang="ts">',
                    "const svgHeightPx = `${40}px`;",
                    "const theme = { color: 'red' };",
                    "const unused = 1;",
                    "</script>",
                    "<template><svg /></template>",
                    "<style scoped>",
                    ".chart { height: v-bind(svgHeightPx); }",
                    ".line { stroke: v-bind('theme.color'); }",
                    "</style>",
                    "",
                ].join("\n"),
            },
            ["src/Sparkline.vue"],
            ["tsconfig.json"],
        );
        const diagnostics = contributions.flatMap((c) => c.diagnostics);
        expect(
            diagnostics.map((item) => [item.code, item.evidence.start_line]),
        ).toEqual([["TS6133", 4]]);
    });
});
