import { expect, it } from "vitest";
import { replayCase } from "./corpus-query.mjs";
import { scoreCorpus } from "./corpus-report.mjs";

const keysSha256 = "f".repeat(64);
const tests = (...paths) => ({ test_files: paths.map((path) => ({ path })) });
const resolve = { name: "run", path: "app", line: 2 };

/** Create reviewed cases for synthetic sources. */
function key(id, expected, extra = {}) {
    return {
        id,
        target: id,
        commit: "c".repeat(40),
        query: { tool: "test_impact", args: { files: ["app"] } },
        expected,
        excluded: [],
        unknown: false,
        exhaustive: true,
        ...extra,
    };
}

/** Exercise the real transport recorder against a synthetic responder. */
async function run(cases, analyzer, answer, prefix = "project") {
    const rows = [];
    for (const { id, query, commit, target } of cases)
        for (const mode of ["cold", "warm", "incremental"])
            for (const transport of ["cli", "mcp"]) {
                const { tool } = query;
                const snapshot =
                    "scan_" + (mode === "incremental" ? "a" : "f").repeat(64);
                const data = answer(id, mode, transport);
                const schema = {
                    response_profile: true,
                    refresh_if_stale: true,
                };
                const tools = new Map(
                    data === undefined
                        ? []
                        : [
                              [tool, schema],
                              ["find_component", schema],
                          ],
                );
                const project_id = prefix + "-" + target;
                const ctx = { snapshot, project_id, transport, tools };
                const result = await replayCase(ctx, query, async (name) => {
                    if (data === null) throw Error("failed dispatch");
                    const payload =
                        name === "find_component"
                            ? {
                                  data: {
                                      components: [
                                          { id: "s", display_name: "run" },
                                      ],
                                  },
                                  evidence: [
                                      {
                                          component_id: "s",
                                          path: "app",
                                          start_line: 2,
                                      },
                                  ],
                              }
                            : { data };
                    return {
                        bytes: 10,
                        envelope: {
                            project_id,
                            snapshot_id: snapshot,
                            schema_version: 2,
                            answer: { state: data.state ?? "complete" },
                            ...payload,
                        },
                    };
                });
                rows.push({
                    analyzer,
                    caseId: id,
                    target,
                    commit,
                    project_id,
                    index: "/tmp/synthetic/" + analyzer + target + snapshot,
                    snapshot,
                    transport,
                    mode,
                    ...result,
                });
            }
    return { analyzer, rows, keysSha256, comparisons: [] };
}

/** Prepare two independently recorded builds for each key. */
async function builds(cases, before, after = before) {
    return {
        keysSha256,
        cases,
        original: await run(cases, "a".repeat(40), before),
        candidate: await run(cases, "b".repeat(40), after),
    };
}

it("retains repository regressions despite aggregate gains and checks top five independently", async () => {
    const cases = [key("small", ["test:a"]), key("big", ["test:a", "test:b"])];
    const all = ["a", "b", "c", "d", "e", "f"];
    const input = await builds(
        cases,
        (id) => (id === "small" ? tests(...all) : tests()),
        (id) => (id === "small" ? tests(...all.toReversed()) : tests("a", "b")),
    );
    const { candidate, regressions } = scoreCorpus(input);
    expect(candidate.groups).toHaveLength(12);
    expect(candidate.groups[0]).toMatchObject({
        target: "small",
        caseIds: ["small"],
        matched: 1,
        missed: 0,
        falsePositives: 5,
        recall: 1,
        precision: 1 / 6,
        topFive: { hits: 0, total: 1, recall: 0 },
    });
    expect(regressions).toHaveLength(6);
    expect(
        regressions.every(
            (r) => r.target === "small" && r.reasons.includes("topFive"),
        ),
    ).toBe(true);
});

it("counts repeated sites and leaves unreviewed output unjudged even when exclusions are known", async () => {
    const site = "site:app:4";
    const cases = [
        key("partial", [site, site], {
            exhaustive: false,
            excluded: ["site:app:8"],
            query: { tool: "list_usages", resolve, args: {} },
        }),
    ];
    const { candidate } = scoreCorpus(
        await builds(cases, () => ({
            usages: [4, 8, 7].map((start_line) => ({
                path: "app",
                start_line,
            })),
        })),
    );
    expect(candidate.rows[0]).toMatchObject({
        matched: [site],
        missed: [site],
        falsePositives: ["site:app:8"],
        unjudged: ["site:app:7"],
        precision: null,
        recall: 0.5,
    });
    expect(candidate.groups[0].precision).toBeNull();
});

