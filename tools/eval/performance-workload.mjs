/** Timed reads against the same disposable indexes used for correctness replay. */
import assert from "node:assert/strict";
import { mkdir, mkdtemp, rm, writeFile } from "node:fs/promises";
import path from "node:path";
import { performance } from "node:perf_hooks";
import { cli } from "./probe-client.mjs";
import { compareCodePoints } from "./corpus.mjs";
import {
    collect,
    session,
    switches,
    scanResources,
} from "./performance-resources.mjs";
import {
    cliQuery,
    replayCase,
    semanticHash,
    verifyDispatch,
} from "./corpus-query.mjs";
import { compareReplay, replayTarget } from "./corpus-replay.mjs";

export const workers = 2;

/** The frozen dashboard used scan-dependent IDs to break these exact SQL ties.
 * Keep every original group in place and preserve all duplicate observations. */
function legacyDiagnostics(items) {
    const same = (a, b) =>
        ["severity", "path", "line", "code"].every((key) => a[key] === b[key]);
    const sorted = [];
    for (let start = 0; start < items.length;) {
        let end = start + 1;
        while (end < items.length && same(items[start], items[end])) end++;
        sorted.push(
            ...items
                .slice(start, end)
                .sort(
                    (a, b) =>
                        compareCodePoints(a.message, b.message) ||
                        Number(a.cut) - Number(b.cut) ||
                        compareCodePoints(a.source ?? "", b.source ?? ""),
                ),
        );
        start = end;
    }
    return sorted;
}

/** Hash all ordered fields after removing generated handles, cache paths and timings. */
export function responseHash(tool, envelope, index, build) {
    if (
        tool === "dashboard" &&
        build?.arm === "baseline" &&
        build.preOptimization &&
        build.analyzer === build.preOptimization
    ) {
        const diagnostics = envelope.diagnostics;
        envelope = {
            ...envelope,
            diagnostics: {
                ...diagnostics,
                items: legacyDiagnostics(diagnostics.items),
            },
        };
    }
    // Dashboard cursors are stored by section instead of under a cursor key.
    if (tool === "dashboard" && envelope.pages) {
        const pages = { ...envelope.pages };
        for (const section of ["hubs", "hotspots"]) {
            if (pages[section] != null) {
                assert.match(pages[section], /^[a-f0-9]{64}$/);
                pages[section] = "<cursor>";
            }
        }
        envelope = { ...envelope, pages };
    }
    return semanticHash({ status: "ok", calls: [{ tool, envelope }] }, index);
}

/** Preserve each observation but exclude the first request from the median. */
export async function repeat(scenario, read) {
    const warmup = await read(true);
    const rounds = [];
    assert.match(warmup.semanticHash, /^[a-f0-9]{64}$/);
    for (let i = 0; i < 5; i++) {
        const sample = await read();
        assert.equal(
            sample.semanticHash,
            warmup.semanticHash,
            "answer changed for " + scenario,
        );
        rounds.push(sample);
    }
    return { scenario, warmup, rounds };
}

/** Freeze the complete ordered response, including resolution and paging. */
function checkAnswer(row, expected) {
    assert.equal(row.status, "ok", "missing answer");
    assert.equal(row.project_id, expected.project_id, "project changed");
    assert.equal(
        row.semanticHash,
        expected.semanticHash,
        "answer changed for " + row.caseId,
    );
}

/** Repeat CLI processes separately from requests over one initialized MCP session. */
async function repeatQueries(ctx, cases, frozen, build, resources) {
    const repeated = [];
    const run = async (transport, send) => {
        for (const { id, query } of cases) {
            const reference = frozen.find(
                (r) =>
                    r.caseId === id &&
                    r.mode === "warm" &&
                    r.transport === transport,
            );
            const costs = [];
            if (transport === "cli") resources["cli/" + id] = costs;
            repeated.push(
                await repeat(transport + "/" + id, async () => {
                    const read = (emit) =>
                        replayCase({ ...ctx, transport }, query, emit);
                    let result;
                    if (transport === "cli") {
                        const measured = await collect((profile) =>
                            read((name, args) =>
                                cliQuery({ ...ctx, profile }, name, args),
                            ),
                        );
                        costs.push(measured.costs);
                        result = measured.result;
                    } else result = await read(send);
                    const row = {
                        ...result,
                        transport,
                        caseId: id,
                        project_id: ctx.project_id,
                        snapshot: ctx.snapshot,
                    };
                    checkAnswer(row, reference);
                    verifyDispatch(row, query);
                    const pages = row.calls
                        .filter((c) => c.tool === "continue_result")
                        .map(({ elapsedMs, bytes }) => ({ elapsedMs, bytes }));
                    return {
                        elapsedMs: row.elapsedMs,
                        bytes: row.bytes,
                        semanticHash: row.semanticHash,
                        pages,
                    };
                }),
            );
        }
    };
    await run("cli");
    resources.mcp = await session(ctx, 2, async (tools, send, rest) => {
        assert.deepEqual(tools, ctx.tools);
        await run("mcp", send);
        await rest();
    });
    resources.dashboard = [];
    repeated.push(
        await repeat("dashboard", async (warmup) => {
            const before = performance.now();
            const {
                result: { bytes, envelope },
                costs,
            } = await collect((profile) =>
                cli({ ...ctx, profile }, ["dashboard", ctx.project]),
            );
            resources.dashboard.push(costs);
            const elapsedMs = performance.now() - before;
            assert.equal(envelope.status, "ok");
            assert.equal(envelope.project_id, ctx.project_id);
            assert.equal(envelope.snapshot_id, ctx.snapshot);
            return {
                elapsedMs,
                bytes,
                semanticHash: responseHash(
                    "dashboard",
                    envelope,
                    ctx.dataDir,
                    build,
                ),
                ...(warmup ? { envelope } : {}),
                answer: envelope.answer,
                sections: envelope.sections,
                presentation: envelope.presentation,
            };
        }),
    );
    return repeated;
}

