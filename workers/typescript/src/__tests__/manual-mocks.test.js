import { describe, expect, it } from "vitest";

import { fixture, scan } from "./support/test-case-facts.mjs";

// A `__mocks__/` file stands in for the module beside it, each name it
// exports for one the module exports (GS-15 (8)).

const manualMocks = (nodes, path) =>
    nodes.filter(
        (node) =>
            node.kind === "test_double" &&
            node.attributes.pattern === "manual-mock" &&
            node.evidence.path === path,
    );

const only = (nodes, path) => {
    const found = manualMocks(nodes, path);
    expect(found).toHaveLength(1);
    return found[0];
};

describe("a manual mock", () => {
    // Nemesis `experiments/typescript/manual-mock`, as it is.
    it("is a double of the module beside its directory, its exports the members", () => {
        const { nodes, edges } = scan(
            fixture("nemesis-experiments/manual-mock"),
        );
        const double = only(nodes, "src/__mocks__/registry.ts");

        expect(double.attributes.target).toEqual({
            kind: "module",
            specifier: "../registry",
        });
        expect(
            double.attributes.members.map(({ name, line }) => [name, line]),
        ).toEqual([
            ["lookup", 3],
            ["resolve", 7],
        ]);
        expect(
            edges.filter(
                (edge) =>
                    edge.kind === "doubles" && edge.source === double.local_id,
            ),
        ).toMatchObject([{ target: "ts:module:src/registry.ts" }]);
    });

    it("stands for nothing without a project module whose names are all known", () => {
        const { nodes } = scan({
            "src/open.ts":
                "export * from 'not-installed';\nexport const a = 1;\n",
            "src/barrel.ts": "export * from './open';\nexport const b = 1;\n",
            "src/closed.ts": "export * from './leaf';\nexport const c = 1;\n",
            "src/leaf.ts": "export const d = 1;\n",
            "src/__mocks__/open.ts":
                "export const a = 1;\nexport const gone = 1;\n",
            "src/__mocks__/barrel.ts": "export const gone = 1;\n",
            "src/__mocks__/closed.ts": "export const gone = 1;\n",
            "src/__mocks__/handlers.ts": "export const handlers = [];\n",
            "__mocks__/axios.ts": "export default { get: () => 1 };\n",
        });

        // An `export *` from a module nothing resolves, directly or through a barrel.
        expect(manualMocks(nodes, "src/__mocks__/open.ts")).toEqual([]);
        expect(manualMocks(nodes, "src/__mocks__/barrel.ts")).toEqual([]);
        // A helper with no module beside it, and a package's mock.
        expect(manualMocks(nodes, "src/__mocks__/handlers.ts")).toEqual([]);
        expect(manualMocks(nodes, "__mocks__/axios.ts")).toEqual([]);
        // The twin: re-exports that all resolve in the project are known.
        expect(
            only(nodes, "src/__mocks__/closed.ts").attributes.members.map(
                ({ name }) => name,
            ),
        ).toEqual(["gone"]);
    });
});

describe("a manual mock judged only on what it surely exports", () => {
    it("never judges a name it cannot read, a test-only helper or a type", () => {
        const { nodes } = scan(
            {
                "tsconfig.json": JSON.stringify({
                    compilerOptions: { allowJs: true, strict: true },
                    include: ["src"],
                }),
                "src/clock.ts": "export function now(): number { return 1; }\n",
                "src/__mocks__/clock.js":
                    "module.exports = { now: () => 2 };\n",
                "src/timer.ts":
                    "export function start(): number { return 1; }\n",
                "src/__mocks__/timer.ts": "export = { start: () => 2 };\n",
                "src/mailer.ts": "export function send(): void {}\n",
                "src/__mocks__/mailer.ts": [
                    "export const send = () => undefined;",
                    "export function __setMockData(data: string[]): void { void data; }",
                    "export type MailStub = { to: string };",
                    "export interface MailCall { to: string }",
                    "type Local = number;",
                    "export type { Local };",
                    "export const gone = 1;",
                    "",
                ].join("\n"),
                "src/legacy/db.ts": "export const query = 1;\n",
                "src/__mocks__/legacy/db.ts": "export const helperOnly = 1;\n",
                "src/ticker.js": "module.exports = { tick: () => 1 };\n",
                "src/__mocks__/ticker.ts": "export const tock = 1;\n",
                "src/runner.js": "exports.go = function () { return 1; };\n",
                "src/__mocks__/runner.ts": "export const stay = 1;\n",
                "src/mixed.js": "export const a = 1;\nexports.b = 2;\n",
                "src/__mocks__/mixed.ts": "export const b = 1;\n",
            },
            (path) => /\.(?:ts|js)$/.test(path),
        );

        // A CommonJS mock, and `export =`, name no export it can be held to.
        expect(manualMocks(nodes, "src/__mocks__/clock.js")).toEqual([]);
        expect(manualMocks(nodes, "src/__mocks__/timer.ts")).toEqual([]);
        // A `__` helper and the mock's own types are never members; `gone` is.
        expect(
            only(nodes, "src/__mocks__/mailer.ts")
                .attributes.members.map(({ name }) => name)
                .sort(),
        ).toEqual(["gone", "send"]);
        // A nested file under `__mocks__` is a helper, not the module's mock.
        expect(manualMocks(nodes, "src/__mocks__/legacy/db.ts")).toEqual([]);
        // A CommonJS module lists no name, or an open list when it also
        // writes ES exports: its mock is never judged.
        for (const path of ["src/ticker.js", "src/runner.js", "src/mixed.js"]) {
            const { exports, exports_open } = nodes.find(
                (node) => node.kind === "module" && node.evidence.path === path,
            ).attributes;
            expect(exports === undefined || exports_open === true).toBe(true);
        }
        expect(
            nodes.find(
                (node) =>
                    node.kind === "module" &&
                    node.evidence.path === "src/mixed.js",
            ).attributes,
        ).toMatchObject({ exports: ["a"], exports_open: true });
    });
});

describe("a manual mock's re-exports", () => {
    it("are the other module's names, never the mock's own", () => {
        const { nodes } = scan({
            "src/leaf.ts": "export const d = 1;\nexport const e = 1;\n",
            "src/mailer.ts": "export function send(): void {}\n",
            "src/__mocks__/mailer.ts": [
                "import { e } from '../leaf';",
                "export { d as leaf } from '../leaf';",
                "export * as tree from '../leaf';",
                "export { e as branch };",
                "const kept = 1;",
                "export { kept as stays };",
                "export const send = () => undefined;",
                "",
            ].join("\n"),
        });

        // A name exported from another module, named or as a namespace, or
        // imported and handed on, is not one the mock stands in with; a local
        // name exported under another is.
        expect(
            only(nodes, "src/__mocks__/mailer.ts")
                .attributes.members.map(({ name }) => name)
                .sort(),
        ).toEqual(["send", "stays"]);
    });
});
