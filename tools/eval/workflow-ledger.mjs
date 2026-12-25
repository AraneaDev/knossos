import { score, validScore } from "./workflow-score.mjs";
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
const version = (value) =>
    typeof value === "string" && /^\d+(?:\.\d+)+$/.test(value) ? value : null;
function summarize(unit, result, plan) {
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
    if (result.codexProfile) row.codexProfile = result.codexProfile;
    row.metrics = {
        costUsd,
        inputTokens,
        outputTokens,
        wallMs,
        toolCalls: calls.length,
        graphCalls: calls.filter((c) => c.name.startsWith("mcp__knossos__"))
            .length,
    };
    if (plan.stage === "candidate") {
        if (metrics.cacheReadTokens !== undefined) {
            row.metrics.cacheReadTokens = metrics.cacheReadTokens;
            row.metrics.cacheCreationTokens = metrics.cacheCreationTokens;
        }
        row.settings = plan.budgets[unit.client];
        row.sessions = result.sessions;
        row.outcomes = score(unit.task, result.answers);
    } else row.outcomes = evidence(unit.task, result);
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

export function validRow(row, unit, budget, paired = false, plan) {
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
    const subscription =
        unit.client === "codex" &&
        plan?.mode === "subscription" &&
        plan.codexProfile !== undefined;
    return (
        (subscription
            ? /^[a-f0-9]{64}$/.test(plan.codexProfile) &&
              row.codexProfile === plan.codexProfile &&
              costUsd === null &&
              inputTokens > 0 &&
              outputTokens > 0 &&
              wallMs > 0
            : row.codexProfile === undefined &&
              Number.isFinite(costUsd) &&
              costUsd >= 0 &&
              costUsd <= budget.budgetUsd) &&
        [inputTokens, outputTokens, wallMs, toolCalls, graphCalls].every(
            count,
        ) &&
        ((metrics.cacheReadTokens === undefined &&
            metrics.cacheCreationTokens === undefined) ||
            (count(metrics.cacheReadTokens) &&
                count(metrics.cacheCreationTokens) &&
                metrics.cacheReadTokens + metrics.cacheCreationTokens <=
                    inputTokens)) &&
        wallMs <= budget.timeoutMs &&
        graphCalls <= toolCalls &&
        (unit.condition === "none"
            ? row.graphVersion === null && graphCalls === 0
            : !!version(row.graphVersion)) &&
        (paired
            ? inputTokens > 0 &&
              outputTokens > 0 &&
              wallMs > 0 &&
              isDeepStrictEqual(row.settings, budget) &&
              Array.isArray(row.sessions) &&
              row.sessions.length === (unit.task === "rename" ? 2 : 1) &&
              row.sessions.every(
                  (s) => typeof s === "string" && /^[a-f0-9]{64}$/.test(s),
              ) &&
              (unit.condition === "none" ? toolCalls : graphCalls) >=
                  row.sessions.length &&
              validScore(unit.task, outcomes)
            : Object.entries(outcomeChecks[unit.task]).every(([key, valid]) =>
                  valid(outcomes[key]),
              ))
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
            return (
                !unit ||
                !validRow(
                    row,
                    unit,
                    plan.budgets[unit.client],
                    plan.stage === "candidate",
                    plan,
                )
            );
        })
    )
        throw Error("Invalid trial ledger");
    return rows;
}

export async function runBlock(
    { out, plan, checkouts, subscription, verify },
    invoke = runTrial,
) {
    if (
        invoke === runTrial &&
        ((plan.mode === "subscription") !== !!subscription ||
            (subscription &&
                (!subscription.account ||
                    plan.profile !== subscription.account)))
    )
        throw Error("Subscription mode mismatch");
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
                    ...(unit.client === "codex" &&
                    plan.mode === "subscription" &&
                    plan.codexProfile !== undefined
                        ? { codexProfile: plan.codexProfile }
                        : {}),
                    paired: plan.stage === "candidate",
                    subscription,
                    checkout: checkouts[unit.condition] ?? checkouts.original,
                    budget: plan.budgets[unit.client],
                    fixture,
                });
                if (result.status === "quota") break;
                const row = summarize(unit, result, plan);
                if (
                    !validRow(
                        row,
                        unit,
                        plan.budgets[unit.client],
                        plan.stage === "candidate",
                        plan,
                    )
                )
                    throw Error("Invalid trial result");
                await verify?.();
                rows.push(row);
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

// Keep prompts and answer keys out of the result ledger. Reverse the opening
// condition on repeat two so a given question sees both orders.
export function dependencySchedule(cases) {
    const units = [];
    for (let repeat = 1; repeat <= 3; repeat++) {
        for (const [i, { id, repo, kind, commit }] of cases.entries()) {
            const first = (i + repeat) % 2 === 1;
            for (const condition of first
                ? ["none", "bound"]
                : ["bound", "none"])
                units.push({ id, repo, kind, commit, repeat, condition });
        }
    }
    return units;
}
