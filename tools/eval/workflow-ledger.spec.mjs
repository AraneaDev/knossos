import { it, expect } from "vitest";
import { mkdtemp, readFile, rm, writeFile } from "node:fs/promises";
import os from "node:os";
import path from "node:path";
import { applyWorkflowEdit, verifyWorkflowState } from "./workflows.mjs";
import { trialPlan, runBlock } from "./workflow-ledger.mjs";

const models = { claude: "claude-test-1", codex: "gpt-test-1" };
it("resumes a balanced block", async () => {
    const plan = trialPlan("baseline", models);
    expect(plan.units).toHaveLength(60);
    expect(new Set(plan.units.map((u) => JSON.stringify(u))).size).toBe(60);
    expect(
        plan.units
            .filter((u) => u.task === "rename" && u.client === "claude")
            .map((u) => u.condition),
    ).toEqual(["none", "original", "original", "none", "none", "original"]);
    const rename = plan.units.findIndex((u) => u.task === "rename");
    plan.units = plan.units.slice(rename - 1, rename + 2);
    const out = await mkdtemp(path.join(os.tmpdir(), "ledger-test-"));
    const args = { out, plan, checkouts: { original: "original" } };
    let previous;
    try {
        await expect(
            runBlock(args, async ({ task, fixture }) => {
                if (task !== "rename")
                    return { status: "unavailable", reason: "SECRET" };
                previous = fixture.project;
                await applyWorkflowEdit(fixture);
                throw Error("interrupt");
            }),
        ).rejects.toThrow("interrupt");
        await expect(
            runBlock({ ...args, plan: { ...plan, budgets: {} } }, () => {
                throw Error("unexpected invocation");
            }),
        ).rejects.toThrow(/plan/);
        const rows = await runBlock(
            args,
            async ({ task, fixture, condition }) => {
                expect(task).toBe("rename");
                expect(fixture.project).not.toBe(previous);
                await verifyWorkflowState(fixture);
                if (condition === "original")
                    return { status: "contaminated", metrics: { costUsd: 1 } };
                return {
                    status: "ok",
                    clientVersion: "1.2.3",
                    metrics: {
                        costUsd: 0.1,
                        inputTokens: 2,
                        outputTokens: 1,
                        wallMs: 100,
                        extra: "SECRET",
                    },
                    answers: ["SECRET", "tests/PriceMockTest.php:13"],
                    records: [],
                    expected: JSON.parse(await readFile(fixture.scoringPath)),
                };
            },
        );
        expect(rows.map((r) => r.status)).toEqual([
            "unavailable",
            "ok",
            "contaminated",
        ]);
        expect(rows[0].metrics).toBeNull();
        expect(rows[1].outcomes.brokenMock).toBe(true);
        expect(rows[2].metrics).toBeNull();
        expect(
            await readFile(path.join(out, "trials.json"), "utf8"),
        ).not.toContain("SECRET");
        await runBlock(args, () => {
            throw Error("repeated");
        });
    } finally {
        await rm(out, { recursive: true, force: true });
    }
});
it("rotates all three conditions for each candidate task", () => {
    const plan = trialPlan("candidate", models, "a".repeat(40));
    expect(plan.units).toHaveLength(90);
    expect(
        plan.units
            .filter((u) => u.task === "trace" && u.client === "codex")
            .map((u) => u.condition),
    ).toEqual([
        "none",
        "original",
        "candidate",
        "original",
        "candidate",
        "none",
        "candidate",
        "none",
        "original",
    ]);
});

it("rejects a mismatched enabled build without retaining usage", async () => {
    const plan = trialPlan("baseline", models);
    plan.units = plan.units.slice(1, 2);
    const out = await mkdtemp(path.join(os.tmpdir(), "ledger-build-"));
    try {
        const rows = await runBlock(
            { out, plan, checkouts: { original: "original" } },
            async () => ({
                status: "ok",
                build: "wrong",
                metrics: { costUsd: 1 },
            }),
        );
        expect(rows[0]).toMatchObject({
            status: "contaminated",
            metrics: null,
            outcomes: null,
        });
    } finally {
        await rm(out, { recursive: true, force: true });
    }
});

it("rejects malformed completed rows before resuming", async () => {
    const plan = trialPlan("baseline", models);
    plan.units = plan.units.slice(0, 1);
    const out = await mkdtemp(path.join(os.tmpdir(), "ledger-invalid-"));
    const args = { out, plan, checkouts: {} };
    const metrics = {
        costUsd: 0.1,
        inputTokens: 2,
        outputTokens: 1,
        wallMs: 50,
        toolCalls: 1,
        graphCalls: 0,
    };
    const row = {
        ...plan.units[0],
        status: "ok",
        clientVersion: "1.2.3",
        graphVersion: null,
        metrics,
        outcomes: { callerLocations: 0 },
    };
    const resume = async (changes) => {
        await writeFile(
            path.join(out, "trials.json"),
            JSON.stringify({ plan, rows: [{ ...row, ...changes }] }),
        );
        return runBlock(args, () => {
            throw Error("repeated");
        });
    };
    try {
        expect(await resume({})).toEqual([row]);
        for (const changes of [
            { status: "bogus", metrics: null, outcomes: null },
            { status: "unavailable", outcomes: null, reason: "unavailable" },
            { metrics: undefined },
            { outcomes: null },
            { outcomes: {} },
            { metrics: { ...metrics, inputTokens: -1 } },
            { metrics: { ...metrics, costUsd: "0" } },
            { metrics: { ...metrics, wallMs: undefined } },
            { metrics: { ...metrics, graphCalls: 2 } },
        ])
            await expect(resume(changes)).rejects.toThrow(
                "Invalid trial ledger",
            );
    } finally {
        await rm(out, { recursive: true, force: true });
    }
});

import { dependencySchedule } from "./workflow-ledger.mjs";
it("counterbalances condition order within and across repeats", () => {
    const cases = [{ id: "a" }, { id: "b" }];
    const plan = dependencySchedule(cases);
    expect(plan.map((x) => x.condition)).toEqual([
        "none",
        "bound",
        "bound",
        "none",
        "bound",
        "none",
        "none",
        "bound",
        "none",
        "bound",
        "bound",
        "none",
    ]);
    expect(
        plan
            .filter((x) => x.id === "a" && x.condition === "none")
            .map((x) => x.repeat),
    ).toEqual([1, 2, 3]);
});
