import { expect, it } from "vitest";
import { validateCases } from "./dependency-cases.mjs";
const pins = { demo: "a".repeat(40) };
const one = {
    id: "c1",
    repo: "demo",
    commit: pins.demo,
    kind: "two-hop",
    prompt: "Find indirect uses of convert",
    expected: ["src/a.py:3", "src/a.py:3"],
    excluded: ["src/b.py:9"],
};
it("preserves invocation multiplicity", () => {
    expect(validateCases([one], pins)[0].expected).toEqual([
        "src/a.py:3",
        "src/a.py:3",
    ]);
});
it.each([
    { commit: "b".repeat(40) },
    { repo: "missing" },
    { kind: "other" },
    { id: "../hi" },
    { expected: [] },
    { excluded: [] },
    { expected: ["src/b.py:9"] },
    { expected: ["../a:4"] },
    { excluded: ["/src/b.py:1"] },
    { prompt: "See src/a.py" },
    { prompt: "Check src/b.py:9" },
    { prompt: " " },
    { expected: ["src/a.py:0"] },
    {
        kind: "impact",
        expected: ["tests/a.py", "tests/a.py"],
        excluded: ["tests/b.py"],
    },
])("rejects invalid case %j", (patch) => {
    expect(() => validateCases([{ ...one, ...patch }], pins)).toThrow();
});
it("requires unique ids and normalized prompts", () => {
    for (const patch of [
        { id: "c2", prompt: " FIND  indirect uses of convert " },
        { prompt: "Other" },
    ])
        expect(() =>
            validateCases([one, { ...one, ...patch }], pins),
        ).toThrow();
});
it("validates the frozen workload mix", () => {
    const rows = Array.from({ length: 16 }, (_, i) => ({
        ...one,
        id: "t" + i,
        repo: "demo" + (i % 3),
        prompt: "Task " + i,
        kind: i < 8 ? "two-hop" : i < 12 ? "direct" : "impact",
        ...(i < 12
            ? {}
            : { expected: ["tests/test_a.py"], excluded: ["tests/test_b.py"] }),
    }));
    const refs = { demo0: pins.demo, demo1: pins.demo, demo2: pins.demo };
    expect(validateCases(rows, refs, { full: true })).toHaveLength(16);
    expect(() => validateCases(rows.slice(1), refs, { full: true })).toThrow();
    expect(() =>
        validateCases(
            rows.map((x) => ({ ...x, repo: "demo0" })),
            refs,
            { full: true },
        ),
    ).toThrow();
});
