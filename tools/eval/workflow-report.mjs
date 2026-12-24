import { execFileSync } from "node:child_process";
import { readFile, writeFile, rename } from "node:fs/promises";
import { randomUUID } from "node:crypto";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { isDeepStrictEqual, parseArgs } from "node:util";
import {
    ORIGINAL,
    trialPlan,
    validRow,
    dependencySchedule,
} from "./workflow-ledger.mjs";
import { spread } from "./stats.mjs";

const inputs = {
    original: "original/manifest.json",
    baseline: "baseline/trials.json",
    candidate: "candidate/manifest.json",
    paired: "paired/trials.json",
};
const measures = [
    "success",
    "recovery",
    "missed",
    "falseClaims",
    "recall",
    "toolCalls",
    "graphCalls",
    "wallMs",
    "inputTokens",
    "outputTokens",
    "tokens",
    "costUsd",
];
const collect = (fn) =>
    Object.fromEntries(measures.map((key) => [key, fn(key)]));
const value = (u, k) => u.metrics?.[k] ?? u.outcomes?.[k];
const counts = (xs) =>
    Object.fromEntries(
        [...new Set(xs)].map((key) => [
            key,
            xs.filter((x) => x === key).length,
        ]),
    );
const sha = (x) => typeof x === "string" && /^[a-f0-9]{40}$/.test(x);
function verifiedPlan(plan, runner, candidate) {
    const models = {
        claude: plan?.budgets?.claude?.model,
        codex: plan?.budgets?.codex?.model,
    };
    if (
        typeof models.claude !== "string" ||
        typeof models.codex !== "string" ||
        !/^claude-[a-z0-9.-]*\d[a-z0-9.-]*$/.test(models.claude) ||
        !/^gpt-[a-z0-9.-]*\d[a-z0-9.-]*$/.test(models.codex)
    )
        return null;
    const canonical = {
        ...trialPlan("candidate", models, candidate),
        runner,
        mode: plan.mode,
    };
    if (plan.mode === "subscription" && /^[a-f0-9]{64}$/.test(plan.profile))
        canonical.profile = plan.profile;
    else if (plan.mode !== "api") return null;
    if (
        plan.mode === "subscription" &&
        typeof plan.codexProfile === "string" &&
        /^[a-f0-9]{64}$/.test(plan.codexProfile)
    )
        canonical.codexProfile = plan.codexProfile;
    return isDeepStrictEqual(plan, canonical) ? canonical : null;
}

const excluded = (unit, status) => ({
    ...unit,
    status,
    metrics: null,
    outcomes: null,
});
function accepted(unit, row, plan) {
    if (!row) return excluded(unit, "unavailable");
    if (!validRow(row, unit, plan.budgets[unit.client], true, plan))
        return excluded(unit, "invalid-evidence");
    if (row.status !== "ok") return excluded(unit, row.status);
    const { metrics: m, outcomes: o, clientVersion, graphVersion } = row;
    const {
        success,
        missed,
        falseClaims,
        recall,
        recovery,
        unsupportedClean,
        unverified,
    } = o;
    const {
        inputTokens,
        outputTokens,
        costUsd,
        wallMs,
        toolCalls,
        graphCalls,
    } = m;
    return {
        ...unit,
        status: "ok",
        clientVersion,
        graphVersion,
        settings: plan.budgets[unit.client],
        metrics: {
            inputTokens,
            outputTokens,
            costUsd,
            wallMs,
            toolCalls,
            graphCalls,
            tokens: inputTokens + outputTokens,
            ...(m.cacheReadTokens === undefined
                ? {}
                : {
                      cacheReadTokens: m.cacheReadTokens,
                      cacheCreationTokens: m.cacheCreationTokens,
                      uncachedInputTokens:
                          inputTokens -
                          m.cacheReadTokens -
                          m.cacheCreationTokens,
                  }),
        },
        outcomes: {
            success,
            missed,
            falseClaims,
            recall,
            recovery,
            unsupportedClean,
            unverified,
            ...(o.rejection ? { rejection: o.rejection } : {}),
        },
    };
}