it("separates dynamic unknowns, absent files, no tests and legitimate negative controls", async () => {
    const unknown = { unknown: true, exhaustive: false };
    const cases = [
        key("dynamic", [], {
            ...unknown,
            query: { tool: "impact_analysis", resolve, args: {} },
        }),
        key("absent", ["unresolved:app"], { excluded: ["clean"] }),
        key("miss", ["test:a"]),
        key("bounded", [], unknown),
        key("negative", ["clean"]),
    ];
    const { candidate } = scoreCorpus(
        await builds(cases, (id) =>
            id === "dynamic"
                ? { dependants: [] }
                : id === "bounded"
                  ? { ...tests(), state: "inconclusive" }
                  : tests(),
        ),
    );
    const row = (id) => candidate.rows.find((r) => r.caseId === id);
    for (const id of ["dynamic", "absent", "miss"])
        expect(row(id).unsupportedClaims).toEqual(["clean"]);
    expect(row("dynamic")).toMatchObject({ unresolved: true, recall: null });
    expect(row("bounded")).toMatchObject({
        unresolved: true,
        unsupportedClaims: [],
    });
    expect(row("negative")).toMatchObject({
        unresolved: false,
        unsupportedClaims: [],
        matched: ["clean"],
    });
});

it("keeps unavailable legacy history distinct from errors, shallow zeros and unknown metrics", async () => {
    const cases = ["zero", "failed", "unknown"].map((id) =>
        key(id, ["commits:2"], {
            unknown: true,
            exhaustive: false,
            query: { tool: "file_history", args: { path: "app" } },
        }),
    );
    const { original, candidate, regressions } = scoreCorpus(
        await builds(
            cases,
            () => undefined,
            (id) =>
                id === "failed"
                    ? null
                    : { activity: { commit_count: id === "zero" ? 0 : null } },
        ),
    );
    expect(original.groups[0]).toMatchObject({
        unsupported: 1,
        failed: 0,
        recall: null,
        missed: 0,
    });
    expect(candidate.rows[0]).toMatchObject({
        unsupportedClaims: ["commits:0"],
        unresolved: true,
    });
    expect(candidate.groups.find((g) => g.target === "failed")).toMatchObject({
        unsupported: 0,
        failed: 1,
        missed: 1,
    });
    expect(candidate.rows.find((r) => r.caseId === "unknown")).toMatchObject({
        unsupportedClaims: [],
        missed: ["commits:2"],
    });
    expect(regressions).toEqual([]);
});

it("recomputes parity, checks the schedule and rejects observations detached from transcripts", async () => {
    const input = await builds(
        [key("scope", ["test:a"])],
        () => tests("a"),
        (_, mode, transport) =>
            tests(mode === "warm" && transport === "mcp" ? "b" : "a"),
    );
    const result = scoreCorpus(input);
    expect(
        result.candidate.comparisons.filter((c) => !c.matching),
    ).toHaveLength(2);
    expect(result.regressions).toHaveLength(1);
    expect(result.regressions[0]).toMatchObject({
        mode: "warm",
        transport: "mcp",
        reasons: expect.arrayContaining(["missed", "falsePositives", "parity"]),
    });
    input.candidate.rows[0].facts = [];
    expect(() => scoreCorpus(input)).toThrow(/observation/);
    input.candidate.rows.shift();
    expect(() => scoreCorpus(input)).toThrow(/schedule/);
});

