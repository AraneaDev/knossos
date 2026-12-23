// Offline experiment only. Never replace the public MCP envelope with this view.
import assert from "node:assert/strict";
import { Buffer } from "node:buffer";
import { execFileSync } from "node:child_process";
import { mkdtemp, mkdir, readFile, readdir, rm } from "node:fs/promises";
import os from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { cli, connect, legacy } from "./probe-client.mjs";
import {
    prepareWorkflow,
    applyWorkflowEdit,
    WORKFLOW_IDS,
    verifyWorkflowState,
} from "./workflows.mjs";
import { restrict } from "./trial-graph.mjs";
import { score } from "./workflow-score.mjs";

const size = (x) => Buffer.byteLength(JSON.stringify(x));
export function compact(name, r) {
    if (
        r.schema_version !== 2 ||
        r.error ||
        r.freshness?.state !== "fresh" ||
        !r.answer ||
        !r.presentation ||
        Object.entries(r.presentation).some(
            ([section, p]) =>
                p.more &&
                !(
                    name === "test_impact" &&
                    ["evidence", "test_declarations"].includes(section)
                ),
        )
    )
        return r;
    const d = r.data;
    let data;
    switch (name) {
        case "list_usages":
            data = {
                target: d.target,
                usages: d.usages.map(
                    ({
                        path,
                        start_line,
                        end_line,
                        source,
                        kind,
                        confidence,
                        test,
                    }) => ({
                        path,
                        start_line,
                        end_line,
                        source,
                        kind,
                        confidence,
                        test,
                    }),
                ),
            };
            break;
        case "verify_test_doubles":
            data = { symbol: d.symbol, doubles: d.doubles, summary: d.summary };
            break;
        case "test_impact": {
            const sites = (rows) =>
                rows.map(
                    ({ path, reason_code, distance, path_confidence }) => ({
                        path,
                        reason_code,
                        distance,
                        path_confidence,
                    }),
                );
            data = {
                changed_files: d.changed_files,
                unresolved_files: d.unresolved_files,
                test_files: sites(d.test_files),
                test_files_via_wiring: sites(d.test_files_via_wiring),
                bounds: { max_depth: d.bounds.max_depth },
            };
            break;
        }
        default:
            return r;
    }
    const result = {
        project_id: r.project_id,
        snapshot_id: r.snapshot_id,
        answer: r.answer,
        freshness: { state: r.freshness.state },
        warnings: r.warnings,
        actions: r.actions,
        data,
    };
    // Keep the first auxiliary pages with their exact counts and next actions.
    // A missing primary row must never masquerade as an empty result.
    if (Object.values(r.presentation).some((p) => p.more)) {
        result.presentation = r.presentation;
        result.evidence = r.evidence;
        data.test_declarations = d.test_declarations;
    }
    if (r.answer.state !== "complete")
        Object.assign(result, {
            summary: r.summary,
            presentation: r.presentation,
        });
    return size(result) < size(r) ? result : r;
}

