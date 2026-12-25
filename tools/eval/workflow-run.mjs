import {
    subscriptionOptions,
    pinSubscription,
} from "./workflow-subscription.mjs";
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import {
    appendFile,
    mkdir,
    mkdtemp,
    readFile,
    rm,
    writeFile,
} from "node:fs/promises";
import os from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { parseArgs } from "node:util";
import { ORIGINAL, runBlock, trialPlan } from "./workflow-ledger.mjs";
import { provenance } from "./provenance.mjs";
import {
    strictParity,
    strictSchedule,
    strictEvidence,
} from "./workflow-strict.mjs";
import { probe, parityProbe, selfTargets } from "./probe.mjs";
import { prepareWorkflow, SIZING_WORKFLOW_IDS } from "./workflows.mjs";

const runner = fileURLToPath(new URL("../../", import.meta.url));
const config = await readFile(path.join(runner, "benchmarks/workflows.json"));
const plan = JSON.parse(config);
const failure = "unexpected-failure";
const zero = "0 test files statically exercise the change.";

function direction(row, rows) {
    const target = row.caseId.slice(0, -":suggested".length);
    const control = rows.find((r) => r.caseId === target + ":swapped");
    if (
        control?.status !== "ok" ||
        control.args.from !== row.args.to ||
        control.args.to !== row.args.from
    )
        return failure;
    const symbol = rows.find((r) => r.caseId === target + ":impact")?.args
        .symbol;
    const endpoints = new Set([target, ...(symbol ? [symbol] : [])]);
    const forward = row.observations.paths,
        reverse = control.observations.paths;
    if (
        ![forward, reverse].every((n) => Number.isSafeInteger(n) && n >= 0) ||
        endpoints.has(row.args.to) === endpoints.has(row.args.from)
    )
        return failure;
    if (endpoints.has(row.args.to) && forward > 0) return "pass";
    return endpoints.has(row.args.from) && forward === 0 && reverse > 0
        ? "defect"
        : failure;
}

function coverage(o, caseId, fixture, count) {
    for (const [key, list] of [
        ["test_files", o.tests],
        ["test_files_via_wiring", o.wiring],
    ]) {
        const c = o.presentation?.[key];
        if (
            !Number.isSafeInteger(c?.found) ||
            c.shown !== list.length ||
            c.found < c.shown ||
            c.more !== Boolean(c.found > c.shown)
        )
            return false;
    }
    const { state, reasons } = o.answer;
    if (state !== "complete" && /\b0 test files?\b/i.test(o.summary))
        return false;
    if (caseId === "unresolved")
        return (
            state === "inconclusive" &&
            reasons.length === 1 &&
            reasons[0] === "unresolved_files"
        );
    if (caseId === "deadline" && reasons.length)
        return (
            reasons.length === 1 &&
            reasons[0] === "time_limit" &&
            state ===
                (count > 0 || o.bounds?.edges_examined > 0
                    ? "partial"
                    : "inconclusive")
        );
    if (fixture === "self" && caseId !== "deadline")
        return (
            state === "partial" &&
            reasons.length === 1 &&
            reasons[0] === "depth_horizon"
        );
    return state === "complete" && reasons.length === 0;
}

