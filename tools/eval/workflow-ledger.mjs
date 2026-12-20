import { randomUUID } from "node:crypto";
import { mkdtemp, readFile, rename, rm, writeFile } from "node:fs/promises";
import os from "node:os";
import path from "node:path";
import { isDeepStrictEqual } from "node:util";
import { GRAPH_TOOLS, REPOSITORY_TOOLS, runTrial } from "./clients.mjs";
import { acquireLock } from "./lock.mjs";
import { WORKFLOW_IDS, prepareWorkflow } from "./workflows.mjs";
const workflow = JSON.parse(
    await readFile(new URL("../../benchmarks/workflows.json", import.meta.url)),
);

export const ORIGINAL = "dc88ad0520c4c4a68ec74a63c42d58805d0d3d14";

export function trialPlan(stage, models, candidate = null) {
    if (!["baseline", "candidate"].includes(stage))
        throw Error("Expected stage baseline or candidate");
    const builds = { none: null, original: ORIGINAL };
    if (stage === "candidate") builds.candidate = candidate;
    const conditions = Object.keys(builds);
    const budgets = {};
    const units = [];
    const tools = { none: REPOSITORY_TOOLS };
    const enabled = [
        ...REPOSITORY_TOOLS,
        ...GRAPH_TOOLS.map((name) => "mcp__knossos__" + name),
    ];
    for (const condition of conditions.slice(1)) tools[condition] = enabled;
    for (const client of ["claude", "codex"]) {
        budgets[client] = {
            model: models[client] ?? null,
            effort: "high",
            budgetUsd: 1,
            timeoutMs: 600000,
        };
        for (const task of WORKFLOW_IDS) {
            for (let repeat = 1; repeat <= 3; repeat++) {
                for (let offset = 0; offset < conditions.length; offset++) {
                    const condition =
                        conditions[(repeat - 1 + offset) % conditions.length];
                    units.push({
                        client,
                        condition,
                        build: builds[condition],
                        task,
                        repeat,
                        fixtureDigest: workflow.fixtures[task],
                    });
                }
            }
        }
    }
    return {
        version: 1,
        stage,
        seed: workflow.seed,
        budgets,
        tools,
        units,
        maxCostUsd: units.reduce(
            (sum, u) => sum + budgets[u.client].budgetUsd,
            0,
        ),
    };
}

// Literal evidence coverage only. No answer text, paths or client payloads persist.
function evidence(task, { answers: [first, second], expected: e }) {
    const mentions = (paths) => paths.filter((p) => first.includes(p)).length;
    const cited = (answer, { path, lines }) =>
        answer
            .split("\n")
            .some(
                (line) =>
                    line.includes(path) &&
                    new RegExp("\\b" + lines[0] + "\\b").test(line),
            );
    const checks = () => ({ testPaths: mentions(e.relevantTests) });
    switch (task) {
        case "trace":
            return {
                callerLocations: e.callers.filter((c) => cited(first, c))
                    .length,
            };
        case "select":
            return {
                ...checks(),
                mockPath: first.includes(e.mockEvidence.path),
                wiringPaths: mentions(e.wiringTests),
            };
        case "rename":
            return {
                ...checks(),
                callerPaths: mentions(e.callers.map((c) => c.path)),
                brokenMock: cited(second, e.brokenMock),
            };
        case "recover":
            return {
                unknownInput: first.includes(e.unknownInput),
                correctedPath: first.includes(e.correctedPath),
                leaf: first.includes(e.leaf.path),
                deepTests: mentions(e.deeperTests),
            };
        case "review":
            return {
                ...checks(),
                changedDependants: mentions(e.changedDependants),
                historicalPaths: mentions(e.historicalOnly.map((h) => h.path)),
            };
        default:
            throw Error("Unknown workflow");
    }
}
const version = (value) => (/^\d+(?:\.\d+)+$/.test(value) ? value : null);
function summarize(unit, result) {
    const { clientVersion, graphVersion, metrics, records } = result;
    const row = {
        ...unit,
        status: result.status,
        clientVersion: version(clientVersion),
        graphVersion: version(graphVersion),
        metrics: null,
        outcomes: null,
    };
    if (result.status !== "ok") {
        // Contamination details can include client-provided registration names.
        row.reason = [
            "client isolation or version unavailable",
            "isolated Claude API credential unavailable",
            "graph preparation unavailable",
            "graph build changed",
            "unverified graph version",
            "session unavailable",
            "fixture verification failed",
            "transcript verification failed",
        ].includes(result.reason)
            ? result.reason
            : result.status;
        return row;
    }
    if ((result.build ?? null) !== unit.build) {
        return { ...row, status: "contaminated", reason: "unexpected build" };
    }
    const { costUsd, inputTokens, outputTokens, wallMs } = metrics;
    const calls = records.flatMap((r) => r.toolCalls);
    row.metrics = {
        costUsd,
        inputTokens,
        outputTokens,
        wallMs,
        toolCalls: calls.length,
        graphCalls: calls.filter((c) => c.name.startsWith("mcp__knossos__"))
            .length,
    };
    row.outcomes = evidence(unit.task, result);
    return row;
}

