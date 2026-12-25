import { expect, it } from "vitest";
import { compact } from "./compact-view.mjs";
import { replay } from "./compact.mjs";
import { WORKFLOW_IDS } from "./workflows.mjs";
import { legacy, current } from "./probe-client.mjs";

it.each([legacy, current])(
    "scores independent compact and full reads for every workflow (%s)",
    async (protocol) => {
        const rows = await replay(protocol, 24301);
        expect(rows.map((r) => r.task)).toEqual(WORKFLOW_IDS);
        for (const row of rows) {
            expect(row.success).toBe(1);
            expect(row.compactBytes).toBeLessThan(row.defaultBytes);
            expect(row.calls).toBeGreaterThan(0);
        }
        expect(rows.find((r) => r.task === "rename").turns).toBe(2);
        expect(rows.find((r) => r.task === "recover").states).toEqual([
            "inconclusive",
            "partial",
            "complete",
            "complete",
        ]);
    },
    60000,
);

it("falls back on unknown tools, stale evidence, and abbreviated pages", () => {
    const base = {
        schema_version: 2,
        answer: { state: "complete", reasons: [] },
        freshness: { state: "fresh" },
        data: { usages: [] },
        presentation: { usages: { more: false } },
    };
    expect(compact("other", base)).toBe(base);
    for (const change of [
        { freshness: { state: "stale" } },
        { presentation: { usages: { more: true } } },
        { schema_version: 3 },
        { error: { code: "error" } },
    ]) {
        const result = { ...base, ...change };
        expect(compact("list_usages", result)).toBe(result);
    }
});
