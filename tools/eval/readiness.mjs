import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { readFileSync, realpathSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { parseArgs } from "node:util";
import {
    optimizationBaseline,
    repositoryEvidence,
    performanceEvidence,
} from "./readiness-performance.mjs";
import { ORIGINAL } from "./workflow-ledger.mjs";
import { pairedReport } from "./workflow-report.mjs";
import { verdict } from "./workflow-run.mjs";
import { strictSchedule } from "./workflow-strict.mjs";

const root = fileURLToPath(new URL("../../", import.meta.url));
const sha = (x) => typeof x === "string" && /^[0-9a-f]{40}$/.test(x);
const hash = (data) => createHash("sha256").update(data).digest("hex");
const nonempty = (x) => typeof x === "string" && x.trim().length > 0;
const config = (name) =>
    readFileSync(path.join(root, "benchmarks", name + ".json"));
const plan = hash(config("workflows"));
const budgets = JSON.parse(config("budgets"));
const { costs } = JSON.parse(config("history-budgets"));
const refs = [
    "main",
    "codex/agent-first-knossos",
    "codex/agent-first-implementation",
];

function git(cwd, ...args) {
    return execFileSync(
        "git",
        ["--no-optional-locks", "--no-replace-objects", ...args],
        {
            cwd,
            encoding: "utf8",
            stdio: ["ignore", "pipe", "ignore"],
            timeout: 30000,
            env: {
                ...process.env,
                GIT_TERMINAL_PROMPT: "0",
                GIT_NO_LAZY_FETCH: "1",
            },
        },
    ).trimEnd();
}

// Compare advertised tips to the full clone without fetching or updating refs.
export function branches(cwd, candidate) {
    const read = (...args) => git(cwd, ...args);
    assert(sha(candidate));
    assert.equal(read("rev-parse", "--is-shallow-repository"), "false");
    assert.equal(read("rev-parse", "HEAD"), candidate);
    read("diff", "--quiet", "--no-ext-diff", "HEAD", "--");
    read("diff", "--cached", "--quiet", "--no-ext-diff", "HEAD", "--");
    const heads = refs.map((name) => "refs/heads/" + name);
    const remote = read(
        "ls-remote",
        "--refs",
        "--exit-code",
        "origin",
        ...heads,
    ).split("\n");
    const [base, planning, implementation] = refs.map((name, i) => {
        const id = read(
            "rev-parse",
            "--verify",
            "refs/remotes/origin/" + name + "^{commit}",
        );
        assert(sha(id) && remote.includes(id + "\t" + heads[i]));
        return id;
    });
    assert.equal(implementation, candidate);
    const proposed = base + ".." + candidate;
    const history = new Set(read("rev-list", proposed).split("\n"));
    for (const commit of read("rev-list", base + ".." + planning).split("\n"))
        assert(!commit || !history.has(commit), "Merged planning history");
    assert.equal(
        read(
            "log",
            "--full-history",
            "-m",
            "--format=%H",
            proposed,
            "--",
            "docs/superpowers/",
            ".superpowers/",
        ),
        "",
    );
    const paths = read(
        "diff",
        "--no-ext-diff",
        "--name-status",
        base + "..." + candidate,
    );
    return { base, planning, implementation, paths };
}

function within(actual, limits, control = false) {
    for (const [key, limit] of Object.entries(limits)) {
        const value = actual[key];
        assert(
            Number.isFinite(value) && value > 0 && (control || value <= limit),
        );
    }
}
/** Phase 0 predates history costs but records all seeded sizes and scenarios. */
function seededDigests(data) {
    const pins = {};
    for (const [section, names] of [
        ["results", budgets.sizes],
        ["scenarios", budgets.scenarios],
    ]) {
        pins[section] = {};
        for (const name of Object.keys(names)) {
            const digest = data[section][name].actual.corpus_sha256;
            assert.match(
                digest,
                /^[a-f0-9]{64}$/,
                "missing seeded corpus digest",
            );
            pins[section][name] = digest;
        }
    }
    return pins;
}

export function benchmark(data, phaseZero) {
    const pins = seededDigests(data);
    if (phaseZero !== undefined)
        assert.deepEqual(
            pins,
            seededDigests(phaseZero),
            "phase 0 seeded corpus changed",
        );
    assert.equal(data.schema_version, 1);
    assert.equal(data.passed, true);
    assert.deepEqual(data.violations, []);
    for (const [name, limits] of Object.entries(budgets.scenarios)) {
        const result = data.scenarios[name];
        assert.deepEqual(result.limits, limits);
        within(result.actual, limits);
    }
    for (const [name, limits] of Object.entries(budgets.sizes)) {
        const { actual, limits: observed } = data.results[name];
        assert.deepEqual(observed, limits);
        const { files_per_language, ...metrics } = limits;
        assert.equal(actual.source_files, 3 * files_per_language);
        within(actual, metrics);
        const sample = data.costs[name];
        assert.equal(sample.corpus_sha256, actual.corpus_sha256);
        assert.deepEqual(sample.limits, costs[name]);
        for (const phase of ["cold", "warm", "incremental"]) {
            const { disabled, combined, history } = sample[phase];
            within(disabled, costs[name].combined, true);
            assert.equal(disabled.git_log_calls, 0);
            assert.equal(disabled.sidecar_bytes, 0);
            within(combined, costs[name].combined);
            within(history, costs[name].history);
        }
    }
    return pins;
}

function revision(meta, runner, target) {
    assert.equal(meta.complete, true);
    assert.equal(meta.exitCode, 0);
    for (const [record, commit] of [
        [meta.runner, runner],
        [meta.target, target],
    ]) {
        assert.equal(record.commit, commit);
        assert.equal(record.dirty, false);
        assert.equal(record.trackedDirty, false);
    }
}

const lines = (data) =>
    data
        .toString()
        .trim()
        .split("\n")
        .map((line) => JSON.parse(line));
export function deterministic(candidate, meta, summary, rows) {
    revision(meta, candidate, candidate);
    assert.equal(meta.strict, true);
    assert.equal(meta.planSha256, plan);
    assert.deepEqual(meta.parity, [
        "selection",
        "unresolved",
        "denied",
        "before",
        "impact",
        "page",
        "expired",
        "malformed",
        "mixed",
        "worker",
        "stale",
        "after",
    ]);
    strictSchedule(candidate, rows);
    const snapshots = new Map();
    const groups = Object.groupBy(rows, (r) =>
        [r.fixture, r.condition, r.transport].join("/"),
    );
    for (const group of Object.values(groups)) {
        for (const row of group) {
            if (row.caseId === "scan") {
                assert(nonempty(row.snapshot));
                snapshots.set(row.fixture, row.snapshot);
            }
            if (!row.beforeDispatch)
                assert.equal(row.snapshot, snapshots.get(row.fixture));
            assert.equal(row.verdict, "pass");
            assert.equal(
                verdict(candidate, row.fixture, row, group, true),
                "pass",
            );
        }
    }
    assert.deepEqual(summary, {
        commit: candidate,
        planSha256: plan,
        exitCode: 0,
        parity: meta.parity,
        rows: rows.map(
            ({ fixture, condition, transport, caseId, verdict }) => ({
                fixture,
                condition,
                transport,
                caseId,
                verdict,
            }),
        ),
    });
}

function archive(phases, read, candidate, original) {
    assert.equal(phases.length, 7);
    let previous = ORIGINAL;
    let phaseZero;
    for (const [i, p] of phases.entries()) {
        assert.equal(p.phase, i);
        assert.equal(p.rollback, previous);
        assert(
            sha(p.commit) && p.commit !== previous && p.commit !== candidate,
        );
        git(root, "merge-base", "--is-ancestor", previous, p.commit);
        previous = p.commit;
        const id = p.commit.slice(0, 8);
        const dir = "agent-first/runs/" + (i ? "candidate-" : "") + id + "/";
        const input = (file) => read("archive/" + file, p.digests[file]);
        const meta = JSON.parse(input(dir + "manifest.json"));
        revision(meta, p.commit, i ? p.commit : ORIGINAL);
        if (!i) assert.deepEqual(original, meta);
        const rows = lines(input(dir + "rows.jsonl"));
        assert.equal(rows.length, 196);
        const counts = Object.fromEntries(
            Object.entries(Object.groupBy(rows, (r) => r.verdict)).map(
                ([k, v]) => [k, v.length],
            ),
        );
        assert.deepEqual(p.workflows, counts);
        if (i) assert.equal(counts.pass, 196);
        else assert.deepEqual(counts, { pass: 137, "known-failure": 59 });
        const report = JSON.parse(input(dir + "benchmark.json"));
        assert.equal(report.passed, true);
        if (!i) phaseZero = report;
        input("sdd/phase-" + i + "/progress.md");
        if (i) {
            const junit = input("agent-first/" + id + ".junit.xml").toString();
            assert(
                p.php.testcase > 0 &&
                    p.php.testcase === junit.match(/<testcase\b/g)?.length,
            );
            assert.equal(p.php.failure, 0);
            assert.equal(p.php.error, 0);
            assert(!/<(?:failure|error)\b/.test(junit));
        }
    }
    git(root, "merge-base", "--is-ancestor", previous, candidate);
    return phaseZero;
}

export function comparison(report, checks, digest, candidate) {
    const blockers = new Set();
    if (report.runner !== candidate || report.candidate !== candidate)
        blockers.add("comparison revision");
    for (const name of ["claude", "codex"]) {
        const client = checks.clients?.[name];
        const rows = report.units.filter((u) => u.client === name);
        if (
            client?.live !== true ||
            !nonempty(client.version) ||
            !rows.length ||
            rows.some(
                (u) => u.status !== "ok" || u.clientVersion !== client.version,
            )
        )
            blockers.add("live " + name);
    }
    if (!report.complete) blockers.add("incomplete paired trials");
    if (report.units.some((u) => u.outcomes?.unsupportedClean))
        blockers.add("unsupported clean claim");
    for (const finding of report.blockers) {
        const reviews = checks.reviews?.filter(
            (r) => r.finding === finding && r.report === digest,
        );
        const review = reviews?.[0];
        if (
            !finding.startsWith("investigate ") ||
            reviews?.length !== 1 ||
            review.disposition !== "accepted" ||
            !nonempty(review.investigation) ||
            !nonempty(review.reason)
        )
            blockers.add(finding);
    }
    return [...blockers];
}

const gates = {
    phpunit: "vendor/bin/phpunit",
    typecheck: "npm run typecheck:mod",
    vitest: "npm run test:mod",
    format: "npm run format:check",
    quality: "tools/quality-container full",
    migration: "",
    cache: "",
};

export async function readiness(run, candidate) {
    const inputs = {},
        blockers = [];
    const attempt = (label, fn) => {
        try {
            return fn();
        } catch {
            blockers.push(label);
        }
    };
    function read(file, digest) {
        const source = path.resolve(run, file);
        assert.equal(realpathSync(source), path.join(realpathSync(run), file));
        const data = readFileSync(source);
        inputs[file] = hash(data);
        if (file !== "checks.json") assert.equal(inputs[file], digest);
        assert(data.length > 0);
        return data;
    }
    // checks.json attests the candidate for legacy logs and cost.json, which lack their own revision.
    const checks =
        attempt("checks.json", () => JSON.parse(read("checks.json"))) ?? {};
    const input = (file) => read(file, checks.digests?.[file]);
    const json = (file) => JSON.parse(input(file));
    if (
        !sha(candidate) ||
        candidate === ORIGINAL ||
        checks.optimizationBaseline !== optimizationBaseline ||
        checks.candidate !== candidate ||
        checks.baseline !== ORIGINAL
    )
        blockers.push("evidence revision");
    for (const [name, command] of Object.entries(gates)) {
        attempt("gate " + name, () => {
            const gate = checks.gates[name];
            assert(nonempty(input("logs/" + name + ".log").toString()));
            assert(nonempty(gate.command));
            if (name === "phpunit")
                assert.match(
                    gate.command,
                    /^vendor\/bin\/phpunit(?: --log-junit[ =][a-zA-Z0-9._/-]+)?$/,
                );
            else if (command) assert.equal(gate.command, command);
            assert.equal(gate.exit, 0);
        });
    }
    const original = attempt("original manifest", () =>
        json("original/manifest.json"),
    );
    const meta = attempt("candidate manifest", () =>
        json("candidate/manifest.json"),
    );
    const phaseZero = attempt("phase acceptance", () =>
        archive(json("phases.json"), read, candidate, original),
    );
    attempt("strict workflows", () =>
        deterministic(
            candidate,
            meta,
            json("candidate/strict.json"),
            lines(input("candidate/rows.jsonl")),
        ),
    );
    const seeded = attempt("benchmark", () => {
        const cost = json("cost.json");
        for (const key of ["candidate", "commit", "revision"])
            if (Object.hasOwn(cost, key)) assert.equal(cost[key], candidate);
        return benchmark(cost, phaseZero);
    });
    const baseline = checks.digests?.["baseline/trials.json"]
        ? attempt("baseline trials", () => json("baseline/trials.json"))
        : null;
    const ledger = attempt("paired trials", () => json("paired/trials.json"));
    const report = attempt("paired evidence", () =>
        pairedReport(ledger, candidate, candidate),
    );
    attempt("reproduce workflow-report.json", () => {
        report.references = {
            original:
                original?.target?.commit === ORIGINAL &&
                original?.complete === true,
            baseline: Array.isArray(baseline?.rows)
                ? baseline.rows.length
                : null,
            candidate:
                meta?.complete === true && meta?.runner?.commit === candidate,
        };
        assert.deepEqual(json("workflow-report.json"), report);
    });
    attempt("client evidence", () =>
        blockers.push(
            ...comparison(
                report,
                checks,
                inputs["workflow-report.json"],
                candidate,
            ),
        ),
    );
    let control;
    try {
        control = await repositoryEvidence(
            input,
            candidate,
            checks.matchedBaseline,
        );
    } catch {
        blockers.push("repository validation");
    }
    const regressions = attempt("paired performance", () =>
        performanceEvidence(
            input,
            control,
            candidate,
            checks.performanceReviews,
            benchmark,
            seeded,
        ),
    );
    if (checks.pathsReviewed !== true) blockers.push("file list review");
    const refs = attempt("branch isolation or freshness", () =>
        branches(root, candidate),
    );
    return {
        status: blockers.length ? "blocked" : "ready-for-owner-review",
        candidate,
        baseline: ORIGINAL,
        optimizationBaseline,
        ...(control?.matchedBaseline
            ? { matchedBaseline: control.matchedBaseline }
            : {}),
        reviewedRegressions: regressions ?? null,
        blockers,
        inputs,
        refs,
        scored: report?.scored ?? null,
        planned: report?.planned ?? null,
        declines: report?.blockers.filter((x) => x.startsWith("investigate ")),
        limitations:
            "Three pairs cannot establish superiority. Resource timings include collector overhead. Logs and live operation require trusted local attestations.",
        rollback:
            "Revert affected implementation commits in reverse order to the recorded checkpoint. Preserve independent edits, scans and notes.",
        migration:
            "Upgrade CLI, server, skills and pane hosts together for major version 2. Restart and reconnect clients. See docs/operate/updating.md.",
        risks: "Repeat ancestry and path checks before a PR and before merge. No permission to merge or release.",
    };
}

if (
    process.argv[1] &&
    path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)
) {
    const {
        values: { run, candidate },
    } = parseArgs({
        options: { run: { type: "string" }, candidate: { type: "string" } },
    });
    if (!run || !sha(candidate))
        throw Error("Expected --run DIR --candidate FULL_SHA");
    const result = await readiness(run, candidate);
    console.log(JSON.stringify(result, null, 2));
    process.exitCode = Number(result.status === "blocked");
}
