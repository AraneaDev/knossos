import assert from "node:assert/strict";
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

const lead = (id) => edge(id, { confidence: "probable" });
const run = async (g, prior = 0) => {
    const called = [];
    const r = await traceCallers("a", { prior, leftOut: 0 }, async (_, q) => {
        called.push(q.symbol);
        return {
            answer: { state: "complete" },
            data: { target: node(q.symbol), usages: g[q.symbol] || [] },
        };
    });
    return { ...r, called };
};
it("probable first hop keeps confirmed second hop out of verified rows", async () => {
    const r = await run({ a: [lead("b"), lead("b")], b: [edge("c")] });
    assert.deepEqual(r.called, ["a", "b"]);
    assert.equal(r.state, "partial");
    assert.deepEqual(r.usages, []);
    assert.deepEqual(
        r.leads.map((x) => [x.hop, x.caller, x.path_confidence]),
        [
            [1, "b", "probable"],
            [1, "b", "probable"],
            [2, "c", "probable"],
        ],
    );
});
it("never spend the final request on an uncertain path ahead of a certain one", async () => {
    const r = await run({ a: [lead("b"), edge("c")], c: [edge("d")] }, 10);
    assert.deepEqual(r.called, ["a", "c"]);
    assert.equal(r.usages.length, 2);
    assert.ok(r.reasons.includes("request_limit"));
});
it("mixed paths to one caller expand once using confirmed evidence", async () => {
    const r = await run({
        a: [lead("b"), edge("b")],
        b: [edge("c"), lead("d")],
    });
    assert.deepEqual(r.called, ["a", "b"]);
    assert.deepEqual(
        r.usages.map((x) => x.caller),
        ["b", "c"],
    );
    assert.deepEqual(
        r.leads.map((x) => x.caller),
        ["b", "d"],
    );
});
it("preserve 100 confirmed sites before any probable lead", async () => {
    const r = await run({
        a: [lead("b"), edge("c")],
        c: Array(99).fill(edge("d")),
    });
    assert.equal(r.usages.length, 100);
    assert.ok(!r.leads?.length);
    assert.ok(r.reasons.includes("site_limit"));
});
it("never expand unsupported dispatch", async () => {
    const r = await run({
        a: [
            edge("b", { confidence: "possible" }),
            edge("c", { confidence: "probable", via_supertype: true }),
            edge("d", { confidence: "probable", kind: "imports" }),
        ],
    });
    assert.deepEqual(r.called, ["a"]);
    assert.ok(!r.leads?.length);
    assert.equal(r.state, "partial");
});
it("limits both hops to the requested file without traversing unrelated calls", async () => {
    const fn = vi.fn(async (_, q) =>
        reply(q.symbol, [
            edge("outside", { path: "other.rs" }),
            edge(q.symbol === "a" ? "b" : "c", {
                path: "src/lib.rs",
                confidence: "probable",
            }),
        ]),
    );
    const result = await trace(fn, { callerFile: "src/lib.rs" });
    expect(result.leads.map((x) => x.caller)).toEqual(["b", "c"]);
    expect(result.caller_file).toBe("src/lib.rs");
    expect(fn).toHaveBeenCalledTimes(2);
});
it("offers bounded qualified names for ambiguous targets without guessing", async () => {
    const r = await trace(async () => ({
        answer: { state: "inconclusive", reasons: ["ambiguous_target"] },
        data: {
            ambiguous: true,
            candidates: Array.from({ length: 20 }, (_, i) =>
                node("m" + i + "::f"),
            ),
        },
    }));
    expect(r.choices).toHaveLength(8);
    expect(r.choices[0]).toBe("m0::f");
    expect(r.state).toBe("inconclusive");
    expect(r.usages).toEqual([]);
});