function summarize(units) {
    const groups = [],
        pairs = [];
    for (const { client, task, condition, repeat } of units) {
        if (repeat !== 1) continue;
        const rows = units.filter(
            (u) => u.client === client && u.task === task,
        );
        const arm = rows.filter((u) => u.condition === condition);
        const valid = arm.filter((u) => u.status === "ok");
        groups.push({
            client,
            task,
            condition,
            n: valid.length,
            failures: valid.filter((u) => !u.outcomes.success).length,
            exclusions: counts(
                arm.filter((u) => u.status !== "ok").map((u) => u.status),
            ),
            metrics: collect((k) => spread(valid.map((u) => value(u, k)))),
        });
        if (condition === "candidate") continue;
        const candidate = rows.filter((u) => u.condition === "candidate");
        const matched = arm
            .map((u) => [u, candidate.find((c) => c.repeat === u.repeat)])
            .filter((pair) =>
                pair.every((u) => u.status === "ok" && !u.outcomes.unverified),
            );
        const deltas =
            matched.length === 3
                ? collect((k) => {
                      const differences = matched.map(([a, b]) =>
                          Number.isFinite(value(a, k)) &&
                          Number.isFinite(value(b, k))
                              ? value(b, k) - value(a, k)
                              : null,
                      );
                      return differences.every(Number.isFinite)
                          ? spread(differences)
                          : null;
                  })
                : null;
        pairs.push({
            client,
            task,
            against: condition,
            n: matched.length,
            deltas,
        });
    }
    return { groups, pairs };
}

export function pairedReport(ledger, runner, candidate) {
    const plan = verifiedPlan(ledger?.plan, runner, candidate);
    const schedule = trialPlan("candidate", {}, candidate).units;
    const valid =
        plan &&
        sha(runner) &&
        sha(candidate) &&
        candidate !== ORIGINAL &&
        Array.isArray(ledger.rows) &&
        ledger.rows.length <= schedule.length;
    const units = schedule.map((unit, i) =>
        valid
            ? accepted(unit, ledger.rows[i], plan)
            : excluded(unit, ledger ? "invalid-plan" : "unavailable"),
    );
    const sessions = new Map();
    const invalid = new Set();
    const versions = new Map();
    for (const [i, u] of units.entries()) {
        if (u.status !== "ok") continue;
        for (const id of ledger.rows[i].sessions) {
            if (sessions.has(id)) {
                invalid.add(sessions.get(id));
                invalid.add(u.client);
            }
            sessions.set(id, u.client);
        }
        for (const [key, version] of [
            [u.client, u.clientVersion],
            [u.condition, u.graphVersion],
        ]) {
            if (versions.has(key) && versions.get(key) !== version)
                invalid.add(key);
            versions.set(key, version);
        }
    }
    const blockers = [];
    if (units.some((u) => u.outcomes?.unsupportedClean))
        blockers.push("unsupported clean claim");
    if (units.some((u) => u.outcomes?.unverified))
        blockers.push("unverified answer");
    for (const [i, u] of units.entries())
        if (invalid.has(u.client) || invalid.has(u.condition))
            units[i] = excluded(schedule[i], "inconsistent-trace");
    const scored = units.filter((u) => u.status === "ok").length;
    const complete = scored === schedule.length;
    if (!complete) blockers.push("incomplete paired trials");
    const { groups, pairs } = summarize(units);
    for (const p of pairs) {
        const declines = [
            "success",
            "recall",
            "toolCalls",
            "tokens",
            "wallMs",
        ].filter((k) => {
            const summary = p.deltas?.[k];
            const delta = ["success", "recall"].includes(k)
                ? summary?.min
                : summary?.median;
            return ["success", "recall"].includes(k) ? delta < 0 : delta > 0;
        });
        if (declines.length)
            blockers.push(
                "investigate " +
                    p.client +
                    " " +
                    p.task +
                    " vs " +
                    p.against +
                    " " +
                    declines.join(", "),
            );
    }
    return {
        runner,
        candidate,
        original: ORIGINAL,
        inputs,
        mode: plan?.mode ?? null,
        planned: schedule.length,
        scored,
        complete,
        blocked: !!blockers.length,
        blockers,
        units,
        groups,
        pairs,
    };
}

