import { describe, it, expect, afterEach } from "vitest";
import { mkdtempSync, mkdirSync, writeFileSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { OWNER_KEY_PREFIX } from "../file-facts.js";
import { PROGRESS_INTERVAL_MS, RequestProgress } from "../request-progress.js";
import { TypeScriptScanner } from "../scanner.js";
import { SCAN_LIMITS } from "./support/scan-limits.mjs";

const created = [];

/** Materialize a { relativePath: contents } map into a fresh temp project root. */
function fixture(files) {
    const root = mkdtempSync(join(tmpdir(), "knossos-ts-progress-"));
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

const owned = (relative) => ({ owner_key: `${OWNER_KEY_PREFIX}${relative}` });

describe("RequestProgress", () => {
    it("counts each requested file once, and nothing it was not asked for", () => {
        const reports = [];
        const progress = new RequestProgress(
            ["a.ts", "b.ts", 7],
            (counts) => reports.push(counts),
            () => 0,
        );

        progress.checked("a.ts");
        progress.checked("a.ts");
        progress.checked("lib.d.ts");
        progress.checked(null);
        progress.checked("b.ts");

        expect(reports).toEqual([
            { checked: 1, collected: 0 },
            { checked: 2, collected: 0 },
        ]);
    });

    it("holds a report back inside the interval, but never the last", () => {
        let now = 0;
        const reports = [];
        const progress = new RequestProgress(
            ["a.ts", "b.ts", "c.ts"],
            (counts) => reports.push(counts),
            () => now,
        );

        progress.checked("a.ts");
        progress.checked("b.ts");
        now = PROGRESS_INTERVAL_MS;
        progress.collected(owned("a.ts"));
        progress.checked("c.ts");
        progress.collected(owned("b.ts"));
        progress.collected(owned("c.ts"));

        expect(reports).toEqual([
            { checked: 1, collected: 0 },
            { checked: 2, collected: 1 },
            { checked: 3, collected: 1 },
            { checked: 3, collected: 3 },
        ]);
    });

    it("hands a collected contribution back unchanged, with or without a listener", () => {
        const contribution = owned("a.ts");

        expect(
            new RequestProgress(["a.ts"], undefined).collected(contribution),
        ).toBe(contribution);
        expect(
            new RequestProgress(undefined, undefined).collected(contribution),
        ).toBe(contribution);
    });
});

describe("TypeScriptScanner progress", () => {
    it("reports every requested file checked, then collected, before any answer", () => {
        const root = fixture({
            "tsconfig.json": JSON.stringify({ include: ["src"] }),
            "src/a.ts": 'import { b } from "./b";\nexport const a = b + 1;\n',
            "src/b.ts": "export const b = 1;\n",
            "src/c.ts": "export const c = 2;\n",
        });
        const events = [];

        new TypeScriptScanner().scan(
            {
                limits: SCAN_LIMITS,
                root,
                files: ["src/a.ts", "src/b.ts", "src/c.ts"],
            },
            (contribution) => events.push(contribution.owner_key),
            (counts) => events.push(counts),
        );

        const reports = events.filter((event) => typeof event === "object");
        const firstAnswer = events.findIndex(
            (event) => typeof event === "string",
        );
        expect(reports.at(-1)).toEqual({ checked: 3, collected: 3 });
        expect(
            reports.some(
                (counts) => counts.checked === 3 && counts.collected === 0,
            ),
        ).toBe(true);
        expect(events.indexOf(reports.at(-1))).toBeLessThan(firstAnswer);
    });

    it("finds the same diagnostics whether or not anyone listens", () => {
        const files = {
            "tsconfig.json": JSON.stringify({
                include: ["src"],
                compilerOptions: { strict: true },
            }),
            "src/a.ts": "export const a: number = 'not a number';\n",
            "src/b.ts": "export function b(x) { return x; }\n",
        };
        const scan = (report) => {
            const contributions = [];
            new TypeScriptScanner().scan(
                {
                    limits: SCAN_LIMITS,
                    root: fixture(files),
                    files: ["src/a.ts", "src/b.ts"],
                },
                (contribution) => contributions.push(contribution.diagnostics),
                report,
            );
            return contributions;
        };

        const quiet = scan(undefined);
        expect(quiet.flat().length).toBeGreaterThan(0);
        expect(scan(() => {})).toEqual(quiet);
    });
});
