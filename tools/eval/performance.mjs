/** Serial local comparisons. The driver checkout stays fixed across analyzer builds. */
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { mkdir, readFile, realpath, stat, writeFile } from "node:fs/promises";
import os from "node:os";
import path from "node:path";
import { parseArgs } from "node:util";
import {
    canonicalJson,
    loadPrivateCorpus,
    loadPrivateKeys,
    outsideGit,
} from "./corpus.mjs";
import { revision } from "./corpus-replay.mjs";
import { measureTarget, pagination, workers } from "./performance-workload.mjs";
import { loopCosts, resourceSamples } from "./performance-resources.mjs";
import { collectorOptions } from "./probe-client.mjs";
import { corpusSession } from "./probe.mjs";

const root = path.resolve(import.meta.dirname, "../..");
const hash = (bytes) => createHash("sha256").update(bytes).digest("hex");
const digest = (value) => hash(canonicalJson(value));
const load = async (file) => JSON.parse(await readFile(file, "utf8"));
const save = (dir, name, value) =>
    writeFile(path.join(dir, name + ".json"), JSON.stringify(value) + "\n", {
        flag: "wx",
        mode: 0o600,
    });
const run = (bin, args, options = {}) =>
    execFileSync(bin, args, {
        cwd: root,
        encoding: "utf8",
        maxBuffer: 32 * 1024 * 1024,
        env: { PATH: process.env.PATH },
        ...options,
    }).trim();

/** A repeat compares the two arms at the same ordinal, reversing the middle pair. */
export function order(paired) {
    return [1, 2, 3].flatMap((iteration) => {
        const arms = paired ? ["baseline", "candidate"] : ["baseline"];
        return (iteration === 2 ? arms.reverse() : arms).map((arm) => ({
            arm,
            iteration,
        }));
    });
}

/** Check both frozen inputs and the answers used as the optimization control. */
export async function readWorkload(file) {
    const dir = await outsideGit(path.dirname(file));
    const workload = await load(file);
    assert.equal(workload.validated, true, "expected validated workload");
    const { inputs, report, preOptimization, targets, cases } = workload;
    const bytes = await readFile(path.join(dir, "comparison.json"));
    assert.equal(hash(bytes), report, "comparison changed");
    const comparison = JSON.parse(bytes);
    assert.deepEqual(comparison.inputs, inputs);
    assert.deepEqual(comparison.blockers, []);
    assert.equal(comparison.original.analyzer, workload.original);
    assert.equal(comparison.candidate.analyzer, preOptimization);
    assert.deepEqual(
        workload.reviews.map((r) => r.finding).sort(),
        comparison.reviewable.toSorted(),
    );
    for (const entry of workload.reviews) {
        assert.equal(entry.report, report);
        assert.equal(entry.disposition, "accepted");
    }
    for (const { file, sha256 } of Object.values(inputs)) {
        await outsideGit(path.dirname(await realpath(file)));
        assert.equal(
            hash(await readFile(file)),
            sha256,
            "frozen input changed",
        );
    }
    const manifest = await loadPrivateCorpus(inputs.manifest.file);
    assert.deepEqual(targets, manifest.targets);
    assert.deepEqual(
        cases,
        (await loadPrivateKeys(inputs.manifest.file, manifest)).cases,
    );
    const frozen = await load(inputs.candidate.file);
    assert.equal(frozen.analyzer, preOptimization);
    assert.equal(frozen.keysSha256, manifest.keys.sha256);
    return { workload, frozen, scratch: path.dirname(inputs.manifest.file) };
}

/** Trace the current cgroup to the widest visible cgroup2 mount. Missing
 * controllers have no local quota. An inaccessible membership fails the run. */
export async function cgroupLimits(membership, mountinfo) {
    const group = membership.match(/^0::(\/.*)$/m)?.[1];
    assert.ok(
        group && path.normalize(group) === group,
        "invalid cgroup membership",
    );
    const decode = (value) =>
        value.replace(/\\([0-7]{3})/g, (_, octal) =>
            String.fromCharCode(parseInt(octal, 8)),
        );
    const mounts = mountinfo
        .split("\n")
        .filter((line) => line.includes(" - cgroup2 "))
        .map((line) => {
            const [, , , root, mount] = line.split(" ");
            return { root: decode(root), mount: decode(mount) };
        })
        .filter(
            ({ root }) =>
                root === "/" || group === root || group.startsWith(root + "/"),
        )
        .sort((a, b) => a.root.length - b.root.length);
    assert.ok(mounts.length, "missing cgroup2 mount");
    const { root, mount } = mounts[0];
    const quota = async (dir, name) => {
        try {
            return (await readFile(path.join(dir, name), "utf8")).trim();
        } catch (error) {
            if (error.code === "ENOENT") return null;
            throw error;
        }
    };
    const limits = [];
    for (let current = group; ; current = path.dirname(current)) {
        const dir = path.join(mount, path.relative(root, current));
        assert.ok((await stat(dir)).isDirectory(), "missing cgroup");
        limits.push({
            group: current,
            cpu: await quota(dir, "cpu.max"),
            memory: await quota(dir, "memory.max"),
        });
        if (current === root) break;
    }
    return limits;
}