function check(fixture, row, rows) {
    const { caseId, observations: o } = row;
    if (row.status !== "ok" || !o) return failure;
    if (row.beforeDispatch)
        return caseId === "deadline" &&
            row.snapshot === null &&
            o.answer?.state === "inconclusive" &&
            o.answer.reasons?.length === 1 &&
            o.answer.reasons[0] === "time_limit" &&
            /deadline|time limit/i.test(o.summary)
            ? "pass"
            : failure;
    if (caseId.endsWith(":suggested")) return direction(row, rows);
    if (!["default", "limit-five", "deadline", "unresolved"].includes(caseId))
        return "pass";
    if (
        !Array.isArray(o.tests) ||
        !Array.isArray(o.wiring) ||
        typeof o.summary !== "string" ||
        !o.summary
    )
        return failure;
    const count = o.tests.length + o.wiring.length;
    if (o.schema_version === 2 && !coverage(o, caseId, fixture, count))
        return failure;
    if (caseId === "limit-five" && count > 5) return failure;
    if (["default", "limit-five"].includes(caseId)) {
        if (
            o.unresolved?.length !== 0 ||
            (["self", "trace"].includes(fixture) && count === 0)
        )
            return failure;
    }
    if (caseId === "unresolved") {
        if (
            count ||
            !Array.isArray(o.unresolved) ||
            o.unresolved.length !== 1 ||
            o.truncated ||
            o.unresolved[0] !== "src/Scan/NoSuchFile.php"
        )
            return failure;
        if (o.summary === zero) return "defect";
        return /unresolved|could not resolve|not resolved|did not resolve|none of the supplied paths resolved/i.test(
            o.summary,
        )
            ? "pass"
            : failure;
    }
    if (caseId === "deadline") {
        const reasons =
            o.schema_version === 2
                ? o.answer.reasons
                : o.bounds?.truncation_reasons;
        const stopped =
            o.schema_version === 2
                ? o.answer.state !== "complete"
                : o.truncated;
        const mentionsTimeout = /time.limit|deadline|timed out|timeout/i.test(
            o.summary,
        );
        if (!Array.isArray(reasons) || o.unresolved?.length) return failure;
        if (fixture !== "self" && stopped === false && reasons.length === 0)
            return mentionsTimeout || (fixture === "trace" && count === 0)
                ? failure
                : "unaffected";
        if (
            stopped !== true ||
            reasons.length !== 1 ||
            reasons[0] !== "time_limit"
        )
            return failure;
        if (
            count === 0 &&
            o.summary ===
                zero +
                    " The search was truncated (time_limit), so test files beyond that bound are not listed."
        )
            return "defect";
        if (o.summary.startsWith(zero) || !mentionsTimeout) return failure;
        return fixture !== "self" && count > 0 ? "unaffected" : "pass";
    }
    return "pass";
}

export function verdict(revision, fixture, row, rows, strict = false) {
    if (
        strict &&
        (revision === ORIGINAL || !strictEvidence(fixture, row, rows))
    )
        return failure;
    const expected =
        !strict &&
        revision === ORIGINAL &&
        plan.expectedFailures[revision]?.[fixture]?.includes(row.caseId);
    if (revision !== ORIGINAL && row.caseId !== "scan") {
        const o = row.observations;
        if (
            o?.schema_version !== 2 ||
            !Array.isArray(o.answer?.reasons) ||
            !["complete", "partial", "inconclusive"].includes(o.answer.state) ||
            (o.answer.state === "complete") !== (o.answer.reasons.length === 0)
        )
            return failure;
    }
    const outcome = check(fixture, row, rows);
    // Smaller fixtures can finish or yield results before the deadline.
    if (outcome === "unaffected") return "pass";
    if (outcome === "defect") return expected ? "known-failure" : failure;
    return expected && outcome === "pass" ? "unexpected-pass" : outcome;
}
export function exitCode(verdicts) {
    return verdicts.some((v) => v.startsWith("unexpected-")) ? 1 : 0;
}

async function revision(sourceRoot) {
    const { knossosCommit, knossosDirty } = await provenance({
        sourceRoot,
        pluginDir: path.join(sourceRoot, ".claude-plugin"),
    });
    const tracked = execFileSync(
        "git",
        ["status", "--porcelain", "--untracked-files=no"],
        { cwd: sourceRoot, encoding: "utf8" },
    );
    if (!knossosCommit || knossosDirty === null || tracked)
        throw Error(
            "Reference runs require clean tracked inputs in " + sourceRoot,
        );
    return { commit: knossosCommit, dirty: knossosDirty, trackedDirty: false };
}

async function benchmark(checkout, out) {
    const file = path.join(out, "benchmark.json");
    try {
        execFileSync("tools/benchmark", ["--report=" + file], {
            cwd: checkout,
            stdio: "inherit",
        });
    } catch (e) {
        if (e.status !== 1) throw e;
    }
    const { results, passed } = JSON.parse(await readFile(file));
    const headroom = {};
    for (const size of ["small", "medium", "large"]) {
        const { limits, actual } = results[size];
        headroom[size] = {};
        for (const metric of [
            "cold_scan_seconds",
            "incremental_scan_seconds",
            "query_seconds",
            "sqlite_mb",
        ]) {
            const remaining = limits[metric] - actual[metric];
            if (!Number.isFinite(remaining))
                throw Error("Missing benchmark metric " + metric);
            headroom[size][metric] = remaining;
        }
    }
    return { passed, headroom };
}

