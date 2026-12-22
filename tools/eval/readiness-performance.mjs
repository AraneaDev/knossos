/** Read-only final validation of the two frozen comparisons and paired driver blocks. */
import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { readFileSync } from "node:fs";
import path from "node:path";
import { inspectCorpus } from "./corpus-report.mjs";
import { ORIGINAL } from "./workflow-ledger.mjs";
import { canonicalJson } from "./corpus.mjs";
import { aggregate } from "./performance-resources.mjs";
import { compareSamples, order, samplesFor } from "./performance.mjs";
import {
    responseHash,
    workers,
    validateTarget,
} from "./performance-workload.mjs";

export const optimizationBaseline = "5dd769446ef2c6aba4e6700184be249b9d26375d";
const hash = (bytes) => createHash("sha256").update(bytes).digest("hex");

/** Repeat private scoring, preserving every reviewed disposition and recorded input digest. */
export async function repositoryEvidence(input, candidate) {
    assert.notEqual(candidate, optimizationBaseline);
    const load = async (name, analyzer) => {
        const bytes = input(name + "/workload.json");
        const workload = JSON.parse(bytes);
        assert.equal(workload.original, ORIGINAL);
        assert.equal(workload.preOptimization, analyzer);
        assert.equal(workload.validated, true);
        const rebuilt = await inspectCorpus(
            path.dirname(workload.inputs.run.file),
        );
        assert.deepEqual(workload, rebuilt.workload);
        assert.equal(
            input(name + "/comparison.json").toString(),
            rebuilt.comparison,
        );
        return { workload, frozen: rebuilt.candidate, sha256: hash(bytes) };
    };
    const control = await load("frozen", optimizationBaseline);
    const final = await load("final", candidate);
    const { workload, frozen } = control;
    assert.equal(workload.targets.length, 5);
    assert.equal(workload.cases.length, 33);
    for (const key of ["manifest", "keys"])
        assert.equal(
            workload.inputs[key].sha256,
            final.workload.inputs[key].sha256,
        );
    assert.deepEqual(workload.targets, final.workload.targets);
    assert.deepEqual(workload.cases, final.workload.cases);
    for (const target of workload.targets) {
        const same = (r) => r.target === target.id;
        const cases = workload.cases.filter(same);
        validateTarget(
            {
                rows: final.frozen.rows.filter(same),
                scans: final.frozen.scans.filter(same),
            },
            { target, cases, analyzer: candidate },
            frozen,
        );
    }
    return control;
}

const drivers = {
    timing: "801804399ae3e1492b7dcb4f0193223966cb1e5e",
    resources: "9ab941c14be9e44fb5b9efc4b39306aa0f9c22c0",
};
const budget = (name) =>
    JSON.parse(
        readFileSync(
            new URL("../../benchmarks/" + name + ".json", import.meta.url),
        ),
    );
const limits = {
    structural: budget("budgets"),
    history: budget("history-budgets"),
};
const nonempty = (x) => typeof x === "string" && x.trim().length > 0;

/** Compare visible quotas while allowing different transient process group names. */
function environment(settings, block) {
    const { driver, observedWorkers, collectorOptions, cgroups, ...machine } =
        settings;
    assert.equal(driver, drivers[block]);
    assert.equal(settings.workers, workers);
    assert.equal(settings.iterations, 3);
    assert.equal(settings.warmups, 1);
    assert.equal(settings.requests, 5);
    assert(nonempty(settings.host) && cgroups.length);
    if (block === "resources") {
        assert.equal(observedWorkers, "5 ms procfs sweeps, Linux pcntl wait4");
        assert(Array.isArray(collectorOptions));
    } else assert.equal(observedWorkers, null);
    return {
        ...machine,
        cgroups: cgroups.map(({ cpu, memory }) => ({ cpu, memory })),
    };
}

/** Match repeated reads to their frozen answer and validate the raw dashboard warmup. */
function targetReads(result, options, frozen, arm) {
    validateTarget(result, options, frozen);
    for (const { scenario, warmup } of result.repeated) {
        const reference =
            scenario === "dashboard"
                ? responseHash(
                      "dashboard",
                      warmup.envelope,
                      result.scans[0].index,
                      {
                          arm,
                          analyzer: options.analyzer,
                          preOptimization: optimizationBaseline,
                      },
                  )
                : result.rows.find(
                      (r) =>
                          r.mode === "warm" &&
                          r.transport + "/" + r.caseId === scenario,
                  ).semanticHash;
        assert.equal(warmup.semanticHash, reference);
    }
}

/** Require positive process-tree observations even for commands hidden by a median. */
function command(row) {
    assert(Number.isSafeInteger(row.samples) && row.samples > 0);
    assert(Number.isSafeInteger(row.peakRssBytes) && row.peakRssBytes > 0);
    assert(
        row.workers && row.activity && Number.isSafeInteger(row.peakWorkers),
    );
}