/** Pin the Linux host and runtime limits. Leave unrelated user environment variables behind. */
async function environment() {
    const read = async (file) => (await readFile(file, "utf8")).trim();
    return {
        driver: await revision(root),
        host: os.hostname(),
        kernel: os.release(),
        arch: os.arch(),
        cpus: os.cpus().map((c) => c.model),
        ram: os.totalmem(),
        cgroups: await cgroupLimits(
            await read("/proc/self/cgroup"),
            await read("/proc/self/mountinfo"),
        ),
        affinity: (await read("/proc/self/status")).match(
            /^Cpus_allowed_list:\s*(.+)$/m,
        )[1],
        limits: await read("/proc/self/limits"),
        php: run("php", [
            "-r",
            'echo PHP_VERSION, " ", ini_get("memory_limit"), " ", (new PDO("sqlite::memory:"))->getAttribute(PDO::ATTR_SERVER_VERSION);',
        ]),
        git: run("git", ["--version"]),
        python: run("python3", ["--version"]),
        node: process.version,
        pathNode: run("node", ["--version"]),
        workers,
        collectorOptions: collectorOptions(),
        observedWorkers: "5 ms procfs sweeps, Linux pcntl wait4",
        gitConfig: "GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null",
        cache: "fresh HOME and index per control, retained OS page cache, no warmer",
        scans: "offline --no-enrichers private replay, seeded budget defaults",
        warmups: 1,
        requests: 5,
        iterations: 3,
    };
}

