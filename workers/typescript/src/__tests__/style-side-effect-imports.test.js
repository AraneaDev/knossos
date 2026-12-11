import { afterEach, describe, expect, it } from "vitest";
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";

import { TypeScriptScanner } from "../scanner.js";
import { SCAN_LIMITS } from "./support/scan-limits.mjs";

const created = [];

function fixture(files) {
    const root = mkdtempSync(join(tmpdir(), "knossos-ts-style-imports-"));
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

describe("a style sheet imported for its side effect", () => {
    // `import './custom.css'` is the bundler's: Vite, webpack and VitePress
    // load the sheet, and their client types declare `*.css`. A file outside
    // every program is checked by a fallback that inherits no `types`, so
    // TypeScript 6 reported TS2882 for every such import.
    it("is not reported outside every program", () => {
        const root = fixture({
            "tsconfig.json": JSON.stringify({
                compilerOptions: { strict: true, noEmit: true },
                include: ["src"],
            }),
            "src/a.ts": "export const a = 1;\n",
            "docs/.vitepress/theme/index.ts": [
                "import './custom.css';",
                "import './theme.scss';",
                "import './polyfill';",
                "export default {};",
                "",
            ].join("\n"),
            "docs/.vitepress/theme/custom.css": ".a { color: red; }\n",
            "docs/.vitepress/theme/theme.scss": ".b { color: blue; }\n",
        });

        const diagnostics = scan(
            root,
            ["src/a.ts", "docs/.vitepress/theme/index.ts"],
            ["tsconfig.json"],
        );

        expect(
            diagnostics
                .filter((item) => item.code === "TS2882")
                .map((item) => item.evidence.start_line),
        ).toEqual([3]);
    });

    it("is not reported in a project without any config", () => {
        const root = fixture({
            "theme/index.ts": "import './custom.css';\nexport default {};\n",
            "theme/custom.css": ".a { color: red; }\n",
        });

        const diagnostics = scan(root, ["theme/index.ts"], []);

        expect(diagnostics.map((item) => item.code)).not.toContain("TS2882");
    });
});
