import { Buffer } from "node:buffer";
import { repositories, paired } from "./fixtures/readiness.mjs";
import { expect, it, onTestFinished, vi } from "vitest";
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import {
    readFileSync,
    mkdtempSync,
    mkdirSync,
    rmSync,
    writeFileSync,
} from "node:fs";
import path from "node:path";
import os from "node:os";
import { fileURLToPath } from "node:url";

const candidate = "a".repeat(40);
const digest = "d".repeat(64);
const clients = {
    claude: { live: true, version: "1" },
    codex: { live: true, version: "2" },
};
const decline = "investigate claude trace vs original success, tokens";
const report = () => ({
    runner: candidate,
    candidate,
    complete: true,
    blockers: [],
    units: Object.entries(clients).map(([client, { version }]) => ({
        client,
        clientVersion: version,
        status: "ok",
        outcomes: { unsupportedClean: false },
    })),
});
const checks = () => ({ clients: { ...clients }, reviews: [] });

it("blocks on missing validation", async () => {
    const { comparison, benchmark } = await import("./readiness.mjs");
    expect(comparison(report(), checks(), digest, candidate)).toEqual([]);
    const c = checks();
    delete c.clients.codex;
    expect(comparison(report(), c, digest, candidate)).toContain("live codex");
    const r = report();
    r.units[0].outcomes.unsupportedClean = true;
    expect(comparison(r, checks(), digest, candidate)).toContain(
        "unsupported clean claim",
    );
    expect(() => benchmark(null)).toThrow();
    expect(comparison(report(), checks(), digest, "f".repeat(40))).toContain(
        "comparison revision",
    );
    const declined = { ...report(), blockers: [decline] };
    const review = {
        finding: decline,
        report: digest,
        investigation: "Reviewed each repeat",
        disposition: "accepted",
        reason: "Additional verification needed for recovery",
    };
    expect(comparison(declined, checks(), digest, candidate)).toEqual([
        decline,
    ]);
    expect(
        comparison(declined, { clients, reviews: [review] }, digest, candidate),
    ).toEqual([]);
    for (const delta of [
        { report: "stale" },
        { investigation: " " },
        { reason: "" },
        { disposition: "pending" },
    ])
        expect(
            comparison(
                declined,
                { clients, reviews: [{ ...review, ...delta }] },
                digest,
                candidate,
            ),
        ).toEqual([decline]);
});

function repository() {
    const cwd = mkdtempSync(path.join(os.tmpdir(), "readiness-"));
    onTestFinished(() => rmSync(cwd, { recursive: true, force: true }));
    const git = (...args) =>
        execFileSync("git", args, {
            cwd,
            encoding: "utf8",
            stdio: ["ignore", "pipe", "pipe"],
        }).trim();
    git("init", "-b", "main");
    git("config", "user.name", "Test");
    git("config", "user.email", "test@example.invalid");
    git("config", "commit.gpgsign", "false");
    git("remote", "add", "origin", cwd);
    const commit = (file) => {
        writeFileSync(path.join(cwd, file), "test");
        git("add", file);
        git("commit", "-m", file);
    };
    commit("base");
    git("switch", "-c", "codex/agent-first-knossos");
    commit("planning");
    git("switch", "-c", "codex/agent-first-implementation", "main");
    commit("product");
    function refresh() {
        git("fetch", "origin");
        return git("rev-parse", "HEAD");
    }
    return { cwd, git, commit, refresh };
}
it.each([
    "docs/superpowers",
    ".superpowers",
    "merged planning history",
    "planning includes product",
    "wrong candidate",
    "stale refs",
])("blocks on missing validation with %s", async (scenario) => {
    const { branches } = await import("./readiness.mjs");
    const { cwd, git, commit, refresh } = repository();
    const first = refresh();
    expect(branches(cwd, first).paths).toContain("product");
    if (scenario === "planning includes product") {
        git("switch", "codex/agent-first-knossos");
        git("merge", "--no-edit", "codex/agent-first-implementation");
        git("switch", "codex/agent-first-implementation");
    } else if (scenario.startsWith("merged"))
        git("merge", "--no-edit", "codex/agent-first-knossos");
    else if (scenario.startsWith("docs") || scenario.startsWith(".")) {
        mkdirSync(path.join(cwd, scenario), { recursive: true });
        git("mv", "product", scenario + "/plan");
        git("commit", "-m", "add plan");
        git("rm", scenario + "/plan");
        git("commit", "-m", "remove plan");
    } else commit("another");
    const head =
        scenario === "stale refs" ? git("rev-parse", "HEAD") : refresh();
    expect(() =>
        branches(cwd, scenario === "wrong candidate" ? first : head),
    ).toThrow();
});

