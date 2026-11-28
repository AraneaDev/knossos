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