/** Start the cold clock after capability discovery and stop at the first successful CLI read. */
export async function measureTarget(options, frozen) {
    const { cases, analyzer, target } = options;
    const references = frozen.rows.filter((row) => row.target === target.id);
    let start, firstUsefulMs, reopenedMs, repeated;
    const resources = {};
    const observe = {
        ...scanResources(resources),
        start() {
            start = performance.now();
        },
        open(mode, elapsedMs) {
            if (mode === "warm") reopenedMs = elapsedMs;
        },
        answer(mode, transport) {
            if (mode === "cold" && transport === "cli")
                firstUsefulMs ??= performance.now() - start;
        },
        async warm(ctx, cases) {
            repeated = await repeatQueries(
                ctx,
                cases,
                references,
                {
                    arm: options.arm,
                    analyzer,
                    preOptimization: frozen.analyzer,
                },
                resources,
            );
        },
    };
    const result = await replayTarget({ ...options, workers, observe });
    validateTarget(result, { target, cases, analyzer }, frozen);
    return { ...result, firstUsefulMs, reopenedMs, repeated, resources };
}

/** Recheck recorded dispatches, answer digests, scan coverage and history completeness. */
export function validateTarget(result, { target, cases, analyzer }, frozen) {
    const references = frozen.rows.filter((row) => row.target === target.id);
    const comparisons = compareReplay({ ...result, cases, analyzer });
    assert.equal(result.scans.length, 3);
    assert.deepEqual(
        result.scans.map((s) => [s.target, s.mode, s.commit]),
        [
            [target.id, "full", target.commit],
            [target.id, "full", target.parent],
            [target.id, "incremental", target.commit],
        ],
    );
    for (const row of result.rows) {
        checkAnswer(
            row,
            references.find(
                (r) =>
                    r.caseId === row.caseId &&
                    r.mode === row.mode &&
                    r.transport === row.transport,
            ),
        );
    }
    assert.ok(
        comparisons.every((c) => c.matching),
        "transport or cache parity changed",
    );
    for (const scan of result.scans) {
        const reference = frozen.scans.find(
            (s) =>
                s.target === target.id &&
                s.commit === scan.commit &&
                s.mode === scan.mode,
        );
        assert.equal(scan.tree, reference.tree);
        const data = scan.envelope.data;
        for (const field of [
            "files",
            "nodes",
            "edges",
            "left_out_files",
            "degraded_languages",
        ]) {
            assert.deepEqual(
                data[field],
                reference.envelope.data[field],
                "scan coverage changed: " + field,
            );
        }
        assert.equal(
            scan.history.at(-1)?.envelope.status,
            reference.history.at(-1)?.envelope.status,
        );
        assert.ok(
            scan.history.length &&
                scan.history.at(-1).envelope.status !== "building",
            "incomplete history",
        );
    }
}

/** Common retained-page control even for workloads without a naturally paginated list. */
export async function pagination({ scratch, checkout }) {
    const root = await mkdtemp(path.join(scratch, "pages-"));
    try {
        const project = path.join(root, "project"),
            dataDir = path.join(root, "data");
        await mkdir(project);
        await mkdir(dataDir);
        await writeFile(
            path.join(project, "Page.php"),
            "<?php function greet(){} function bye(){ greet();greet();greet();}\n",
        );
        const ctx = { project, checkout, dataDir, timeoutMs: 60000 };
        const { envelope: scan } = await cli(ctx, [
            "scan",
            project,
            "--mode=full",
            "--no-enrichers",
            "--language-concurrency=" + workers,
        ]);
        const { envelope: first } = await cli(ctx, [
            "list-usages",
            project,
            "greet",
            "--limit=1",
            "--response-profile=full",
        ]);
        const action = first.actions.find(
            (a) => a.tool === "continue_result" && a.section === "usages",
        );
        assert.equal(action.args.project_id, scan.project_id);
        assert.match(action.args.cursor, /^[a-f0-9]{64}$/);
        const resources = [];
        const loop = await repeat("pagination", async () => {
            const before = performance.now();
            const {
                result: { bytes, envelope },
                costs,
            } = await collect((profile) =>
                cli({ ...ctx, profile }, [
                    "continue-result",
                    project,
                    action.args.cursor,
                    "--response-profile=full",
                ]),
            );
            resources.push(costs);
            const elapsedMs = performance.now() - before;
            assert.equal(envelope.snapshot_id, scan.snapshot_id);
            assert.equal(envelope.project_id, scan.project_id);
            assert.equal(envelope.data.offset, 1);
            assert.equal(envelope.data.section, "usages");
            assert.ok(envelope.data.rows.length);
            return {
                elapsedMs,
                bytes,
                rows: envelope.data.rows.length,
                semanticHash: responseHash(
                    "continue_result",
                    envelope,
                    dataDir,
                ),
            };
        });
        return {
            ...loop,
            resources,
            switches: await switches(ctx, scan, workers),
        };
    } finally {
        await rm(root, { recursive: true });
    }
}