function seededBudget() {
    const config = (name) =>
        JSON.parse(
            readFileSync(
                new URL("../../benchmarks/" + name + ".json", import.meta.url),
            ),
        );
    const { sizes, scenarios } = config("budgets");
    const { costs } = config("history-budgets");
    const data = {
        schema_version: 1,
        passed: true,
        violations: [],
        results: {},
        scenarios: {},
        costs: {},
    };
    for (const [name, limits] of Object.entries(scenarios))
        data.scenarios[name] = { limits, actual: { ...limits } };
    for (const [name, limits] of Object.entries(sizes)) {
        data.results[name] = {
            limits,
            actual: {
                ...limits,
                source_files: limits.files_per_language * 3,
                corpus_sha256: digest,
            },
        };
        const sample = (data.costs[name] = {
            limits: costs[name],
            corpus_sha256: digest,
        });
        for (const phase of ["cold", "warm", "incremental"])
            sample[phase] = {
                disabled: {
                    ...costs[name].combined,
                    git_log_calls: 0,
                    sidecar_bytes: 0,
                },
                combined: { ...costs[name].combined },
                history: { ...costs[name].history },
            };
    }
    for (const { actual } of Object.values(data.scenarios))
        Object.assign(actual, { cold_scan_seconds: 1, corpus_sha256: digest });
    return data;
}

it("checks actual measurements and each disabled control independently of passed", async () => {
    const { benchmark } = await import("./readiness.mjs");
    const data = seededBudget();
    expect(() => benchmark(data)).not.toThrow();
    for (const mutate of [
        (d) => delete d.costs.medium.warm.disabled.peak_rss_bytes,
        (d) => d.costs.large.incremental.history.refresh_seconds++,
        (d) => d.results.small.actual.sqlite_mb++,
        (d) => delete d.scenarios.test_fidelity_rescan_one_file,
        (d) => (d.costs.small.cold.combined.overlap_rss_bytes = 0),
    ]) {
        const copy = JSON.parse(JSON.stringify(data));
        mutate(copy);
        expect(() => benchmark(copy)).toThrow();
    }
});

it("blocks missing reports, changed log bytes, incomplete gates and stale comparisons", async () => {
    const { readiness } = await import("./readiness.mjs");
    const { ORIGINAL } = await import("./workflow-ledger.mjs");
    const run = mkdtempSync(path.join(os.tmpdir(), "readiness-evidence-"));
    onTestFinished(() => rmSync(run, { recursive: true, force: true }));
    const sha256 = (text) => createHash("sha256").update(text).digest("hex");
    const junit = "logs/phpunit.log",
        log = "logs/cache.log",
        summary = "workflow-report.json";
    const data = {
        candidate,
        baseline: ORIGINAL,
        gates: {
            phpunit: {
                command: "vendor/bin/phpunit --log-junit /tmp/result.xml",
                exit: 0,
            },
            cache: { command: "test cache", exit: 0 },
        },
        digests: {
            [junit]: sha256("green"),
            [log]: sha256("green"),
            [summary]: sha256("{}"),
        },
    };
    mkdirSync(path.join(run, "logs"));
    writeFileSync(path.join(run, summary), "{}");
    writeFileSync(path.join(run, "checks.json"), JSON.stringify(data));
    writeFileSync(path.join(run, junit), "green");
    writeFileSync(path.join(run, log), "green");
    // A deliberately different local revision stops before any remote lookup.
    const result = await readiness(run, candidate);
    expect(result.status).toBe("blocked");
    expect(result.blockers).toEqual(
        expect.arrayContaining([
            "benchmark",
            "repository validation",
            "paired performance",
            "phase acceptance",
            "live claude",
            "live codex",
            "gate migration",
            "reproduce workflow-report.json",
            "strict workflows",
        ]),
    );
    expect(result.blockers).not.toContain("gate cache");
    expect(result.blockers).not.toContain("gate phpunit");
    data.gates.phpunit.command += " --filter SingleTest";
    writeFileSync(path.join(run, "checks.json"), JSON.stringify(data));
    expect((await readiness(run, candidate)).blockers).toContain(
        "gate phpunit",
    );
    writeFileSync(path.join(run, log), "changed");
    expect((await readiness(run, candidate)).blockers).toContain("gate cache");
});

const hash = (bytes) => createHash("sha256").update(bytes).digest("hex");
const baseline = "5dd769446ef2c6aba4e6700184be249b9d26375d";

