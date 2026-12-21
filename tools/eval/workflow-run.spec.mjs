import { it, expect } from "vitest";
import { verdict, exitCode, trials } from "./workflow-run.mjs";

const original = "dc88ad0520c4c4a68ec74a63c42d58805d0d3d14";
const target = "App\\Price::cost";
const suggestion = {
    caseId: target + ":suggested",
    status: "ok",
    args: { from: target, to: "caller" },
    observations: { paths: 0 },
};
const control = {
    caseId: target + ":swapped",
    status: "ok",
    args: { from: "caller", to: target },
    observations: { paths: 1 },
};
it("unexpected regressions fail", () => {
    const check = (row, other, revision = original) =>
        verdict(revision, "trace", row, [row, other].filter(Boolean));
    const known = check(suggestion, control);
    const error = check({ ...suggestion, status: "transport-error" }, control);
    const fixed = check(
        { ...control, caseId: suggestion.caseId },
        { ...suggestion, caseId: control.caseId },
    );
    expect([known, error, fixed]).toEqual([
        "known-failure",
        "unexpected-failure",
        "unexpected-pass",
    ]);
    expect(exitCode([known, error])).toBe(1);
    expect(exitCode([known])).toBe(0);
    expect(check(suggestion)).toBe("unexpected-failure");
    expect(check(suggestion, { ...control, observations: { paths: 0 } })).toBe(
        "unexpected-failure",
    );
    expect(check(suggestion, control, "candidate")).toBe("unexpected-failure");
});
it("requires the specific wording and evidence", () => {
    const zero = "0 test files statically exercise the change.";
    const check = (caseId, obs) =>
        verdict(
            original,
            "self",
            {
                status: "ok",
                caseId,
                observations: { summary: zero, tests: [], wiring: [], ...obs },
            },
            [],
        );
    expect(
        check("unresolved", { unresolved: ["src/Scan/NoSuchFile.php"] }),
    ).toBe("known-failure");
    expect(check("unresolved", { unresolved: [] })).toBe("unexpected-failure");
    expect(
        check("deadline", {
            truncated: true,
            bounds: { truncation_reasons: ["time_limit"] },
            summary:
                zero +
                " The search was truncated (time_limit), so test files beyond that bound are not listed.",
        }),
    ).toBe("known-failure");
    expect(
        check("deadline", {
            truncated: true,
            bounds: { truncation_reasons: ["depth_horizon"] },
        }),
    ).toBe("unexpected-failure");
});

import { mkdtemp, rm } from "node:fs/promises";
import os from "node:os";
import path from "node:path";
import { prepareWorkflow, SIZING_WORKFLOW_IDS } from "./workflows.mjs";
import { probe } from "./probe.mjs";

function checkImpactMutations(fixture, rows, mutations) {
    for (const row of rows.filter((r) =>
        ["default", "limit-five"].includes(r.caseId),
    )) {
        const check = (r) => verdict("candidate", fixture, r, rows, true);
        expect(check(row)).toBe("pass");
        for (const [name, mutate] of Object.entries(mutations)) {
            const copy = globalThis.structuredClone(row);
            mutate(copy.observations);
            expect
                .soft(check(copy), row.caseId + ": " + name)
                .toBe("unexpected-failure");
        }
    }
}

it.each(SIZING_WORKFLOW_IDS)(
    "measures a real input in %s without assuming a flow exists",
    async (id) => {
        const root = await mkdtemp(path.join(os.tmpdir(), "size-probe-"));
        try {
            const fixture = await prepareWorkflow(id, root, 1);
            const rows = await probe({
                fixture,
                checkout: process.cwd(),
                transport: "2025-11-25",
            });
            expect(rows.map((r) => r.caseId)).toEqual([
                "scan",
                "default",
                "limit-five",
                "deadline",
                "unresolved",
            ]);
            expect(rows[1].observations.unresolved).toEqual([]);
            checkImpactMutations(id, rows, {
                invented(o) {
                    o.tests = ["tests/InventedTest.php"];
                    o.presentation.test_files = {
                        found: 1,
                        shown: 1,
                        more: false,
                    };
                    o.summary = "1 test file statically exercises the change.";
                },
                inventedWiring(o) {
                    o.wiring = ["tests/WiringTest.php"];
                    o.presentation.test_files_via_wiring = {
                        found: 1,
                        shown: 1,
                        more: false,
                    };
                    o.summary =
                        "1 test file reaches the change only through application wiring.";
                },
                wrongCount(o) {
                    o.summary = "1 test file statically exercises the change.";
                },
            });
        } finally {
            await rm(root, { recursive: true, force: true });
        }
    },
    20000,
);

