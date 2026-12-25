/** Private replay across a clean analyzer checkout and disposable, source-pinned trees. */
import assert from "node:assert/strict";
import { mkdir, readdir, realpath, writeFile } from "node:fs/promises";
import path from "node:path";
import { performance } from "node:perf_hooks";
import { parseArgs } from "node:util";
import {
    localGit,
    loadPrivateCorpus,
    loadPrivateKeys,
    outsideGit,
    withSnapshot,
} from "./corpus-data.mjs";
import { cli } from "./probe-client.mjs";
import { corpusSession } from "./probe.mjs";
import {
    cliQuery,
    replayCase,
    semanticHash,
    verifyDispatch,
} from "./corpus-query.mjs";

/** Reconstruct the expected workload independently of the observed sessions. */
export function compareReplay({ cases, rows, analyzer }) {
    const comparisons = [];
    const indexes = new Set();
    assert.equal(rows.length, cases.length * 6, "incomplete schedule");
    const groups = new Map();
    for (const row of rows) {
        assert.ok(
            ["ok", "unsupported", "ambiguous", "unresolved", "error"].includes(
                row.status,
            ),
            "invalid status",
        );
        const key = row.caseId + "/" + row.transport + "/" + row.mode;
        assert.ok(!groups.has(key), "duplicate schedule");
        groups.set(key, row);
    }
    const scans = new Map();
    const projects = new Map();
    for (const { id, target, commit, query } of cases) {
        for (const mode of ["cold", "warm", "incremental"]) {
            for (const transport of ["cli", "mcp"]) {
                const row = groups.get(id + "/" + transport + "/" + mode);
                assert.ok(
                    row &&
                        row.target === target &&
                        row.commit === commit &&
                        row.analyzer === analyzer &&
                        row.tool === query.tool,
                    "wrong schedule or revision",
                );
                if (!projects.has(target)) projects.set(target, row.project_id);
                assert.ok(
                    row.project_id && row.project_id === projects.get(target),
                    "project identity changed",
                );
                if (row.status === "ok") {
                    verifyDispatch(row, query);
                    assert.equal(
                        semanticHash(row),
                        row.semanticHash,
                        "answer or request changed",
                    );
                }
                const scan =
                    target +
                    "/" +
                    (mode === "incremental" ? "advanced" : "full");
                if (!scans.has(scan)) {
                    assert.ok(
                        row.index && row.snapshot && !indexes.has(row.index),
                        "reused index",
                    );
                    indexes.add(row.index);
                    scans.set(scan, row);
                }
                const seed = scans.get(scan);
                assert.ok(
                    row.index === seed.index && row.snapshot === seed.snapshot,
                    "wrong index or snapshot",
                );
                const compare = (baselineTransport, baselineMode) => {
                    const baseline = groups.get(
                        id + "/" + baselineTransport + "/" + baselineMode,
                    );
                    const matching =
                        row.status === "ok" &&
                        baseline.status === "ok" &&
                        row.semanticHash === baseline.semanticHash;
                    comparisons.push({
                        target,
                        caseId: id,
                        transport,
                        mode,
                        baselineTransport,
                        baselineMode,
                        matching,
                        status: row.status,
                    });
                };
                if (mode !== "cold") compare(transport, "cold");
                if (transport === "mcp") compare("cli", mode);
            }
        }
    }
    return comparisons;
}

/** Measure the complete CLI subprocess, including startup and output decoding. */
async function measure(ctx, argv) {
    const before = performance.now();
    const result = await cli(ctx, argv);
    return { ...result, elapsedMs: performance.now() - before };
}

/** Scan without external enrichers. Complete local history synchronously before measuring reads. */
async function scan(ctx, mode, commit) {
    const phase =
        mode === "incremental"
            ? mode
            : commit === ctx.commit
              ? "cold"
              : "parent";
    if (ctx.observe?.begin) ctx = { ...ctx, profile: ctx.observe.begin(phase) };
    const result = await measure(ctx, [
        "scan",
        ctx.project,
        "--mode=" + mode,
        "--no-enrichers",
        ...(ctx.workers ? ["--language-concurrency=" + ctx.workers] : []),
    ]);
    const { project_id, snapshot_id: snapshot, data } = result.envelope;
    assert.ok(project_id && snapshot, "missing published scan");
    assert.equal(data.mode, mode);
    const history = [];
    if (ctx.tools.has("file_history")) {
        do {
            history.push(
                await measure(ctx, [
                    "history-refresh",
                    ctx.project,
                    "--foreground",
                ]),
            );
        } while (
            history.at(-1).envelope.status === "building" &&
            history.length < 16
        );
    }
    ctx.observe?.end?.(phase);
    return {
        ...result,
        commit,
        mode,
        project_id,
        snapshot,
        index: ctx.dataDir,
        history,
    };
}

