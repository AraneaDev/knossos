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
