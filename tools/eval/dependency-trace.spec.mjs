import { expect, it, vi } from "vitest";
import { traceCallers } from "./dependency-trace.mjs";
const node = (id) => ({ id, canonical_name: id, kind: "function" });
const edge = (id, changes = {}) => ({
    kind: "calls",
    confidence: "certain",
    source: node(id),
    path: "a.py",
    start_line: 4,
    ...changes,
});
const reply = (id, usages = []) => ({
    data: { target: node(id), usages },
    answer: { state: "complete" },
});
const trace = (fn, options = {}) =>
    traceCallers("a", { leftOut: 0, ...options }, fn);
it("keeps all sites and expands each caller ID once through diamonds and cycles", async () => {
    const graph = { a: ["b", "b", "c", "a"], b: ["d"], c: ["d", "a"] };
    const fn = vi.fn(async (_, q) =>
        reply(
            q.symbol,
            graph[q.symbol].map((x) => edge(x)),
        ),
    );
    const result = await trace(fn);
    expect(fn.mock.calls.map((x) => x[1].symbol)).toEqual(["a", "b", "c"]);
    expect(result.state).toBe("complete");
    expect(result.usages.map((x) => [x.hop, x.caller, x.callee])).toEqual([
        [1, "b", "a"],
        [1, "b", "a"],
        [1, "c", "a"],
        [1, "a", "a"],
        [2, "d", "b"],
        [2, "d", "c"],
        [2, "a", "c"],
    ]);
});
it.each([
    { source: { canonical_name: "b" } },
    { confidence: "possible" },
    { via_supertype: "C" },
    { kind: "imports" },
    { start_line: null },
    { source: node("") },
])("refuses unsupported edges %j", async (change) => {
    const fn = vi.fn(async () => reply("a", [edge("b", change)]));
    expect((await trace(fn)).state).toBe("partial");
    expect(fn).toHaveBeenCalledTimes(1);
});
it("does not choose among ambiguous targets", async () => {
    const fn = vi.fn(async () => ({
        answer: { state: "inconclusive", reasons: ["ambiguous_target"] },
        data: { ambiguous: true, candidates: [node("b"), node("c")] },
    }));
    expect(await trace(fn)).toMatchObject({
        state: "inconclusive",
        reasons: ["ambiguous_target"],
    });
    expect(fn).toHaveBeenCalledTimes(1);
});
it("rejects a resolved caller with a different ID", async () => {
    await expect(
        trace(async (_, q) =>
            q.symbol === "a" ? reply("a", [edge("b")]) : reply("c"),
        ),
    ).rejects.toThrow("identity");
});
it("reports omitted source, truncation and incomplete evidence", async () => {
    const r = await trace(
        async () => ({
            ...reply("a"),
            presentation: { usages: { more: true } },
            answer: { state: "partial", reasons: ["redacted"] },
        }),
        { leftOut: 1 },
    );
    expect(r.state).toBe("partial");
    expect(r.reasons).toEqual(
        expect.arrayContaining(["omitted_files", "truncated", "redacted"]),
    );
});
it("limits upstream requests including prior resolution", async () => {
    const fn = vi.fn(async (_, q) =>
        reply(
            q.symbol,
            q.symbol === "a"
                ? Array.from({ length: 15 }, (_, i) => edge("b" + i))
                : [],
        ),
    );
    const r = await trace(fn, { prior: 2 });
    expect(fn).toHaveBeenCalledTimes(10);
    expect(r.reasons).toContain("request_limit");
});
it("bounds all sites across both hops", async () => {
    const r = await trace(async (_, q) =>
        reply(
            q.symbol,
            q.symbol === "a"
                ? [edge("b")]
                : Array.from({ length: 100 }, () => edge("c")),
        ),
    );
    expect(r.usages).toHaveLength(100);
    expect(r.reasons).toContain("site_limit");
});
