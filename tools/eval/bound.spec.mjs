import { it, expect, vi } from "vitest";
import { inspect, tool } from "./bound.mjs";
import { checkedTrace } from "./workflow-trace.mjs";
const scope = { project: "p", snapshot: "s" };
const envelope = (data, changes = {}) => ({
    project_id: "p",
    snapshot_id: "s",
    answer: { state: "complete", reasons: [] },
    freshness: { state: "fresh" },
    data,
    ...changes,
});
it.each([
    {},
    null,
    { project_id: "other", symbol: "Cart" },
    { symbol: "Cart", refresh_if_stale: true },
    { files: ["../src/file.php"] },
    { files: ["/tmp/mine"] },
    { files: ["src/A.php"], max_depth: 20 },
    { symbol: "" },
])("denies invalid or unscoped inputs %#", async (args) => {
    const call = vi.fn();
    await expect(inspect(args, scope, call)).rejects.toThrow();
    expect(call).not.toHaveBeenCalled();
});
it("combines callers, mock findings and structural and wiring tests without discovery", async () => {
    const replies = [
        { target: "C::f", usages: [{ path: "a.php", start_line: 1 }] },
        { resolved: { file: "c.php" }, doubles: [] },
        {
            changed_files: ["c.php"],
            unresolved_files: [],
            test_files: [{ path: "test.php" }],
            test_files_via_wiring: [{ path: "wire.php" }],
        },
    ];
    const call = vi.fn(async () => envelope(replies.shift()));
    const r = await inspect({ symbol: "C::f" }, scope, call);
    expect(call.mock.calls.map((x) => x[0])).toEqual([
        "list_usages",
        "verify_test_doubles",
        "test_impact",
    ]);
    for (const [, args] of call.mock.calls)
        expect(args).toMatchObject({
            project_id: "p",
            refresh_if_stale: false,
        });
    expect(r.tests.test_files[0].path).toBe("test.php");
    expect(r.tests.test_files_via_wiring[0].path).toBe("wire.php");
    expect(r.callers.usages[0].start_line).toBe(1);
    expect(JSON.stringify(tool).length).toBeLessThan(800);
});
it.each([
    { project_id: "q" },
    { snapshot_id: "old" },
    { freshness: { state: "stale" } },
])("rejects foreign or stale evidence %#", async (patch) => {
    await expect(
        inspect({ files: ["c.php"] }, scope, async () => envelope({}, patch)),
    ).rejects.toThrow();
});
it("requires a proof of the bound tool and snapshot for the experimental trace", () => {
    const init = {
        type: "system",
        subtype: "init",
        session_id: "s1",
        plugins: [],
    };
    const run = (snapshot, proof) =>
        checkedTrace(
            [
                init,
                {
                    type: "assistant",
                    message: {
                        model: "m",
                        content: [
                            {
                                type: "tool_use",
                                id: "id",
                                name: "mcp__knossos__inspect_change",
                                input: { symbol: "C" },
                            },
                        ],
                    },
                },
                {
                    type: "user",
                    message: {
                        content: [
                            {
                                type: "tool_result",
                                tool_use_id: "id",
                                content: JSON.stringify(proof),
                            },
                        ],
                    },
                },
                { type: "result" },
            ],
            init,
            { model: "m", project: "p", boundSnapshot: snapshot },
        );
    const good = {
        project_id: "p",
        snapshot_id: "s",
        callers: { state: "complete" },
    };
    expect(run("s", good)).toBeTruthy();
    expect(run("s", { ...good, project_id: "q" })).toBeNull();
    expect(run("other", good)).toBeNull();
    expect(run(undefined, good)).toBeNull();
});