/** Normalize units without pooling different targets, commands or cache states. */
export function samplesFor({
    arm,
    iteration,
    environment,
    analyzer,
    workload,
    targets,
    seeded,
    pages,
    limits,
    instrumented = true,
}) {
    const samples = [];
    const add = (corpus, scenario, cache, value, unit = "ms", semanticHash) => {
        assert.ok(Number.isFinite(value), "missing " + scenario);
        samples.push({
            arm,
            iteration,
            analyzer,
            environment,
            workers,
            corpus,
            scenario,
            cache,
            unit,
            value,
            ...(semanticHash ? { semanticHash } : {}),
        });
    };
    const loops = (corpus, name, { warmup, rounds }, costs) => {
        assert.equal(rounds.length, 5);
        assert.match(warmup.semanticHash, /^[a-f0-9]{64}$/);
        for (const round of rounds)
            assert.equal(
                round.semanticHash,
                warmup.semanticHash,
                "answer changed for " + name,
            );
        for (const [field, unit] of [
            ["elapsedMs", "ms"],
            ["bytes", "bytes"],
        ]) {
            const values = rounds.map((r) => r[field]);
            assert.ok(
                values.every((v) => Number.isFinite(v) && v > 0),
                "missing request sample",
            );
            add(
                corpus,
                name + "/" + field,
                "warm",
                values.sort((a, b) => a - b)[2],
                unit,
                warmup.semanticHash,
            );
        }
        if (costs !== null) {
            for (const [key, value, unit] of loopCosts(costs))
                add(
                    corpus,
                    name + "/" + key,
                    "warm",
                    value,
                    unit,
                    warmup.semanticHash,
                );
        }
    };
    const control = digest({ fixture: "pagination", driver: environment });
    loops(
        control,
        "control/pagination",
        pages,
        instrumented ? pages.resources : null,
    );
    if (instrumented)
        for (let i = 0; i < 4; i++)
            add(
                control,
                "control/switch/" + i,
                "warm",
                pages.switches.idle[i],
                "bytes",
            );
    for (const target of workload.targets) {
        const { scans, firstUsefulMs, reopenedMs, repeated, rows, resources } =
            targets.get(target.id);
        const corpus = digest({ target, keys: workload.inputs.keys.sha256 });
        const emit = (name, cache, value, unit) =>
            add(
                corpus,
                "private/" + target.id + "/" + name,
                cache,
                value,
                unit,
            );
        if (instrumented) resourceSamples(resources, emit);
        emit("firstUseful", "cold", firstUsefulMs);
        emit("reopen", "warm", reopenedMs);
        for (const [i, mode] of ["cold", "parent", "incremental"].entries()) {
            const scan = scans[i];
            emit(mode + "/scan", mode, scan.elapsedMs);
            emit(
                mode + "/throughput",
                mode,
                (scan.envelope.data.files * 1000) / scan.elapsedMs,
                "files/s",
            );
            emit(
                mode + "/history",
                mode,
                scan.history.reduce((sum, h) => sum + h.elapsedMs, 0),
            );
        }
        for (const row of rows)
            emit(
                [row.mode, row.transport, row.caseId].join("/"),
                row.mode,
                row.elapsedMs,
            );
        const expected = ["dashboard"];
        for (const { id } of workload.cases.filter(
            (c) => c.target === target.id,
        ))
            expected.push("cli/" + id, "mcp/" + id);
        assert.deepEqual(
            repeated.map((r) => r.scenario).sort(),
            expected.sort(),
        );
        for (const loop of repeated)
            loops(
                corpus,
                "private/" + target.id + "/repeat/" + loop.scenario,
                loop,
                !instrumented || loop.scenario.startsWith("mcp/")
                    ? null
                    : resources[loop.scenario],
            );
    }
    assert.equal(seeded.passed, true, "budget violation");
    assert.deepEqual(seeded.violations, []);
    const metrics = (corpus, prefix, cache, actual, keys) => {
        for (const key of keys) {
            const unit = key.endsWith("_seconds")
                ? "ms"
                : key.endsWith("_calls")
                  ? "calls"
                  : "bytes";
            const scale =
                unit === "ms" ? 1000 : key.endsWith("_mb") ? 1048576 : 1;
            const value = actual[key];
            assert.ok(
                Number.isFinite(value) && value > 0,
                "missing budget measurement " + key,
            );
            add(
                corpus,
                "seeded/" + prefix + "/" + key,
                cache ??
                    (key.startsWith("cold_")
                        ? "cold"
                        : key.startsWith("incremental_")
                          ? "incremental"
                          : key.startsWith("query_")
                            ? "warm"
                            : "combined"),
                value * scale,
                unit,
            );
        }
    };
    for (const [size, budget] of Object.entries(limits.structural.sizes)) {
        const { actual } = seeded.results[size];
        const hash = actual.corpus_sha256;
        metrics(
            hash,
            size,
            null,
            actual,
            Object.keys(budget).filter((k) => k !== "files_per_language"),
        );
        const costs = seeded.costs[size];
        assert.equal(costs.corpus_sha256, hash);
        for (const phase of ["cold", "warm", "incremental"]) {
            for (const section of ["combined", "history", "disabled"]) {
                const keys = Object.keys(
                    limits.history.costs[size][section] ??
                        limits.history.costs[size].combined,
                );
                metrics(
                    hash,
                    [size, phase, section].join("/"),
                    phase,
                    costs[phase][section],
                    keys,
                );
            }
        }
    }
    for (const [name, budget] of Object.entries(limits.structural.scenarios)) {
        const { actual } = seeded.scenarios[name];
        metrics(actual.corpus_sha256, name, null, actual, [
            "cold_scan_seconds",
            ...Object.keys(budget),
        ]);
    }
    return samples;
}

/** Fail before long scans on a broken server or a changed analyzer. */
async function preflight(checkout, dir) {
    const dataDir = path.join(dir, "home");
    const project = path.join(dir, "empty");
    await mkdir(dataDir);
    await mkdir(project);
    await corpusSession(
        { checkout, project, dataDir, timeoutMs: 60000 },
        (tools) => {
            for (const tool of [
                "file_history",
                "continue_result",
                "test_impact",
                "list_usages",
                "impact_analysis",
            ])
                assert.ok(tools.has(tool), "missing " + tool);
        },
    );
}