async function load(file) {
    try {
        return JSON.parse(await readFile(file, "utf8"));
    } catch (error) {
        if (error.code === "ENOENT") return null;
        if (error instanceof SyntaxError) return { invalid: true };
        throw error;
    }
}
export async function workflowReport(run) {
    const root = fileURLToPath(new URL("../../", import.meta.url));
    const git = (...args) =>
        execFileSync("git", args, {
            cwd: root,
            encoding: "utf8",
            stdio: ["ignore", "pipe", "ignore"],
        }).trim();
    let runner = null;
    try {
        runner = git("rev-parse", "HEAD");
    } catch {
        /* no Git in a source-only CI image */
    }
    const data = {};
    for (const [key, file] of Object.entries(inputs))
        data[key] = await load(path.join(run, file));
    const candidate =
        data.candidate === null ? runner : data.candidate.target?.commit;
    const report = pairedReport(
        data.paired,
        runner,
        sha(candidate) ? candidate : null,
    );
    report.references = {
        original:
            data.original?.target?.commit === ORIGINAL &&
            data.original?.complete === true,
        baseline: Array.isArray(data.baseline?.rows)
            ? data.baseline.rows.length
            : null,
        candidate:
            data.candidate?.complete === true &&
            data.candidate?.runner?.commit === runner,
    };
    if (!runner) report.blockers.push("runner unavailable");
    else if (git("status", "--porcelain", "--untracked-files=no"))
        report.blockers.push("dirty runner");
    if (data.candidate && !report.references.candidate)
        report.blockers.push("invalid candidate manifest");
    report.blocked = report.blockers.length > 0;
    return report;
}

function markdown(report) {
    const lines = [
        "# Paired workflows",
        "",
        report.scored +
            " of " +
            report.planned +
            " scored. " +
            (report.blocked ? "Blocked." : "Complete.") +
            " Three repeats cannot establish superiority or authorize release.",
        "",
        "Runner " +
            report.runner +
            ", candidate " +
            (report.candidate ?? "unknown") +
            ", original " +
            ORIGINAL +
            ".",
        "",
        ...report.blockers.map((b) => "- " + b),
        "",
        "## Measurements",
        "",
        "Median [min, max]. Deltas subtract matched control from candidate. A dash means unavailable.",
        "",
    ];
    const fmt = (m) => (m ? m.median + " [" + m.min + ", " + m.max + "]" : "—");
    for (const g of report.groups) {
        const pair = report.pairs.find(
            (p) =>
                p.client === g.client &&
                p.task === g.task &&
                p.against === g.condition,
        );
        lines.push(
            "### " + [g.client, g.task, g.condition].join(" "),
            "",
            g.n +
                " scored, " +
                g.failures +
                " failures. Exclusions " +
                JSON.stringify(g.exclusions) +
                ".",
            "",
            "| Measure | Observed | Paired delta |",
            "| --- | --- | --- |",
            ...measures.map(
                (k) =>
                    "| " +
                    k +
                    " | " +
                    fmt(g.metrics[k]) +
                    " | " +
                    fmt(pair?.deltas?.[k]) +
                    " |",
            ),
            "",
        );
    }
    return lines.join("\n");
}

if (
    process.argv[1] &&
    path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)
) {
    const {
        values: { run },
    } = parseArgs({ options: { run: { type: "string" } } });
    if (!run) throw Error("Expected --run DIR");
    const report = await workflowReport(run);
    for (const [ext, body] of [
        ["json", JSON.stringify(report, null, 2) + "\n"],
        ["md", markdown(report)],
    ]) {
        const dest = path.join(run, "workflow-report." + ext);
        const temp = dest + "." + randomUUID();
        await writeFile(temp, body, { mode: 0o600, flag: "wx" });
        await rename(temp, dest);
    }
    console.log(
        JSON.stringify({
            scored: report.scored,
            planned: report.planned,
            blockers: report.blockers,
        }),
    );
    process.exitCode = Number(report.blocked);
}