it.each(["trace", ...SIZING_WORKFLOW_IDS])(
    "rejects false resolution in %s",
    (fixture) => {
        const missing = ["src/Scan/NoSuchFile.php"];
        const check = (unresolved, tests = [], revision = original) =>
            verdict(
                revision,
                fixture,
                {
                    caseId: "unresolved",
                    status: "ok",
                    observations: {
                        summary: "0 test files statically exercise the change.",
                        tests,
                        wiring: [],
                        unresolved,
                    },
                },
                [],
            );
        expect(check(missing)).toBe("known-failure");
        expect(check(missing, [], "candidate")).toBe("unexpected-failure");
        expect(exitCode([check([], ["tests/PriceTest.php"])])).toBe(1);
        expect(check(["other.php"])).toBe("unexpected-failure");
        expect(check(missing, ["tests/PriceTest.php"])).toBe(
            "unexpected-failure",
        );
    },
);

it("previews trials without touching a checkout or client", async () => {
    const args = { stage: "baseline", checkout: "missing", out: "missing" };
    const plan = await trials(args);
    expect(plan.units).toHaveLength(60);
    expect(plan.maxCostUsd).toBe(60);
    expect(plan.budgets.claude.timeoutMs).toBe(600000);
    await expect(trials({ ...args, stage: "candidate" })).rejects.toThrow(
        /original/,
    );
    await expect(
        trials({ ...args, execute: true }, { CI: "true" }),
    ).rejects.toThrow(/CI/);
    await expect(trials({ ...args, execute: true }, {})).rejects.toThrow(
        /model/,
    );
});

it.each(["trace", ...SIZING_WORKFLOW_IDS])(
    "waives only the original zero-result time limit wording in %s",
    (fixture) => {
        const zero = "0 test files statically exercise the change.";
        const timeout =
            zero +
            " The search was truncated (time_limit), so test files beyond that bound are not listed.";
        const check = (overrides, revision = original) =>
            verdict(
                revision,
                fixture,
                {
                    caseId: "deadline",
                    status: "ok",
                    observations: {
                        tests: [],
                        wiring: [],
                        unresolved: [],
                        truncated: true,
                        bounds: { truncation_reasons: ["time_limit"] },
                        summary: timeout,
                        ...overrides,
                    },
                },
                [],
            );
        expect(check({})).toBe("known-failure");
        expect(check({}, "candidate")).toBe("unexpected-failure");
        expect(check({ summary: "Timed out" })).toBe("unexpected-pass");
        expect(check({ summary: "Timed out" }, "candidate")).toBe(
            "unexpected-failure",
        );
        expect(
            check({
                tests: ["test.php"],
                summary: "1 test found before deadline",
            }),
        ).toBe("pass");
        expect(
            check({
                truncated: false,
                bounds: { truncation_reasons: [] },
                summary: zero,
            }),
        ).toBe(fixture === "trace" ? "unexpected-failure" : "pass");
        expect(
            check({
                truncated: false,
                bounds: { truncation_reasons: [] },
                tests: ["test.php"],
                summary: "1 test found",
            }),
        ).toBe("pass");
        expect(
            check({ truncated: false, bounds: { truncation_reasons: [] } }),
        ).toBe("unexpected-failure");
        expect(check({ summary: "Other error" })).toBe("unexpected-failure");
        expect(
            check({ bounds: { truncation_reasons: ["depth_horizon"] } }),
        ).toBe("unexpected-failure");
        expect(check({ unresolved: ["wrong.php"] })).toBe("unexpected-failure");
    },
);

