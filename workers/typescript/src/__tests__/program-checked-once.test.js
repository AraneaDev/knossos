import { describe, it, expect, afterEach, vi } from "vitest";
import { mkdtempSync, mkdirSync, writeFileSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { SCAN_LIMITS } from "./support/scan-limits.mjs";

// TypeScript's exports are non-configurable getters, so vi.spyOn cannot replace
// createProgram; the module is wrapped instead, with a hook each test sets.
const hook = vi.hoisted(() => ({ createProgram: null }));
vi.mock("typescript", async (importOriginal) => {
    const actual = (await importOriginal()).default;
    const wrapped = new Proxy(actual, {
        get(target, property, receiver) {
            if (property === "createProgram" && hook.createProgram !== null) {
                return (...args) =>
                    hook.createProgram(target.createProgram, ...args);
            }
            return Reflect.get(target, property, receiver);
        },
    });
    return { default: wrapped };
});

const { TypeScriptScanner } = await import("../scanner.js");

const created = [];

function fixture(files) {
    const root = mkdtempSync(join(tmpdir(), "knossos-ts-"));
    created.push(root);
    for (const [rel, contents] of Object.entries(files)) {
        const abs = join(root, rel);
        mkdirSync(dirname(abs), { recursive: true });
        writeFileSync(abs, contents);
    }
    return root;
}

afterEach(() => {
    hook.createProgram = null;
    vi.restoreAllMocks();
    while (created.length > 0) {
        rmSync(created.pop(), { recursive: true, force: true });
    }
});

const files = {
    // A deprecated option names no file: it is reported program-wide.
    "tsconfig.json": JSON.stringify({
        compilerOptions: { strict: true, target: "ES5" },
        include: ["src"],
    }),
    "src/a.ts":
        "import { b } from './b';\nexport function a(): number { return b(1); }\n",
    "src/b.ts":
        "export function b(value: number): number { return value + 1; }\n",
    "src/c.ts":
        "import { a } from './a';\nexport const c: string = a();\nexport class C { run() { return a(); } }\n",
};
const sourceFiles = ["src/a.ts", "src/b.ts", "src/c.ts"];

/** Counts each per-file semantic check of `src/c.ts`, in any program built. */
function countChecks() {
    const counter = { checks: 0 };
    hook.createProgram = (createProgram, ...args) => {
        const program = createProgram(...args);
        const check = program.getSemanticDiagnostics;
        program.getSemanticDiagnostics = (sourceFile, token) => {
            if (sourceFile?.fileName.endsWith("/src/c.ts")) counter.checks++;
            return check.call(program, sourceFile, token);
        };
        return program;
    };
    return counter;
}

function scan(scanner, root, requested, scanFiles) {
    const contributions = [];
    const reports = [];
    const result = scanner.scan(
        {
            limits: SCAN_LIMITS,
            root,
            files: requested,
            config_files: ["tsconfig.json"],
            source_files: sourceFiles,
            ...(scanFiles === undefined ? {} : { scan_files: scanFiles }),
        },
        (contribution) => contributions.push(contribution),
        (counts) => reports.push(counts),
    );
    return { result, contributions, reports };
}

/** A scan sent in three batches, one file each. */
function batched(root, scanFiles) {
    const scanner = new TypeScriptScanner();
    return [["src/a.ts"], ["src/b.ts"], ["src/c.ts"]].map((requested) =>
        scan(scanner, root, requested, scanFiles),
    );
}

describe("a program sent in several batches of one scan", () => {
    it("is type-checked once, not once per batch", () => {
        const root = fixture(files);
        const counter = countChecks();

        batched(root, sourceFiles);

        expect(counter.checks).toBe(1);
    });

    it("answers every batch exactly as checking it again would", () => {
        const root = fixture(files);

        const again = batched(root, undefined);
        const once = batched(root, sourceFiles);

        expect(once).toEqual(again);
        const c = once[2].contributions[0];
        expect(c.diagnostics.map((item) => item.code)).toContain("TS2322");
        const first = once[0].contributions[0];
        expect(
            first.diagnostics.some((item) =>
                item.message.endsWith("(applies to the whole program)"),
            ),
        ).toBe(true);
    });

    it("still reports how far each batch got", () => {
        const root = fixture(files);

        const batches = batched(root, sourceFiles);

        for (const { reports } of batches)
            expect(reports.at(-1)).toEqual({ checked: 1, collected: 1 });
    });

    it("is checked again in every batch when the core names no scan files", () => {
        const root = fixture(files);
        const counter = countChecks();

        batched(root, undefined);

        expect(counter.checks).toBe(3);
    });

    it("is checked again when a file changed between batches", () => {
        const root = fixture(files);
        const counter = countChecks();
        const scanner = new TypeScriptScanner();

        scan(scanner, root, ["src/a.ts"], sourceFiles);
        writeFileSync(
            join(root, "src/c.ts"),
            "export function changed(): number { return 1; }\n",
        );
        const { contributions } = scan(
            scanner,
            root,
            ["src/c.ts"],
            sourceFiles,
        );

        expect(counter.checks).toBe(2);
        const names = contributions[0].nodes.map((node) => node.display_name);
        expect(names).toContain("changed");
        expect(names).not.toContain("C");
    });
});