it("keeps ordinary function callers without a type-only mock lookup", async () => {
    const call = vi.fn(async () =>
        envelope({ usages: [{ path: "a.ts", start_line: 4 }] }),
    );
    const r = await inspect({ symbol: "parse" }, scope, call);
    expect(call.mock.calls[0][1]).toMatchObject({
        symbol: "parse",
        edge_kinds: ["calls"],
        response_profile: "full",
    });
    expect(r.callers.usages[0].start_line).toBe(4);
    expect(call).toHaveBeenCalledTimes(1);
});
it("checks a same-name declaration and queries only the evidenced ID", async () => {
    const call = vi.fn(async (name) => {
        if (name === "find_component")
            return envelope(
                {
                    components: [
                        { id: "a", display_name: "parse" },
                        { id: "b", display_name: "parse" },
                    ],
                },
                {
                    evidence: [
                        { component_id: "a", path: "other.rs", start_line: 12 },
                        {
                            component_id: "b",
                            path: "src/lib.rs",
                            start_line: 12,
                        },
                    ],
                },
            );
        return envelope({ usages: [{ path: "src/use.rs", start_line: 30 }] });
    });
    const args = {
        symbol: "parse",
        declaration: { path: "src/lib.rs", line: 12 },
    };
    const r = await inspect(args, scope, call);
    expect(r.callers.usages[0].start_line).toBe(30);
    expect(call.mock.calls[1][1]).toMatchObject({
        symbol: "b",
        project_id: "p",
        refresh_if_stale: false,
    });
    expect(call.mock.calls.map((x) => x[0])).toEqual([
        "find_component",
        "list_usages",
    ]);
});
it("does not guess at missing or ambiguous declarations", async () => {
    const call = vi.fn(async () =>
        envelope({ components: [] }, { evidence: [] }),
    );
    const r = await inspect(
        { symbol: "parse", declaration: { path: "src/use.ts", line: 4 } },
        scope,
        call,
    );
    expect(r.callers.state).toBe("inconclusive");
    expect(call.mock.calls.every(([name]) => name === "find_component")).toBe(
        true,
    );
});
it.each([
    { path: "../src/a", line: 4 },
    { path: "src/a", line: 0 },
    { path: "src/a", line: 1, project_id: "q" },
])("rejects unsafe declaration %#", async (declaration) => {
    const call = vi.fn();
    await expect(
        inspect({ symbol: "f", declaration }, scope, call),
    ).rejects.toThrow();
    expect(call).not.toHaveBeenCalled();
});

it("retains duplicate call sites in smaller tables and leaves short answers alone", async () => {
    const { present } = await import("./bound.mjs");
    const row = {
        path: "a.rs",
        start_line: 12,
        end_line: 12,
        kind: "calls",
        confidence: "certain",
        source: "f",
        test: false,
    };
    const original = {
        callers: {
            state: "complete",
            usages: [row, row, { ...row, source: "g" }],
        },
        tests: { test_files: [{ path: "a.rs" }] },
        warnings: ["Static only"],
    };
    const view = present(original);
    const { columns, rows } = view.callers.usages;
    expect(
        rows.map((values) =>
            Object.fromEntries(columns.map((k, i) => [k, values[i]])),
        ),
    ).toEqual(original.callers.usages);
    expect(view.tests.test_files).toEqual(original.tests.test_files);
    expect(view.warnings).toEqual(original.warnings);
    expect(JSON.stringify(view).length).toBeLessThan(
        JSON.stringify(original).length,
    );
});
it("does not turn a rejected optional double lookup into a lost caller result", async () => {
    const r = await inspect({ symbol: "A::f" }, scope, async (name) => {
        if (name === "verify_test_doubles")
            throw Object.assign(Error("not a type"), {
                code: "KNOSSOS_INVALID_ARGUMENT",
            });
        return envelope({ usages: [{ path: "p", start_line: 4 }] });
    });
    expect(r.callers.usages).toHaveLength(1);
    expect(r.mocks.state).toBe("inconclusive");
    await expect(
        inspect({ symbol: "A::f" }, scope, async (name) =>
            name === "verify_test_doubles"
                ? envelope({}, { snapshot_id: "other" })
                : envelope({ usages: [] }),
        ),
    ).rejects.toThrow();
});
it.each([
    { caller_depth: 2, files: ["a.php"] },
    { caller_depth: 3, symbol: "f" },
])("rejects invalid trace depth or missing symbol", async (args) => {
    await expect(inspect(args, scope, vi.fn())).rejects.toThrow("Invalid");
});
it("checks snapshot on every caller hop", async () => {
    const call = vi
        .fn()
        .mockResolvedValueOnce(
            envelope({
                target: { id: "a", canonical_name: "a" },
                usages: [
                    {
                        kind: "calls",
                        confidence: "certain",
                        source: {
                            id: "b",
                            canonical_name: "b",
                            kind: "function",
                        },
                        path: "a.py",
                        start_line: 2,
                    },
                ],
            }),
        )
        .mockResolvedValueOnce(envelope({}, { snapshot_id: "changed" }));
    await expect(
        inspect({ symbol: "a", caller_depth: 2 }, scope, call),
    ).rejects.toThrow("Unverified graph");
});