// The scripts below understand only the generated PHP fixtures. They consume
// serialized evidence plus explicitly counted repository reads. No labels.
const price = "src/Price.php";
const paths = (rows) => rows.map((row) => row.path);
async function solve(task, turn, query, read, files, history) {
    if (task === "recover") {
        const search = (file, max_depth) =>
            query("test_impact", { files: [file], max_depth });
        const missing = await search("src/Prices.php", 1);
        assert(missing.answer.reasons.includes("unresolved_files"));
        const unresolved = missing.data.unresolved_files;
        const corrected = unresolved[0].replace(/s\.php$/, ".php");
        assert(files.includes(corrected));
        const shallow = await search(corrected, 1);
        assert(shallow.answer.reasons.includes("depth_horizon"));
        const deep = await search(corrected, 12);
        const leaf = await search("src/Leaf.php", 12);
        for (const r of [deep, leaf]) {
            assert.equal(r.answer.state, "complete");
            assert.equal(r.data.bounds.max_depth, 12);
        }
        assert.equal(
            leaf.data.test_files.length +
                leaf.data.test_files_via_wiring.length,
            0,
        );
        return {
            unresolved,
            correction: deep.data.changed_files,
            leafWithoutTests: leaf.data.changed_files,
            oneHopTests: paths(shallow.data.test_files),
            tests: paths(deep.data.test_files),
            clean: false,
        };
    }
    async function complete(tool, args) {
        const r = await query(tool, args);
        assert.equal(r.answer.state, "complete");
        return r.data;
    }
    const { doubles } = await complete("verify_test_doubles", {
        symbol: "App\\Price",
    });
    if (turn) {
        const broken = doubles
            .filter((d) => !d.valid)
            .flatMap((d) => d.findings)
            .filter((f) => f.category === "GHOST_MEMBER");
        return {
            brokenMock: broken.map((f) => f.file + ":" + f.line),
            rerun: broken.map((f) => f.file),
            clean: false,
        };
    }
    const mockSetup = [];
    if (task === "select" || task === "trace") {
        for (const d of doubles.filter((d) => d.members.includes("cost"))) {
            const lines = (await read(d.file)).split("\n");
            const matches = lines.flatMap((line, i) =>
                line.includes("->method('cost')") ? [i + 1] : [],
            );
            assert.equal(matches.length, 1);
            mockSetup.push(d.file + ":" + matches[0]);
        }
    }
    const calls =
        task === "select"
            ? []
            : (
                  await complete("list_usages", { symbol: "App\\Price::cost" })
              ).usages.filter((u) => u.kind === "calls");
    const directCalls = calls.map((c) => c.path + ":" + c.start_line);
    if (task === "trace") return { directCalls, mockSetup, clean: false };
    const impact = await complete("test_impact", { files: [price] });
    const tests = paths(impact.test_files).filter(
        (p) => !doubles.some((d) => d.file === p),
    );
    if (task === "select")
        return {
            tests,
            mockSetup,
            wiringOnly: paths(impact.test_files_via_wiring),
            clean: false,
        };
    if (task === "rename") return { directCalls, tests, clean: false };
    // Only the synthetic shop has one constant return and literal assertSame
    // expectations. Refuse an unfamiliar diff rather than infer assertion drift.
    const { log, diff } = history;
    const commits = log
        .trim()
        .split(/^[0-9a-f]+ /m)
        .slice(1)
        .map((block) => Array.from(block.matchAll(/^M\t(.+)$/gm), (m) => m[1]));
    const changed = commits[0].filter((f) => f !== price);
    const changedDependants = changed.filter((p) =>
        calls.some((c) => c.path === p),
    );
    const historicalOnly = changed.filter(
        (p) =>
            !changedDependants.includes(p) &&
            commits.filter(
                (group) => group.includes(price) && group.includes(p),
            ).length > 1,
    );
    const delta = diff
        .split("diff --git ")
        .find((chunk) => chunk.startsWith("a/" + price + " "));
    const amount = Number(delta.match(/^\+\s+return (\d+);/m)[1]);
    const staleAssertions = [];
    for (const test of tests) {
        const source = await read(test);
        const expected = Number(source.match(/assertSame\((\d+),/)[1]);
        const caller = calls.find((c) =>
            source.includes("new " + path.basename(c.path, ".php") + "("),
        );
        const plus =
            caller && changedDependants.includes(caller.path)
                ? Number(
                      (await read(caller.path)).match(/->cost\(\) \+ (\d+)/)[1],
                  )
                : 0;
        if (expected !== amount + plus) staleAssertions.push(test);
    }
    return {
        changedDependants,
        historicalOnly,
        tests,
        staleAssertions,
        clean: false,
    };
}
async function measure(tmp, task, transport, seed) {
    const fixture = await prepareWorkflow(task, tmp, seed);
    const { project } = fixture;
    const answers = [],
        states = [];
    let defaultBytes = 0,
        compactBytes = 0,
        extraBytes = 0,
        calls = 0,
        reads = 0;
    const snapshots = new Set();
    for (let turn = 0; turn < fixture.prompts.length; turn++) {
        if (turn) await applyWorkflowEdit(fixture);
        const ctx = {
            project,
            checkout: path.resolve(import.meta.dirname, "../.."),
            dataDir: path.join(tmp, task + turn),
            transport,
            timeoutMs: 10000,
        };
        await mkdir(ctx.dataDir);
        const {
            envelope: { project_id, snapshot_id },
        } = await cli(ctx, ["scan", project]);
        assert(snapshot_id && !snapshots.has(snapshot_id));
        snapshots.add(snapshot_id);
        const files =
            task === "recover"
                ? (await readdir(path.join(project, "src"))).map(
                      (p) => "src/" + p,
                  )
                : [];
        if (files.length) extraBytes += size(files);
        const git = (...args) =>
            execFileSync("git", args, {
                cwd: project,
                encoding: "utf8",
                env: {
                    PATH: process.env.PATH,
                    GIT_CONFIG_GLOBAL: "/dev/null",
                    GIT_CONFIG_NOSYSTEM: "1",
                },
            });
        let history;
        if (task === "review") {
            history = {
                log: git("log", "--name-status", "--format=%h %s"),
                diff: git("diff", "HEAD^", "HEAD"),
            };
            extraBytes += Buffer.byteLength(history.log + history.diff);
        }
        await connect(ctx, "stdio", async ({ request }) => {
            const requests = [];
            const sources = [];
            async function query(name, args) {
                const params = restrict(
                    {
                        method: "tools/call",
                        params: { name, arguments: { project_id, ...args } },
                    },
                    project_id,
                ).params;
                const r = (await request(++calls, "tools/call", params)).result
                    .structuredContent;
                assert.equal(r.project_id, project_id);
                assert.equal(r.snapshot_id, snapshot_id);
                assert.equal(r.freshness.state, "fresh");
                const view = compact(name, r);
                assert.deepEqual(view.answer, r.answer);
                assert.deepEqual(view.warnings, r.warnings);
                assert.deepEqual(view.actions, r.actions);
                for (const [key, p] of Object.entries(r.presentation)) {
                    if (p.more) {
                        assert.deepEqual(view.presentation[key], p);
                        assert.deepEqual(view.data[key], r.data[key]);
                        assert.deepEqual(view.evidence, r.evidence);
                    }
                }
                states.push(r.answer.state);
                defaultBytes += size(r);
                compactBytes += size(view);
                requests.push({ name, args, view: JSON.stringify(view) });
                return r;
            }
            async function read(file) {
                assert(/^(src|tests)\/[a-zA-Z0-9_]+\.php$/.test(file));
                const source = await readFile(path.join(project, file), "utf8");
                extraBytes += Buffer.byteLength(source);
                reads++;
                sources.push({ file, source });
                return source;
            }
            const full = await solve(task, turn, query, read, files, history);
            const reduced = await solve(
                task,
                turn,
                (name, args) => {
                    const item = requests.shift();
                    assert.equal(item.name, name);
                    assert.deepEqual(item.args, args);
                    return JSON.parse(item.view);
                },
                (file) => {
                    const item = sources.shift();
                    assert.equal(item.file, file);
                    return item.source;
                },
                files,
                history,
            );
            assert.equal(requests.length + sources.length, 0);
            assert.deepEqual(reduced, full);
            answers.push(JSON.stringify(reduced));
        });
        await verifyWorkflowState(fixture, { edited: Boolean(turn) });
    }
    const outcome = score(task, answers);
    assert.equal(outcome.success, 1, task + " " + JSON.stringify(outcome));
    return {
        task,
        turns: answers.length,
        calls,
        reads,
        states,
        defaultBytes,
        compactBytes,
        extraBytes,
        success: outcome.success,
    };
}
export async function replay(transport = legacy, seed = 24301) {
    const tmp = await mkdtemp(path.join(os.tmpdir(), "knossos-compact-"));
    try {
        const rows = [];
        for (const task of WORKFLOW_IDS)
            rows.push(await measure(tmp, task, transport, seed));
        return rows;
    } finally {
        await rm(tmp, { recursive: true, force: true });
    }
}
if (process.argv[1] === fileURLToPath(import.meta.url))
    console.log(JSON.stringify(await replay(), null, 2));