async function checkpoint(file, plan, rows) {
    const tmp = file + "." + randomUUID();
    await writeFile(tmp, JSON.stringify({ plan, rows }, null, 2) + "\n", {
        flag: "wx",
        mode: 0o600,
    });
    await rename(tmp, file);
}
const count = (n) => Number.isSafeInteger(n) && n >= 0;
const flag = (value) => typeof value === "boolean";
const outcomeChecks = {
    trace: { callerLocations: count },
    select: { testPaths: count, mockPath: flag, wiringPaths: count },
    rename: { testPaths: count, callerPaths: count, brokenMock: flag },
    recover: {
        unknownInput: flag,
        correctedPath: flag,
        leaf: flag,
        deepTests: count,
    },
    review: {
        testPaths: count,
        changedDependants: count,
        historicalPaths: count,
    },
};

function validRow(row, unit, budget) {
    if (!row || Object.keys(unit).some((key) => unit[key] !== row[key]))
        return false;
    const { status, metrics, outcomes } = row;
    if (status !== "ok")
        return (
            [
                "unavailable",
                "contaminated",
                "timeout",
                "failed",
                "budget",
                "missing-usage",
            ].includes(status) &&
            metrics === null &&
            outcomes === null &&
            typeof row.reason === "string" &&
            row.reason.length > 0
        );
    if (!metrics || !outcomes || !version(row.clientVersion)) return false;
    const {
        costUsd,
        inputTokens,
        outputTokens,
        wallMs,
        toolCalls,
        graphCalls,
    } = metrics;
    return (
        Number.isFinite(costUsd) &&
        costUsd >= 0 &&
        costUsd <= budget.budgetUsd &&
        [inputTokens, outputTokens, wallMs, toolCalls, graphCalls].every(
            count,
        ) &&
        wallMs <= budget.timeoutMs &&
        graphCalls <= toolCalls &&
        (unit.condition === "none"
            ? row.graphVersion === null && graphCalls === 0
            : !!version(row.graphVersion)) &&
        Object.entries(outcomeChecks[unit.task]).every(([key, valid]) =>
            valid(outcomes[key]),
        )
    );
}

async function resume(file, plan) {
    let saved;
    try {
        saved = JSON.parse(await readFile(file, "utf8"));
    } catch (error) {
        if (error.code !== "ENOENT") throw error;
        await checkpoint(file, plan, []);
        return [];
    }
    if (!isDeepStrictEqual(saved.plan, plan))
        throw Error("Trial plan changed. Use a fresh output directory.");
    const { rows } = saved;
    if (
        !Array.isArray(rows) ||
        rows.some((row, index) => {
            const unit = plan.units[index];
            return !unit || !validRow(row, unit, plan.budgets[unit.client]);
        })
    )
        throw Error("Invalid trial ledger");
    return rows;
}

export async function runBlock({ out, plan, checkouts }, invoke = runTrial) {
    const file = path.join(out, "trials.json");
    const release = await acquireLock(file + ".lock");
    try {
        const rows = await resume(file, plan);
        for (const unit of plan.units.slice(rows.length)) {
            const root = await mkdtemp(
                path.join(os.tmpdir(), "workflow-trial-"),
            );
            try {
                const fixture = await prepareWorkflow(
                    unit.task,
                    root,
                    plan.seed,
                );
                if (fixture.manifestDigest !== unit.fixtureDigest)
                    throw Error("Fixture drift: " + unit.task);
                const result = await invoke({
                    ...unit,
                    checkout: checkouts[unit.condition] ?? checkouts.original,
                    budget: plan.budgets[unit.client],
                    fixture,
                });
                rows.push(summarize(unit, result));
                await checkpoint(file, plan, rows);
            } finally {
                await rm(root, { recursive: true, force: true });
            }
        }
        return rows;
    } finally {
        await release();
    }
}