it("requires v2 search coverage independently of display limits", () => {
    const make = (state, reasons, summary = "Time limit expired.") => ({
        schema_version: 2,
        answer: { state, reasons },
        summary,
        tests: [],
        wiring: [],
        unresolved: [],
        presentation: Object.fromEntries(
            ["test_files", "test_files_via_wiring"].map((k) => [
                k,
                { found: 0, shown: 0, more: false },
            ]),
        ),
    });
    const check = (observations, fixture = "trace", caseId = "deadline") =>
        verdict(
            "candidate",
            fixture,
            { caseId, status: "ok", observations },
            [],
        );
    const complete = make("complete", [], "0 tests found.");
    expect(check(complete)).toBe("unexpected-failure");
    expect(check(complete, "fan-in")).toBe("pass");
    expect(check(make("inconclusive", ["time_limit"]))).toBe("pass");
    expect(check(make("complete", ["time_limit"]))).toBe("unexpected-failure");
    expect(check(make("inconclusive", ["depth_horizon"]))).toBe(
        "unexpected-failure",
    );
    const partial = make(
        "partial",
        ["depth_horizon"],
        "At least 26 tests found.",
    );
    partial.tests = ["a.php"];
    partial.presentation.test_files = { found: 26, shown: 1, more: true };
    expect(check(partial, "self", "limit-five")).toBe("pass");
    expect(
        check({ ...partial, answer: complete.answer }, "self", "limit-five"),
    ).toBe("unexpected-failure");
    expect(
        check(
            make(
                "inconclusive",
                ["time_limit"],
                "Snapshot only (stale). 0 test files statically exercise the change. Time limit expired.",
            ),
        ),
    ).toBe("unexpected-failure");
    const unresolved = {
        ...make(
            "inconclusive",
            ["unresolved_files"],
            "None of the supplied paths resolved.",
        ),
        unresolved: ["src/Scan/NoSuchFile.php"],
    };
    expect(check(unresolved, "trace", "unresolved")).toBe("pass");
    expect(
        check(
            { ...unresolved, answer: complete.answer },
            "trace",
            "unresolved",
        ),
    ).toBe("unexpected-failure");
});

it("rejects original waivers in strict mode", async () => {
    expect(
        verdict(original, "trace", suggestion, [suggestion, control], true),
    ).toBe("unexpected-failure");
    const { strictSchedule, strictParity } =
        await import("./workflow-strict.mjs");
    expect(() => strictSchedule(original, [])).toThrow(/original/);
    expect(() => strictSchedule("candidate", [])).toThrow(/missing/i);
    const { parityProbe } = await import("./probe.mjs");
    const result = await parityProbe({ checkout: process.cwd(), strict: true });
    expect(() => strictParity(result)).not.toThrow();
    for (const corrupt of [
        (r) => r.profiles.pop(),
        (r) => delete r.answers.malformed,
        (r) => (r.answers.malformed.error.code = "OTHER"),
        (r) => (r.answers.mixed.answer.state = "complete"),
        (r) =>
            (r.answers.unresolved.summary =
                "0 test files statically exercise the change."),
        (r) => (r.answers.stale.snapshot_id = "refreshed"),
        (r) => (r.answers.stale.actions[0].args.refresh_if_stale = true),
        (r) =>
            r.answers.stale.actions.push({
                kind: "query",
                tool: "remove_project",
            }),
        (r) => delete r.answers.worker,
        (r) => (r.answers.worker.summary = "All clear."),
        (r) => (r.answers.after.data.items = []),
        (r) => (r.answers.after.data.items[0].line = 14),
        (r) => r.answers.page.data.rows.pop(),
        (r) => (r.answers.mixed.summary = "No tests are affected."),
        (r) =>
            (r.answers.mixed.data.test_files = Array(4).fill({
                path: "other.php",
            })),
        (r) =>
            (r.answers.mixed.data.test_files_via_wiring[0].path = "other.php"),
        (r) => (r.answers.after.summary = "All clear."),
        (r) => (r.answers.impact.actions[0].args.refresh_if_stale = true),
        (r) => (r.answers.impact.actions[0].args.project_id = "elsewhere"),
        (r) => (r.answers.impact.actions[0].kind = "refresh"),
        (r) => (r.answers.expired.actions[0].tool = "remove_project"),
        (r) => (r.answers.expired.actions[0].args.project_id = "other"),
        (r) => (r.answers.expired.actions[0].kind = "query"),
        (r) =>
            r.answers.expired.actions.push({
                kind: "query",
                tool: "remove_project",
            }),
    ]) {
        const copy = globalThis.structuredClone(result);
        corrupt(copy);
        expect.soft(() => strictParity(copy), String(corrupt)).toThrow();
    }
}, 60000);