/** Include discarded warmups and rederive every sequential subprocess aggregate. */
function reads(series) {
    for (const { commands, ...totals } of series) {
        commands.forEach(command);
        assert.deepEqual(totals, aggregate(commands));
    }
}

/** Check raw scans, foreground history, CLI repeats and the retained MCP process. */
function resources({ resources, scans, repeated }) {
    for (const [index, mode] of ["cold", "parent", "incremental"].entries()) {
        const { commands, scan, history } = resources[mode];
        assert.equal(commands.length, scans[index].history.length + 1);
        commands.forEach(command);
        assert.deepEqual(commands[0], scan);
        assert.deepEqual(aggregate(commands.slice(1)), history);
    }
    for (const { scenario } of repeated)
        if (!scenario.startsWith("mcp/")) reads(resources[scenario]);
    command(resources.mcp);
}

/** Recreate every scheduled sample, including memory and control measurements. */
function reproduce(input, block, control, plan, benchmark, pins) {
    const { workload, frozen } = control;
    const { environment, builds } = plan;
    const instrumented = block === "resources";
    const samples = plan.runs.flatMap(({ arm, iteration }) => {
        const analyzer = builds[arm];
        const read = (name) =>
            JSON.parse(
                input(
                    block + "/" + arm + "-" + iteration + "/" + name + ".json",
                ),
            );
        const seeded = read("seeded");
        assert.deepEqual(benchmark(seeded), pins, "seeded corpus changed");
        const pages = read("pagination");
        if (instrumented) {
            reads(pages.resources);
            command(pages.switches);
        }
        const targets = new Map();
        for (const target of workload.targets) {
            const result = read("target-" + target.id);
            const cases = workload.cases.filter((c) => c.target === target.id);
            targetReads(result, { target, cases, analyzer }, frozen, arm);
            if (instrumented) resources(result);
            targets.set(target.id, result);
        }
        const batch = samplesFor({
            arm,
            iteration,
            environment,
            analyzer,
            workload,
            targets,
            seeded,
            pages,
            limits,
            instrumented,
        });
        for (const { scenario, value } of batch)
            if (
                /\/(peakRssBytes|session\/(start|afterReads)|switch\/\d)$/.test(
                    scenario,
                )
            )
                assert(value > 0);
        assert.deepEqual(read("samples"), batch);
        return batch;
    });
    const summary = compareSamples(samples, builds, environment);
    assert.deepEqual(plan.summary, summary);
    return summary;
}

/** Require a specific, investigated disposition for every loss in either block. */
export function performanceEvidence(
    input,
    control,
    candidate,
    reviews,
    benchmark,
    pins,
) {
    assert(pins, "missing standalone seeded corpus");
    const counts = {};
    const builds = { baseline: optimizationBaseline, candidate };
    let machine;
    const answers = new Map();
    assert(Array.isArray(reviews));
    const losses = [];
    for (const block of Object.keys(drivers)) {
        const bytes = input(block + "/summary.json");
        const plan = JSON.parse(bytes);
        assert.deepEqual(plan.builds, builds);
        assert.equal(plan.preOptimization, optimizationBaseline);
        assert.equal(plan.allowNewBaseline, false);
        assert.equal(plan.sha256, control.sha256);
        assert.equal(plan.smallSample, true);
        assert.deepEqual(plan.runs, order(true));
        assert.deepEqual(plan.limits, limits);
        assert.equal(plan.environment, hash(canonicalJson(plan.settings)));
        const current = environment(plan.settings, block);
        machine ??= current;
        assert.deepEqual(current, machine);
        const report = hash(bytes);
        counts[block] = 0;
        for (const row of reproduce(
            input,
            block,
            control,
            plan,
            benchmark,
            pins,
        )) {
            if (row.semanticHash) {
                if (answers.has(row.scenario))
                    assert.equal(answers.get(row.scenario), row.semanticHash);
                answers.set(row.scenario, row.semanticHash);
            }
            if (row.flag !== "regression") continue;
            counts[block]++;
            losses.push({ block, scenario: row.scenario, report });
        }
    }
    const remaining = new Set(reviews);
    for (const { block, scenario, report } of losses) {
        const review = reviews.find(
            (r) =>
                r.block === block &&
                r.scenario === scenario &&
                r.report === report,
        );
        assert(
            remaining.delete(review) &&
                review.disposition === "accepted" &&
                nonempty(review.investigation) &&
                nonempty(review.reason),
            "unresolved performance regression",
        );
    }
    assert.equal(remaining.size, 0);
    return counts;
}
