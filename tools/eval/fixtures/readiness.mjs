/** Synthetic private repository and performance evidence for offline checks. */
import { Buffer } from "node:buffer";
import { expect, onTestFinished } from "vitest";
import { createHash } from "node:crypto";
import { mkdirSync, writeFileSync, readFileSync } from "node:fs";
import path from "node:path";
const hash = (bytes) => createHash("sha256").update(bytes).digest("hex");

/** Reconstruct a reviewed cross-repository trial on temporary Git histories. */
export async function repositories(baseline, candidate) {
    const { privateFixture } = await import("./private.mjs");
    const { removeTemp, tmp } = await import("./tmp.mjs");
    const { replayCase } = await import("../corpus-query.mjs");
    const { freezeCorpus } = await import("../corpus-report.mjs");
    const { ORIGINAL } = await import("../workflow-ledger.mjs");
    onTestFinished(removeTemp);
    const dir = await tmp("readiness-corpus-");
    const save = (file, data) =>
        writeFileSync(path.join(dir, file), JSON.stringify(data));
    const input = (file) => readFileSync(path.join(dir, file));
    const json = (file) => JSON.parse(input(file));
    const targets = [],
        scans = [],
        rows = [],
        cases = [];
    for (let i = 0; i < 5; i++) {
        const { target, git } = await privateFixture();
        target.id = "repo" + i;
        git("commit", "--allow-empty", "-qm", target.id);
        target.commit = git("rev-parse", "HEAD");
        targets.push(target);
        const project_id = target.id;
        const index = (snapshot) => "/index/" + target.id + "/" + snapshot;
        for (const [j, snapshot] of [
            "scan_" + "a".repeat(64),
            "parent",
            "scan_" + "b".repeat(64),
        ].entries()) {
            const commit = j === 1 ? target.parent : target.commit;
            scans.push({
                target: target.id,
                project_id,
                snapshot,
                index: index("scan_" + (j ? "b" : "a").repeat(64)),
                commit,
                tree: git("rev-parse", commit + "^{tree}"),
                mode: j === 2 ? "incremental" : "full",
                bytes: 1,
                elapsedMs: 1,
                envelope: { data: { files: 1 } },
                history: [
                    { bytes: 1, elapsedMs: 1, envelope: { status: "ok" } },
                ],
            });
        }
        for (let j = i; j < 33; j += 5) {
            const id = "case" + j,
                tool = "test_impact",
                query = { tool, args: { files: ["code"] } };
            cases.push({
                id,
                query,
                commit: target.commit,
                target: target.id,
                expected: ["test:a"],
                excluded: [],
                unknown: false,
                exhaustive: true,
                limitations: ["scope"],
                evidence: [{ path: "code", line: 1 }],
            });
            for (const mode of ["cold", "warm", "incremental"])
                for (const transport of ["cli", "mcp"]) {
                    const snapshot =
                        "scan_" +
                        (mode === "incremental" ? "b" : "a").repeat(64);
                    const tools = new Map([
                        [
                            tool,
                            { response_profile: true, refresh_if_stale: true },
                        ],
                    ]);
                    const answer = await replayCase(
                        { snapshot, project_id, transport, tools },
                        query,
                        async () => ({
                            bytes: 10,
                            envelope: {
                                project_id,
                                snapshot_id: snapshot,
                                schema_version: 2,
                                answer: { state: "complete" },
                                data: { test_files: [{ path: "a" }] },
                            },
                        }),
                    );
                    rows.push({
                        caseId: id,
                        target: target.id,
                        commit: target.commit,
                        project_id,
                        index: index(snapshot),
                        mode,
                        transport,
                        snapshot,
                        ...answer,
                    });
                }
        }
    }
    save("keys.json", { cases });
    const keysSha256 = hash(input("keys.json"));
    save("manifest.json", {
        targets,
        gaps: [],
        keys: { path: "keys.json", sha256: keysSha256 },
    });
    const build = (analyzer) => ({
        analyzer,
        keysSha256,
        rows: rows.map((r) => ({ ...r, analyzer, index: r.index + analyzer })),
        scans: scans.map((s) => ({ ...s, index: s.index + analyzer })),
    });
    save("original.json", build(ORIGINAL));
    for (const [label, sha] of [
        ["frozen", baseline],
        ["final", candidate],
    ]) {
        mkdirSync(path.join(dir, label));
        save(label + "/run.json", {
            manifest: "../manifest.json",
            original: "../original.json",
            candidate: "candidate.json",
            environment: { node: process.version },
            commands: ["replay"],
            limitations: [],
        });
        save(label + "/candidate.json", build(sha));
        expect(await freezeCorpus(path.join(dir, label))).toBe(true);
    }
    return { dir, input, json, save, targets };
}