it("revalidates both workloads, rejecting old tips, altered inputs and absent repositories", async () => {
    const { repositoryEvidence } = await import("./readiness-performance.mjs");
    const { input, targets, save, json } = await repositories(
        baseline,
        candidate,
    );
    const check = (tip) => repositoryEvidence(input, tip);
    expect((await check(candidate)).workload.targets).toHaveLength(5);
    await expect(check("b".repeat(40))).rejects.toThrow();
    const workload = json("final/workload.json");
    save("final/workload.json", { ...workload, report: digest });
    await expect(check(candidate)).rejects.toThrow();
    save("final/workload.json", workload);
    rmSync(targets[0].path, { recursive: true });
    await expect(check(candidate)).rejects.toThrow();
}, 30000);

it("recomputes paired results, rejecting missing RSS, stale pins and unresolved regressions", async () => {
    const { performanceEvidence } = await import("./readiness-performance.mjs");
    const { benchmark, readiness } = await import("./readiness.mjs");
    const { ORIGINAL } = await import("./workflow-ledger.mjs");
    const repo = await repositories(baseline, candidate);
    const { control, data, reviews } = await paired(
        repo,
        baseline,
        candidate,
        seededBudget,
    );
    const verify = (r = reviews, cost = seededBudget()) =>
        performanceEvidence(
            (file) => data.get(file),
            control,
            candidate,
            r,
            benchmark,
            benchmark(cost),
        );
    repo.save(
        "checks.json",
        performanceChecks(repo, data, reviews, candidate, ORIGINAL),
    );
    const result = await readiness(repo.dir, candidate);
    expect(result.reviewedRegressions).toEqual({ timing: 1, resources: 1 });
    for (const blocker of [
        "repository validation",
        "paired performance",
        "evidence revision",
        "benchmark",
    ])
        expect(result.blockers).not.toContain(blocker);
    // Other gates, including the live client trials, remain independently mandatory.
    expect(result.status).toBe("blocked");
    expect(result.blockers).toContain("live codex");
    for (const change of [
        { disposition: "pending" },
        { reason: " " },
        { investigation: "" },
        { report: digest },
    ])
        expect(() =>
            verify([{ ...reviews[0], ...change }, reviews[1]]),
        ).toThrow();
    expect(() => verify([])).toThrow();
    const other = seededBudget();
    other.scenarios.check_fixtures_medium.actual.corpus_sha256 = "e".repeat(64);
    expect(() => verify(reviews, other)).toThrow(/seeded corpus/);
    for (const [file, mutate] of [
        [
            "resources/baseline-1/target-repo0.json",
            (d) => delete d.resources.dashboard[0].peakRssBytes,
        ],
        [
            "resources/candidate-1/target-repo0.json",
            (d) => delete d.resources.cold.commands,
        ],
        ["timing/summary.json", (d) => (d.builds.candidate = baseline)],
        ["timing/summary.json", (d) => (d.sha256 = digest)],
        ["resources/summary.json", (d) => (d.settings.driver = baseline)],
        ["resources/summary.json", (d) => (d.summary[0].flag = "regression")],
        [
            "resources/baseline-1/target-repo0.json",
            (d) => delete d.resources.mcp.idle[0],
        ],
        [
            "resources/candidate-2/target-repo0.json",
            (d) => (d.resources.cold.scan.peakRssBytes = null),
        ],
        [
            "timing/baseline-1/seeded.json",
            (d) => d.results.small.actual.sqlite_mb++,
        ],
        ["timing/baseline-1/samples.json", (d) => d.pop()],
    ]) {
        const old = data.get(file),
            value = JSON.parse(old);
        mutate(value);
        data.set(file, Buffer.from(JSON.stringify(value)));
        const current = reviews.map((r) =>
            file === r.block + "/summary.json"
                ? { ...r, report: hash(data.get(file)) }
                : r,
        );
        expect(() => verify(current), file).toThrow();
        data.set(file, old);
    }
}, 30000);

it("rejects a regenerated block with different seeded corpora and a mismatched standalone benchmark", async () => {
    const { performanceEvidence } = await import("./readiness-performance.mjs");
    const { benchmark } = await import("./readiness.mjs");
    const repo = await repositories(baseline, candidate);
    const change = (seeded, kind) => {
        const other = "1".repeat(64);
        if (kind === "size") {
            seeded.results.medium.actual.corpus_sha256 = other;
            seeded.costs.medium.corpus_sha256 = other;
        } else
            seeded.scenarios.check_fixtures_medium.actual.corpus_sha256 = other;
        return seeded;
    };
    for (const kind of ["size", "scenario"]) {
        const phaseZero = seededBudget();
        delete phaseZero.costs;
        expect(() => benchmark(seededBudget(), phaseZero)).not.toThrow();
        expect(() =>
            benchmark(change(seededBudget(), kind), phaseZero),
        ).toThrow(/phase 0 seeded corpus/);
        // Recreate every resource sample, summary and review digest on the other corpus.
        const { control, data, reviews } = await paired(
            repo,
            baseline,
            candidate,
            (block) =>
                block === "resources"
                    ? change(seededBudget(), kind)
                    : seededBudget(),
        );
        const verify = (cost) =>
            performanceEvidence(
                (file) => data.get(file),
                control,
                candidate,
                reviews,
                benchmark,
                benchmark(cost),
            );
        expect(() => verify(seededBudget())).toThrow(/seeded corpus/);
        expect(() => verify(change(seededBudget(), kind))).toThrow(
            /seeded corpus/,
        );
    }
}, 30000);