const dependencyMeasures = [
    "inputTokens",
    "outputTokens",
    "cacheReadTokens",
    "cacheCreationTokens",
    "wallMs",
    "nativeCalls",
    "graphCalls",
    "replyBytes",
    "queries",
];
function totals(rows) {
    const sum = {
        sessions: rows.length,
        correct: 0,
        adopted: 0,
        unverified: 0,
    };
    for (const k of dependencyMeasures) sum[k] = 0;
    for (const row of rows) {
        for (const k of dependencyMeasures) sum[k] += row.metrics[k];
        sum.correct += Number(row.success);
        sum.adopted += Number(row.used);
        sum.unverified += Number(row.unverified);
    }
    sum.tokens = sum.inputTokens + sum.outputTokens;
    sum.withoutReads = sum.tokens - sum.cacheReadTokens;
    sum.uncachedInput =
        sum.inputTokens - sum.cacheReadTokens - sum.cacheCreationTokens;
    return sum;
}
function comparison(rows) {
    const none = totals(rows.filter((x) => x.condition === "none")),
        bound = totals(rows.filter((x) => x.condition === "bound"));
    let faster = 0,
        lower = 0;
    for (let i = 0; i < rows.length; i += 2) {
        const [a, b] =
            rows[i].condition === "none"
                ? [rows[i], rows[i + 1]]
                : [rows[i + 1], rows[i]];
        if (b.metrics.wallMs < a.metrics.wallMs) faster++;
        if (
            b.metrics.inputTokens + b.metrics.outputTokens <
            a.metrics.inputTokens + a.metrics.outputTokens
        )
            lower++;
    }
    return { none, bound, faster, lower };
}
// Supply independently verified cases and the pinned run settings. Partial
// ledgers can show progress in the UI but never produce a decision.
export function dependencyReport(cases, rows, run) {
    const schedule = dependencySchedule(cases);
    const seen = new Set();
    if (
        rows.length !== schedule.length ||
        cases.length !== 16 ||
        new Set(cases.map((c) => c.id)).size !== 16 ||
        !/^[0-9a-f]{40}$/.test(run.revision) ||
        !/^[0-9a-f]{64}$/.test(run.digest) ||
        !run.version ||
        !run.model ||
        !run.effort
    )
        throw Error("Invalid dependency plan");
    for (const [i, row] of rows.entries()) {
        const m = row.metrics;
        if (
            !Object.entries({ ...schedule[i], ...run }).every(
                ([k, v]) => row[k] === v,
            ) ||
            row.status !== "ok" ||
            typeof row.success !== "boolean" ||
            typeof row.unverified !== "boolean" ||
            !/^[a-f0-9]{64}$/.test(row.session) ||
            seen.has(row.session) ||
            !dependencyMeasures.every(
                (k) => Number.isSafeInteger(m[k]) && m[k] >= 0,
            ) ||
            !m.wallMs ||
            !m.inputTokens ||
            !m.outputTokens ||
            m.cacheReadTokens + m.cacheCreationTokens > m.inputTokens ||
            row.available !== (row.condition === "bound") ||
            row.used !== m.graphCalls > 0 ||
            (row.used && !row.available) ||
            !(m.nativeCalls + m.graphCalls) ||
            (row.used
                ? !m.replyBytes || m.queries < m.graphCalls
                : m.replyBytes || m.queries)
        )
            throw Error("Invalid dependency evidence");
        seen.add(row.session);
    }
    const groupBy = (key) =>
        Object.fromEntries(
            [...new Set(rows.map((r) => r[key]))].map((value) => [
                value,
                comparison(rows.filter((r) => r[key] === value)),
            ]),
        );
    const tasks = groupBy("id"),
        repos = groupBy("repo"),
        groups = groupBy("kind");
    let pass = rows.every((r) => r.success && !r.unverified);
    for (const [kind, count] of Object.entries({
        "two-hop": 8,
        direct: 4,
        impact: 4,
    })) {
        const selected = cases.filter((x) => x.kind === kind);
        if (selected.length !== count) throw Error("Invalid workload mix");
        const group = groups[kind];
        const { none, bound } = group;
        const limit = kind === "two-hop" ? 90 : 105;
        group.wins = selected.filter(({ id }) => {
            const t = tasks[id];
            return (
                t.bound.tokens < t.none.tokens && t.bound.wallMs < t.none.wallMs
            );
        }).length;
        group.pass =
            bound.tokens * 100 <= none.tokens * limit &&
            bound.wallMs * 100 <= none.wallMs * limit &&
            (kind !== "two-hop" ||
                (bound.adopted > 0 && group.wins > count / 2));
        pass = pass && group.pass;
    }
    return { pass, groups, tasks, repos, overall: comparison(rows) };
}