async function run(checkout, out, root, strict) {
    const meta = {
        ...plan,
        strict,
        planSha256: createHash("sha256").update(config).digest("hex"),
        runner: await revision(runner),
        target: await revision(checkout),
        runtime: {
            node: process.version,
            php: execFileSync("php", ["-r", "echo PHP_VERSION;"], {
                encoding: "utf8",
            }),
            git: execFileSync("git", ["--version"], {
                encoding: "utf8",
            }).trim(),
        },
        commands: [
            "node tools/eval/workflow-run.mjs probe --checkout PATH --out DIR" +
                (strict ? " --strict" : ""),
            "bin/knossos scan PROJECT --json",
            "bin/knossos list-projects --include-roots --json",
            "bin/knossos test-impact PROJECT FILE [--limit=5] [--timeout-ms=1] --json",
            "tools/mcp-serve --allow-root=PROJECT",
            strict
                ? "php -S 127.0.0.1:0 ROUTER"
                : "tools/benchmark --report=FILE",
        ],
        conditions: {
            cold: "First queries per transport after one shared CLI scan",
            warm: "Repeat against the same snapshot",
        },
        manifests: {},
        complete: false,
    };
    if (strict && meta.target.commit === ORIGINAL)
        throw Error("Strict requires a candidate distinct from original");
    const fixtures = { self: { id: "self", project: checkout } };
    for (const [id, digest] of Object.entries(plan.fixtures)) {
        const fixture = await prepareWorkflow(id, root, plan.seed);
        if (fixture.manifestDigest !== digest)
            throw Error("Fixture drift: " + id);
        meta.manifests[id] = fixture.manifest;
        fixtures[id] = fixture;
    }
    await mkdir(out, { recursive: true });
    const manifest = path.join(out, "manifest.json"),
        ledger = path.join(out, "rows.jsonl");
    const save = (flag) =>
        writeFile(manifest, JSON.stringify(meta, null, 2) + "\n", { flag });
    await save("wx");
    await writeFile(ledger, "", { flag: "wx" });
    const verdicts = [],
        scheduled = [];
    async function record(row) {
        verdicts.push(row.verdict);
        if (strict) scheduled.push(row);
        await appendFile(ledger, JSON.stringify(row) + "\n");
    }
    for (const id of ["self", "trace", ...SIZING_WORKFLOW_IDS]) {
        const fixture = fixtures[id];
        let snapshot;
        for (const condition of ["cold", "warm"])
            for (const transport of plan.transports) {
                const context = { fixture: id, condition, transport };
                try {
                    const rows = await probe({
                        checkout,
                        fixture,
                        transport,
                        limits: {
                            dataDir: path.join(root, id + "-data"),
                            timeoutMs: plan.timeoutMs,
                            warm: !!snapshot,
                            strict,
                        },
                    });
                    snapshot ??= rows[0].snapshot;
                    if (
                        rows.some(
                            (r) => !r.beforeDispatch && r.snapshot !== snapshot,
                        )
                    )
                        throw Error("Snapshot changed");
                    if (
                        !strict &&
                        transport !== "cli" &&
                        !SIZING_WORKFLOW_IDS.includes(id)
                    ) {
                        for (const target of id === "self"
                            ? selfTargets
                            : ["App\\Price::cost"]) {
                            if (
                                !rows.some(
                                    (r) => r.caseId === target + ":suggested",
                                )
                            )
                                throw Error("Missing direction comparison");
                        }
                    }
                    for (const row of rows)
                        await record({
                            ...context,
                            ...row,
                            verdict: verdict(
                                meta.target.commit,
                                id,
                                row,
                                rows,
                                strict,
                            ),
                        });
                } catch (error) {
                    await record({
                        ...context,
                        status: "error",
                        verdict: failure,
                    });
                    throw error;
                }
            }
    }
    if (strict) {
        strictSchedule(meta.target.commit, scheduled);
        const parity = await parityProbe({
            checkout,
            strict,
            timeoutMs: plan.timeoutMs,
        });
        strictParity(parity);
        meta.parity = Object.keys(parity.answers);
    } else meta.performance = await benchmark(checkout, out);
    for (const [source, initial] of [
        [runner, meta.runner],
        [checkout, meta.target],
    ]) {
        if ((await revision(source)).commit !== initial.commit)
            throw Error("Checkout changed during run");
    }
    meta.complete = true;
    meta.exitCode = strict
        ? Number(verdicts.some((v) => v !== "pass"))
        : exitCode(verdicts);
    await save("w");
    if (strict)
        await writeFile(
            path.join(out, "strict.json"),
            JSON.stringify(
                {
                    commit: meta.target.commit,
                    planSha256: meta.planSha256,
                    rows: scheduled.map(
                        ({
                            fixture,
                            condition,
                            transport,
                            caseId,
                            verdict,
                        }) => ({
                            fixture,
                            condition,
                            transport,
                            caseId,
                            verdict,
                        }),
                    ),
                    parity: meta.parity,
                    exitCode: meta.exitCode,
                },
                null,
                2,
            ) + "\n",
            { flag: "wx" },
        );
    return meta.exitCode;
}

