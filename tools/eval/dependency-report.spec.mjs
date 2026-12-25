import { expect, it } from "vitest";
import { dependencyReport } from "./workflow-report.mjs";
import { dependencySchedule } from "./workflow-ledger.mjs";
function experiment() {
    const cases = Array.from({ length: 16 }, (_, i) => ({
        id: "case" + i,
        kind: i < 8 ? "two-hop" : i < 12 ? "direct" : "impact",
        repo: "r" + (i % 3),
        commit: "b".repeat(40),
    }));
    const run = {
        revision: "a".repeat(40),
        model: "m",
        effort: "high",
        digest: "e".repeat(64),
        version: "1.2.3",
    };
    const rows = dependencySchedule(cases).map((unit, i) => {
        const bound = unit.condition === "bound",
            v = bound ? (unit.kind === "two-hop" ? 90 : 105) : 100;
        return {
            ...unit,
            ...run,
            session: String(i).padStart(64, "0"),
            status: "ok",
            success: true,
            unverified: false,
            available: bound,
            used: bound,
            metrics: {
                inputTokens: v - 1,
                outputTokens: 1,
                cacheReadTokens: 20,
                cacheCreationTokens: 5,
                wallMs: v,
                nativeCalls: 1,
                graphCalls: +bound,
                replyBytes: +bound,
                queries: +bound,
            },
        };
    });
    return { cases, rows, run };
}
it("accepts inclusive thresholds with verified complete pairs", () => {
    const { cases, rows, run } = experiment();
    const report = dependencyReport(cases, rows, run);
    expect(report.pass).toBe(true);
    expect(report.groups["two-hop"].wins).toBe(8);
    expect(report.groups.direct.bound.tokens).toBe(1260);
    expect(report.groups.impact.bound.withoutReads).toBe(1020);
    for (const index of [1, 17, 25]) {
        const changed = globalThis.structuredClone(rows);
        changed[index].metrics.wallMs++;
        expect(dependencyReport(cases, changed, run).pass).toBe(false);
    }
});
it.each([
    { revision: "wrong" },
    { version: "other" },
    { commit: "old" },
    { effort: "low" },
    { status: "contaminated" },
    { session: "0".repeat(64) },
    { used: false },
])("rejects incompatible evidence %j", (patch) => {
    const { cases, rows, run } = experiment();
    Object.assign(rows[1], patch);
    expect(() => dependencyReport(cases, rows, run)).toThrow();
});
it("refuses incomplete or empty measurements", () => {
    const { cases, rows, run } = experiment();
    expect(() => dependencyReport(cases, rows.slice(1), run)).toThrow();
    rows[0].metrics.wallMs = 0;
    expect(() => dependencyReport(cases, rows, run)).toThrow();
});
it("retains non-users and denies a win without adoption or correctness", () => {
    const { cases, rows, run } = experiment();
    rows[1].success = false;
    expect(dependencyReport(cases, rows, run).pass).toBe(false);
    rows[1].success = true;
    for (const x of rows) {
        x.used = false;
        Object.assign(x.metrics, { graphCalls: 0, replyBytes: 0, queries: 0 });
    }
    const report = dependencyReport(cases, rows, run);
    expect(report.groups["two-hop"].bound.sessions).toBe(24);
    expect(report.pass).toBe(false);
});