it("requires a real source hop for every strict fixture replay", async () => {
    const root = await mkdtemp(path.join(os.tmpdir(), "strict-flow-"));
    try {
        const fixture = await prepareWorkflow("trace", root, 1);
        const rows = await probe({
            checkout: process.cwd(),
            fixture,
            transport: "2026-07-28",
            limits: { strict: true },
        });
        checkImpactMutations("trace", rows, {
            zero(o) {
                o.summary = "0 test files statically exercise the change.";
            },
            wrongWiringCount(o) {
                o.summary = o.summary.replace("1 more", "2 more");
            },
            missingMock(o) {
                o.tests = o.tests.filter(
                    (path) => path !== "tests/PriceMockTest.php",
                );
                o.presentation.test_files = { found: 3, shown: 3, more: false };
                o.summary = o.summary.replace("4 test", "3 test");
            },
            fabricated(o) {
                o.tests[o.tests.indexOf("tests/PriceMockTest.php")] =
                    "tests/InventedTest.php";
            },
            hiddenTests(o) {
                o.presentation.test_files = { found: 5, shown: 4, more: true };
            },
            hiddenWiring(o) {
                o.presentation.test_files_via_wiring = {
                    found: 2,
                    shown: 1,
                    more: true,
                };
            },
        });
        const replays = rows.filter((r) => r.caseId.endsWith(":suggested"));
        expect(replays).toHaveLength(6);
        for (const row of replays) {
            const check = () => verdict("candidate", "trace", row, rows, true);
            expect(check()).toBe("pass");
            const hops = row.observations.hops;
            for (const mutate of [
                (h) => (h.nodes[0] = "not-a-caller"),
                (h) => (h.evidence.path = "nonsense"),
                (h) => (h.evidence.start_line = 1),
                (h) => (h.evidence.end_line = 10000),
                (h) => (h.kind = "fabricated"),
                (h) => (h.target_id = "wrong"),
                (h) => (h.nodes[1] += "::invented"),
            ]) {
                row.observations.hops = globalThis.structuredClone(hops);
                mutate(row.observations.hops[0]);
                expect
                    .soft(check(), row.caseId + String(mutate))
                    .toBe("unexpected-failure");
            }
            row.observations.hops = [];
            expect(check()).toBe("unexpected-failure");
            row.observations.hops = hops;
            row.args = { ...row.args, refresh_if_stale: true };
            expect(check()).toBe("unexpected-failure");
        }
    } finally {
        await rm(root, { recursive: true, force: true });
    }
}, 30000);

it("validates the live continuation before dispatch", async () => {
    const { continuationArgs } = await import("./workflow-strict.mjs");
    const project_id = "fixture";
    const args = { project_id, cursor: "a".repeat(64) };
    const action = {
        kind: "query",
        tool: "continue_result",
        section: "test_files",
        args,
    };
    const handle = (...actions) =>
        continuationArgs({ project_id, actions }, project_id);
    expect(handle(action)).toEqual(args);
    expect(() => handle(action, action)).toThrow();
    for (const override of [
        { kind: "input" },
        { tool: "remove_project" },
        { section: "other" },
        { args: { ...args, project_id: "other" } },
        { args: { ...args, refresh_if_stale: true } },
        { args: { ...args, cursor: "<cursor>" } },
    ])
        expect(() => handle({ ...action, ...override })).toThrow();
});