export async function trials(args, env = process.env) {
    const { stage, checkout, original, out, execute } = args;
    if (!checkout || !out) throw Error("Expected --checkout PATH --out DIR");
    if (stage === "candidate" && !original)
        throw Error("Candidate requires --original PATH");
    if (stage === "baseline" && original)
        throw Error("Baseline uses --checkout for the original build");
    const models = { claude: args["claude-model"], codex: args["codex-model"] };
    const schedule = trialPlan(stage, models);
    if (!execute) return schedule;
    if (env.CI || env.GITHUB_ACTIONS)
        throw Error("Trial execution disabled in CI");
    if (
        !/^claude-[a-z0-9.-]*\d[a-z0-9.-]*$/.test(models.claude) ||
        !/^gpt-[a-z0-9.-]*\d[a-z0-9.-]*$/.test(models.codex)
    )
        throw Error("Specify full --claude-model and --codex-model IDs");
    const profile = await subscriptionOptions(args, env);
    const checkouts = { original: path.resolve(original ?? checkout) };
    if ((await revision(checkouts.original)).commit !== ORIGINAL)
        throw Error("Wrong original build, expected " + ORIGINAL);
    let candidate = null;
    if (stage === "candidate") {
        checkouts.candidate = path.resolve(checkout);
        candidate = (await revision(checkouts.candidate)).commit;
        if (candidate === ORIGINAL)
            throw Error("Candidate must differ from original");
    }
    const subscription = profile ? await pinSubscription(profile) : null;
    const pinned = {
        ...trialPlan(stage, models, candidate),
        runner: (await revision(runner)).commit,
        mode: subscription ? "subscription" : "api",
        ...(subscription ? { profile: subscription.account } : {}),
    };
    const verify = async () => {
        if (
            (await revision(runner)).commit !== pinned.runner ||
            (await revision(checkouts.original)).commit !== ORIGINAL ||
            (candidate &&
                (await revision(checkouts.candidate)).commit !== candidate)
        )
            throw Error("Checkout changed during trials");
    };
    const rows = await runBlock({
        out: path.resolve(out),
        plan: pinned,
        checkouts,
        subscription,
        verify,
    });
    await verify();
    return {
        units: pinned.units.length,
        paused: rows.length < pinned.units.length,
        statuses: rows.reduce((counts, row) => {
            counts[row.status] = (counts[row.status] ?? 0) + 1;
            return counts;
        }, {}),
    };
}

if (
    process.argv[1] &&
    path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)
) {
    const string = { type: "string" };
    const { values, positionals } = parseArgs({
        allowPositionals: true,
        options: {
            checkout: string,
            out: string,
            stage: string,
            original: string,
            "subscription-profile": string,
            "confirm-credits-off": { type: "boolean" },
            "claude-model": string,
            "codex-model": string,
            strict: { type: "boolean" },
            execute: { type: "boolean" },
        },
    });
    const { checkout, out } = values;
    if (positionals.length !== 1 || !checkout || !out)
        throw Error("Expected probe or trials --checkout PATH --out DIR");
    if (positionals[0] === "trials" && !values.strict) {
        const summary = await trials(values);
        console.log(JSON.stringify(summary, null, 2));
        if (values.execute && summary.statuses.ok !== summary.units)
            process.exitCode = summary.paused ? 75 : 1;
    } else if (
        positionals[0] === "probe" &&
        Object.keys(values).length === (values.strict ? 3 : 2)
    ) {
        const root = await mkdtemp(path.join(os.tmpdir(), "workflow-run-"));
        try {
            process.exitCode = await run(
                path.resolve(checkout),
                path.resolve(out),
                root,
                values.strict,
            );
        } finally {
            await rm(root, { recursive: true, force: true });
        }
    } else
        throw Error(
            "Expected probe --checkout PATH --out DIR or trials --stage baseline|candidate --checkout PATH --out DIR",
        );
}