function performanceChecks(repo, data, reviews, candidate, ORIGINAL) {
    repo.save("cost.json", seededBudget());
    const digests = { "cost.json": hash(repo.input("cost.json")) };
    for (const name of ["frozen", "final"])
        for (const report of ["workload", "comparison"]) {
            const file = name + "/" + report + ".json";
            digests[file] = hash(repo.input(file));
        }
    for (const [file, bytes] of data) {
        const absolute = path.join(repo.dir, file);
        mkdirSync(path.dirname(absolute), { recursive: true });
        writeFileSync(absolute, bytes);
        digests[file] = hash(bytes);
    }
    return {
        candidate,
        baseline: ORIGINAL,
        optimizationBaseline: baseline,
        performanceReviews: reviews,
        digests,
    };
}

vi.mock("node:child_process", async (original) => {
    const actual = await original();
    return { ...actual, execFileSync: vi.fn(actual.execFileSync) };
});

it("joins synthetic evidence into a ready owner review without contacting a remote or client", async () => {
    const { readiness } = await import("./readiness.mjs");
    const { ORIGINAL } = await import("./workflow-ledger.mjs");
    const { cwd, git, commit, refresh } = repository();
    const base = git("rev-parse", "main");
    const revisions = Array.from({ length: 7 }, (_, i) => {
        commit("phase-" + i);
        return git("rev-parse", "HEAD");
    });
    commit("final");
    const tip = refresh();
    const repo = await repositories(baseline, tip);
    const { data, reviews } = await paired(repo, baseline, tip, seededBudget);
    const checks = performanceChecks(repo, data, reviews, tip, ORIGINAL);
    const { addWorkflows } = await import("./fixtures/readiness-workflows.mjs");
    addWorkflows(repo, checks, revisions, seededBudget());
    repo.save("checks.json", checks);
    // Keep every Git check, substituting only the synthetic clone and original commit.
    const real = await vi.importActual("node:child_process");
    const root = fileURLToPath(new URL("../../", import.meta.url));
    execFileSync.mockImplementation((file, args, options) => {
        if (file === "git" && options?.cwd === root) {
            return real.execFileSync(
                file,
                args.map((arg) => (arg === ORIGINAL ? base : arg)),
                { ...options, cwd },
            );
        }
        return real.execFileSync(file, args, options);
    });
    onTestFinished(() => execFileSync.mockReset());
    const result = await readiness(repo.dir, tip);
    expect(result.blockers).toEqual([]);
    expect(result).toMatchObject({
        status: "ready-for-owner-review",
        candidate: tip,
        scored: 90,
        planned: 90,
        refs: { base, implementation: tip },
        reviewedRegressions: { timing: 1, resources: 1 },
    });
}, 30000);

it("requires a pinned, independently validated control when comparing Rust coverage", async () => {
    const { repositoryEvidence } = await import("./readiness-performance.mjs");
    const { input } = await repositories(baseline, candidate);
    await expect(
        repositoryEvidence(input, candidate, "b".repeat(40)),
    ).rejects.toThrow();
    await expect(
        repositoryEvidence(
            input,
            candidate,
            "80d0f273660bfa22380047e8e8398baca0433190",
        ),
    ).rejects.toThrow();
});

it("reports only coverage and digest changes and rejects altered facts or missing scans", async () => {
    const { coverageDelta } = await import("./readiness-performance.mjs");
    const { json } = await repositories(baseline, candidate);
    const a = json("frozen/candidate.json"),
        b = json("frozen/candidate.json");
    const r = b.rows[0],
        s = b.scans[0];
    const previous = r.semanticHash;
    r.semanticHash = "b".repeat(64);
    s.envelope.data.edges = 10;
    expect(coverageDelta(a, b)).toEqual({
        answers: [
            [r.target, r.caseId, r.mode, r.transport, previous, r.semanticHash],
        ],
        scans: [
            [
                s.target,
                s.mode,
                s.commit,
                "edges",
                a.scans[0].envelope.data.edges,
                10,
            ],
        ],
    });
    r.facts = ["unreviewed"];
    expect(() => coverageDelta(a, b)).toThrow();
    b.rows[0] = a.rows[0];
    b.scans.pop();
    expect(() => coverageDelta(a, b)).toThrow();
});
