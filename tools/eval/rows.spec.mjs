import { expect, test } from "vitest";
import { wholeRows } from "./rows.mjs";

test("a row gets the stated values back and keeps its own", () => {
    const data = {
        row_defaults: { kind: "calls", test: false },
        usages: [{ start_line: 3 }, { start_line: 4, end_line: 6, test: true }],
    };
    expect(wholeRows(data).usages).toEqual([
        { kind: "calls", test: false, start_line: 3, end_line: 3 },
        { kind: "calls", test: true, start_line: 4, end_line: 6 },
    ]);
    expect(data.usages[0]).toEqual({ start_line: 3 });
});

test("defaults keyed by list reach a nested list and no other", () => {
    const data = {
        row_defaults: { "static_impact.dependants": { via: "calls" } },
        static_impact: { dependants: [{ node: "A::run" }] },
        usages: [{ source: "B::go" }],
    };
    const whole = wholeRows(data);
    expect(whole.static_impact.dependants).toEqual([
        { via: "calls", node: "A::run" },
    ]);
    expect(whole.usages).toEqual([{ source: "B::go" }]);
});

test("an answer without stated values is returned as it is", () => {
    const data = { usages: [] };
    expect(wholeRows(data)).toBe(data);
});