it("groups only like tasks, retaining unreviewed output and separate wiring evidence", async () => {
    const cases = [
        key("one", ["test:a"], { target: "shared" }),
        key("two", ["test:b", "test:c"], {
            target: "shared",
            exhaustive: false,
        }),
        key("calls", [], {
            target: "shared",
            query: { tool: "list_usages", resolve, args: {} },
        }),
    ];
    const { candidate } = scoreCorpus(
        await builds(cases, (id) => {
            if (id === "calls") return { usages: [] };
            if (id === "one") return tests("a");
            return {
                ...tests("b", "other"),
                test_files_via_wiring: [{ path: "c" }],
            };
        }),
    );
    expect(candidate.groups).toHaveLength(12);
    expect(candidate.groups[0]).toMatchObject({
        caseIds: ["one", "two"],
        expected: 3,
        observed: 3,
        matched: 2,
        missed: 1,
        unjudged: 1,
        precision: null,
        topFive: { hits: 2, total: 3, recall: 2 / 3 },
    });
    expect(candidate.rows.find((r) => r.caseId === "two").wiring).toEqual([
        "c",
    ]);
    expect(candidate.rows.find((r) => r.caseId === "calls")).toMatchObject({
        unsupportedClaims: [],
        recall: null,
        precision: null,
    });
});

it("reports lost individual evidence even with unchanged counts and reordered rows", async () => {
    const input = await builds(
        [key("swap", ["test:a", "test:b"])],
        () => tests("a", "c"),
        () => tests("b", "d"),
    );
    input.candidate.rows.reverse();
    const { regressions } = scoreCorpus(input);
    expect(regressions).toHaveLength(6);
    expect(regressions[0].reasons).toEqual(["missed", "falsePositives"]);
});

it("keeps a failed dispatch and a lost capability visible even for empty keys", async () => {
    const cases = [
        key("none", [], { query: { tool: "list_usages", resolve, args: {} } }),
    ];
    const input = await builds(
        cases,
        () => ({ usages: [] }),
        (_, mode) => (mode === "warm" ? null : undefined),
    );
    const { regressions, candidate } = scoreCorpus(input);
    expect(regressions).toHaveLength(6);
    expect(regressions.every((r) => r.reasons.includes("status"))).toBe(true);
    expect(candidate.groups.find((g) => g.mode === "warm")).toMatchObject({
        answered: 0,
        failed: 1,
        unsupported: 0,
    });
});

it("cannot hide a recorded query as an unsupported tool", async () => {
    const input = await builds([key("scope", ["test:a"])], () => tests("a"));
    input.original.rows[0].status = "unsupported";
    expect(() => scoreCorpus(input)).toThrow(/unsupported/);
});

it("reports lost conclusive answers while permitting corrections of unsafe clean claims", async () => {
    const query = { tool: "list_usages", resolve, args: {} };
    const input = await builds(
        [key("none", [], { query }), key("unsafe", ["site:app:4"], { query })],
        () => ({ usages: [] }),
        () => ({ usages: [], state: "inconclusive" }),
    );
    const { original, candidate, regressions } = scoreCorpus(input);
    expect(original.rows.every((row) => !row.unresolved)).toBe(true);
    expect(candidate.rows.every((row) => row.unresolved)).toBe(true);
    expect(
        original.rows.find((row) => row.caseId === "unsafe").unsupportedClaims,
    ).toEqual(["clean"]);
    expect(regressions).toHaveLength(6);
    for (const loss of regressions)
        expect(loss).toMatchObject({ caseId: "none", reasons: ["unresolved"] });
});

it("rejects changing the project identity within a build or across builds", async () => {
    const cases = [key("identity", ["test:a"])];
    const answer = () => tests("a");
    const input = await builds(cases, answer);
    const changed = await run(
        cases,
        input.candidate.analyzer,
        answer,
        "changed",
    );
    input.candidate.rows.splice(4, 2, ...changed.rows.slice(4));
    expect(() => scoreCorpus(input)).toThrow(/project/);
    input.candidate = changed;
    expect(() => scoreCorpus(input)).toThrow(/project/);
});

it("rejects indexes shared across builds", async () => {
    const input = await builds([key("identity", ["test:a"])], () => tests("a"));
    input.candidate.rows.forEach(
        (row, i) => (row.index = input.original.rows[i].index),
    );
    expect(() => scoreCorpus(input)).toThrow(/index/);
});

it("requires a project identity even for unsupported and failed attempts", async () => {
    const input = await builds(
        [key("identity", [])],
        () => undefined,
        () => null,
    );
    expect(() => scoreCorpus(input)).not.toThrow();
    for (const run of [input.original, input.candidate]) {
        const row = run.rows[0];
        const id = row.project_id;
        delete row.project_id;
        expect(() => scoreCorpus(input)).toThrow(/project/);
        row.project_id = id;
    }
});