/** Each mode opens a new server. Both transports query the same graph with no intervening scan. */
async function queryMode(ctx, mode, cases, rows) {
    const opened = await measure(ctx, ["list-projects", "--include-roots"]);
    const { envelope } = opened;
    ctx.observe?.open(mode, opened.elapsedMs);
    const project = envelope.data.projects.find((p) => p.root === ctx.project);
    assert.ok(
        project?.id === ctx.project_id &&
            project.active_snapshot_id === ctx.snapshot,
        "index changed",
    );
    const run = async (transport, send) => {
        for (const { id, query } of cases) {
            const result = await replayCase({ ...ctx, transport }, query, send);
            ctx.observe?.answer(mode, transport);
            rows.push({
                target: ctx.target,
                commit: ctx.commit,
                analyzer: ctx.analyzer,
                index: ctx.dataDir,
                project_id: ctx.project_id,
                snapshot: ctx.snapshot,
                transport,
                mode,
                caseId: id,
                ...result,
            });
        }
    };
    await run("cli", (tool, args) => cliQuery(ctx, tool, args));
    await corpusSession(ctx, async (tools, send) => {
        assert.deepEqual(tools, ctx.tools, "tool capabilities changed");
        await run("mcp", send);
    });
}

/** Never share an index between targets or between a rebuild and its incremental control. */
export async function replayTarget({
    target,
    cases,
    scratch,
    analyzer,
    checkout,
    observe,
    workers,
}) {
    const rows = [],
        scans = [];
    assert.ok(
        cases.length &&
            cases.every(
                (c) => c.target === target.id && c.commit === target.commit,
            ),
        "missing or mismatched workload",
    );
    for (const incremental of [false, true]) {
        await withSnapshot(
            target,
            scratch,
            async (snapshot) => {
                const { dataRoot: dataDir, checkout: project } = snapshot;
                assert.deepEqual(await readdir(dataDir), [], "reused index");
                const ctx = {
                    target: target.id,
                    commit: target.commit,
                    analyzer,
                    checkout,
                    project,
                    dataDir,
                    timeoutMs: 600000,
                    observe,
                    workers,
                };
                ctx.tools = await corpusSession(ctx, (tools) => tools);
                if (!incremental) observe?.start();
                const base = await scan(
                    ctx,
                    "full",
                    incremental ? target.parent : target.commit,
                );
                if (incremental)
                    assert.equal(
                        base.project_id,
                        scans[0].project_id,
                        "project identity changed",
                    );
                scans.push({ ...base, target: target.id, tree: snapshot.tree });
                let active = base;
                if (incremental) {
                    await snapshot.advance();
                    active = await scan(ctx, "incremental", target.commit);
                    assert.equal(active.project_id, base.project_id);
                    assert.notEqual(active.snapshot, base.snapshot);
                    scans.push({
                        ...active,
                        target: target.id,
                        tree: snapshot.tree,
                    });
                }
                ctx.project_id = active.project_id;
                ctx.snapshot = active.snapshot;
                for (const mode of incremental
                    ? ["incremental"]
                    : ["cold", "warm"]) {
                    await queryMode(ctx, mode, cases, rows);
                    if (mode === "warm" && observe)
                        await observe.warm(ctx, cases);
                }
                await observe?.storage?.(
                    incremental ? "incremental" : "cold",
                    dataDir,
                );
            },
            { incremental },
        );
    }
    return { rows, scans };
}

/** Refuse to attribute tracked modifications to the analyzer's recorded commit. */
export async function revision(checkout) {
    assert.equal(
        (await localGit(checkout, "rev-parse", "--show-toplevel")).trim(),
        checkout,
    );
    assert.equal(
        await localGit(
            checkout,
            "status",
            "--porcelain",
            "--untracked-files=no",
        ),
        "",
        "dirty analyzer checkout",
    );
    return (await localGit(checkout, "rev-parse", "HEAD")).trim();
}

/** Write private checkpoints only after verifying the source and analyzer pins. */
export async function main() {
    const option = { type: "string" };
    const { values } = parseArgs({
        options: { manifest: option, checkout: option, out: option },
    });
    const file = await realpath(values.manifest);
    const checkout = await realpath(values.checkout);
    const manifest = await loadPrivateCorpus(file);
    for (const target of manifest.targets)
        assert.ok(
            checkout !== target.path &&
                !checkout.startsWith(target.path + path.sep),
            "use a separate analyzer checkout",
        );
    const analyzer = await revision(checkout);
    const { cases } = await loadPrivateKeys(file, manifest);
    const out = path.resolve(values.out);
    await outsideGit(path.dirname(out));
    await mkdir(out, { mode: 0o700 }).catch((e) => {
        if (e.code !== "EEXIST") throw e;
    });
    const scratch = await outsideGit(path.dirname(file));
    const output = await outsideGit(out);
    assert.deepEqual(await readdir(output), [], "output must be empty");
    const report = {
        analyzer,
        keysSha256: manifest.keys.sha256,
        rows: [],
        scans: [],
    };
    const save = async (name, data) =>
        writeFile(
            path.join(output, name + ".json"),
            JSON.stringify(data) + "\n",
            { flag: "wx", mode: 0o600 },
        );
    for (const target of manifest.targets) {
        const workload = cases.filter((c) => c.target === target.id);
        const result = await replayTarget({
            target,
            cases: workload,
            scratch,
            analyzer,
            checkout,
        });
        assert.equal(await revision(checkout), analyzer, "analyzer changed");
        const comparisons = compareReplay({
            cases: workload,
            analyzer,
            rows: result.rows,
        });
        await save("target-" + target.id, {
            analyzer,
            keysSha256: report.keysSha256,
            ...result,
            comparisons,
        });
        report.rows.push(...result.rows);
        report.scans.push(...result.scans);
    }
    report.comparisons = compareReplay({ ...report, cases });
    await save("results", report);
    if (report.rows.some((r) => r.status === "error")) process.exitCode = 1;
}