/** Generate both private driver formats without profiling processes or contacting clients. */
export async function paired(repo, baseline, candidate, seededBudget) {
    const { samplesFor, order, compareSamples } =
        await import("../performance.mjs");
    const { canonicalJson } = await import("../corpus.mjs");
    const { responseHash } = await import("../performance-workload.mjs");
    const control = {
        workload: repo.json("frozen/workload.json"),
        sha256: hash(repo.input("frozen/workload.json")),
        frozen: repo.json("frozen/candidate.json"),
    };
    const config = (name) =>
        JSON.parse(
            readFileSync(
                new URL(
                    "../../../benchmarks/" + name + ".json",
                    import.meta.url,
                ),
            ),
        );
    const limits = {
        structural: config("budgets"),
        history: config("history-budgets"),
    };
    const data = new Map(),
        reviews = [];
    const builds = { baseline, candidate };
    const put = (file, value) =>
        data.set(file, Buffer.from(JSON.stringify(value)));
    const profile = {
        cpuMs: 1,
        peakRssBytes: 500,
        logicalReadBytes: 100,
        logicalWriteBytes: 100,
        readBytes: 0,
        writeBytes: 0,
    };
    const command = {
        ...profile,
        samples: 1,
        workers: [],
        activity: [],
        peakWorkers: 0,
    };
    const reads = Array(6).fill({ ...profile, commands: [command] });
    const storage = {
        sqliteBytes: 10,
        cacheBytes: 1,
        pageStoreBytes: 0,
        totalBytes: 20,
    };
    const stage = {
        scan: command,
        history: profile,
        storage,
        commands: [command, command],
    };
    const loop = (scenario, semanticHash, envelope) => {
        const sample = { elapsedMs: 1, bytes: 5, semanticHash };
        return {
            scenario,
            warmup: { ...sample, envelope },
            rounds: Array(5).fill(sample),
        };
    };
    for (const [block, driver] of [
        ["timing", "801804399ae3e1492b7dcb4f0193223966cb1e5e"],
        ["resources", "9ab941c14be9e44fb5b9efc4b39306aa0f9c22c0"],
    ]) {
        const instrumented = block === "resources";
        const settings = {
            driver,
            host: "example",
            workers: 2,
            iterations: 3,
            requests: 5,
            warmups: 1,
            cgroups: [{ group: block, cpu: null, memory: null }],
            observedWorkers: instrumented
                ? "5 ms procfs sweeps, Linux pcntl wait4"
                : null,
            ...(instrumented ? { collectorOptions: [] } : {}),
        };
        const environment = hash(canonicalJson(settings));
        const runs = order(true);
        const samples = runs.flatMap(({ arm, iteration }) => {
            const analyzer = builds[arm];
            const base = block + "/" + arm + "-" + iteration + "/";
            const trial = repo.json(
                (arm === "baseline" ? "frozen" : "final") + "/candidate.json",
            );
            const targets = new Map();
            for (const { id } of repo.targets) {
                const same = (r) => r.target === id;
                const rows = trial.rows.filter(same),
                    scans = trial.scans.filter(same);
                const resources = {
                    mcp: { ...command, idle: [5, 6] },
                    dashboard: reads,
                    cold: stage,
                    parent: stage,
                    incremental: stage,
                };
                const repeated = rows
                    .filter((r) => r.mode === "warm")
                    .map((r) => {
                        const name = r.transport + "/" + r.caseId;
                        if (r.transport === "cli") resources[name] = reads;
                        return loop(name, r.semanticHash);
                    });
                const pane = { diagnostics: { items: [] } };
                repeated.push(
                    loop("dashboard", responseHash("dashboard", pane), pane),
                );
                const target = {
                    rows,
                    scans,
                    repeated,
                    firstUsefulMs: 1,
                    reopenedMs: arm === "candidate" && id === "repo0" ? 100 : 1,
                    ...(instrumented ? { resources } : {}),
                };
                put(base + "target-" + id + ".json", target);
                targets.set(id, target);
            }
            const pages = {
                ...loop("pagination", "d".repeat(64)),
                ...(instrumented
                    ? {
                          resources: reads,
                          switches: { ...command, idle: [1, 2, 3, 4] },
                      }
                    : {}),
            };
            const seeded = seededBudget(block);
            put(base + "pagination.json", pages);
            put(base + "seeded.json", seeded);
            const batch = samplesFor({
                arm,
                iteration,
                environment,
                analyzer,
                workload: control.workload,
                targets,
                seeded,
                pages,
                limits,
                instrumented,
            });
            put(base + "samples.json", batch);
            return batch;
        });
        const summary = compareSamples(samples, builds, environment);
        const file = block + "/summary.json";
        put(file, {
            builds,
            settings,
            environment,
            runs,
            limits,
            preOptimization: baseline,
            allowNewBaseline: false,
            sha256: control.sha256,
            smallSample: true,
            summary,
        });
        reviews.push({
            block,
            scenario: "private/repo0/reopen",
            report: hash(data.get(file)),
            disposition: "accepted",
            investigation: "Repeated on fixture",
            reason: "Synthetic delay",
        });
    }
    return { control, data, reviews };
}