/** Persist each verified target and refuse to reuse interrupted run directories. */
async function main() {
    const option = { type: "string" };
    const { values } = parseArgs({
        options: {
            workload: option,
            baseline: option,
            candidate: option,
            out: option,
            "allow-new-baseline": { type: "boolean" },
        },
    });
    const file = await realpath(values.workload);
    const sha256 = hash(await readFile(file));
    const { workload, frozen, scratch } = await readWorkload(file);
    const out = path.resolve(values.out);
    await outsideGit(path.dirname(out));
    await mkdir(out, { mode: 0o700 });
    const settings = await environment();
    const env = digest(settings);
    const limits = {
        structural: await load(path.join(root, "benchmarks/budgets.json")),
        history: await load(path.join(root, "benchmarks/history-budgets.json")),
    };
    const builds = {},
        paths = {};
    for (const arm of values.candidate
        ? ["baseline", "candidate"]
        : ["baseline"]) {
        const checkout = await realpath(values[arm]);
        for (const target of workload.targets) {
            assert.ok(
                checkout !== target.path &&
                    !checkout.startsWith(target.path + path.sep),
                "use a separate analyzer checkout",
            );
        }
        paths[arm] = checkout;
        builds[arm] = await revision(checkout);
        assert.notEqual(
            builds[arm],
            workload.original,
            "workflow baseline is ineligible",
        );
        if (arm === "baseline" && !values["allow-new-baseline"])
            assert.equal(
                builds[arm],
                workload.preOptimization,
                "wrong baseline",
            );
        const dir = path.join(out, "preflight-" + arm);
        await mkdir(dir);
        console.error("preflight", arm, builds[arm]);
        await preflight(checkout, dir);
    }
    const runs = order(Boolean(values.candidate));
    const plan = {
        builds,
        paths,
        settings,
        environment: env,
        workload: file,
        sha256,
        preOptimization: workload.preOptimization,
        allowNewBaseline: Boolean(values["allow-new-baseline"]),
        runs,
        limits,
    };
    await save(out, "plan", plan);
    const samples = [];
    for (const { arm, iteration } of runs) {
        const label = arm + "-" + iteration;
        const checkout = paths[arm],
            analyzer = builds[arm];
        const dir = path.join(out, label);
        await mkdir(dir);
        const check = async () => {
            assert.equal(await revision(checkout), analyzer);
            assert.deepEqual(
                await environment(),
                settings,
                "environment changed",
            );
        };
        await check();
        const targets = new Map();
        for (const target of workload.targets) {
            console.error(label, "target", target.id);
            const cases = workload.cases.filter((c) => c.target === target.id);
            const result = await measureTarget(
                { checkout, analyzer, scratch, target, cases, arm },
                frozen,
            );
            await save(dir, "target-" + target.id, result);
            targets.set(target.id, result);
        }
        console.error(label, "pagination and seeded budgets");
        const pages = await pagination({ checkout, scratch });
        await save(dir, "pagination", pages);
        const report = path.join(dir, "seeded.json");
        const home = path.join(dir, "home");
        await mkdir(home);
        run(
            "php",
            [
                "tools/benchmark.php",
                "--analyzer=" + checkout,
                "--report=" + report,
            ],
            { env: { HOME: home, PATH: process.env.PATH } },
        );
        const seeded = await load(report);
        await check();
        const batch = samplesFor({
            arm,
            iteration,
            environment: env,
            analyzer,
            workload,
            targets,
            seeded,
            pages,
            limits,
        });
        await save(dir, "samples", batch);
        samples.push(...batch);
    }
    assert.equal(hash(await readFile(file)), plan.sha256);
    await readWorkload(file);
    const summary = compareSamples(samples, builds, env);
    await save(out, "summary", { ...plan, smallSample: true, summary });
    console.error("complete", summary.length, "scenarios");
}

/** Recheck a complete block against the first validated replay's scenario identities. */
export function compareSamples(samples, builds, env) {
    for (const sample of samples) {
        if (
            sample.scenario.startsWith("control/pagination/") ||
            /^private\/[^/]+\/repeat\//.test(sample.scenario)
        )
            assert.match(
                sample.semanticHash,
                /^[a-f0-9]{64}$/,
                "missing semantic digest",
            );
    }
    const schedule = samples
        .filter((s) => s.arm === "baseline" && s.iteration === 1)
        .map(({ scenario, cache, workers, unit, corpus, semanticHash }) => ({
            scenario,
            cache,
            workers,
            unit,
            corpus,
            semanticHash,
        }));
    const input = JSON.stringify({
        schedule,
        builds,
        environment: env,
        samples,
    });
    return JSON.parse(
        run("php", ["tools/benchmark.php", "--compare"], {
            input,
            stdio: "pipe",
        }),
    );
}

if (import.meta.main) await main();
